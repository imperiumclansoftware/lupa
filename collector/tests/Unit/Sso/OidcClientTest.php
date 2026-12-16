<?php

namespace App\Tests\Unit\Sso;

use App\Tests\Support\FakeKeycloak;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sas\Bundle\SecretSealer;
use Sas\Bundle\Sso\OidcClient;
use Sas\Bundle\Sso\OidcException;
use Sas\Bundle\Sso\OidcFlow;
use Sas\Bundle\Sso\SsoSettings;

/** Client OpenID Connect (ADR 0012) face à un Keycloak simulé : jetons vérifiés, rôles, flux. */
final class OidcClientTest extends TestCase
{
    private FakeKeycloak $keycloak;
    private OidcClient $oidc;
    private OidcFlow $flow;

    protected function setUp(): void
    {
        $this->keycloak = new FakeKeycloak();
        $this->oidc = new OidcClient($this->keycloak->http());
        $this->flow = OidcFlow::start('/listes');
        $this->keycloak->nonce = $this->flow->nonce;
    }

    public function testAuthorizationUrlUsesPkceAndDiscoveredEndpoint(): void
    {
        $url = $this->oidc->authorizationUrl(FakeKeycloak::ISSUER, FakeKeycloak::CLIENT, 'https://remus.test/api/auth/oidc/callback', $this->flow);
        self::assertStringStartsWith(FakeKeycloak::ISSUER.'/protocol/openid-connect/auth?', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        self::assertSame('code', $query['response_type']);
        self::assertSame($this->flow->state, $query['state']);
        self::assertSame($this->flow->nonce, $query['nonce']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame(OidcClient::b64(hash('sha256', $this->flow->verifier, true)), $query['code_challenge']);
    }

    public function testCompleteReadsIdentityAndClientRolesFromAccessToken(): void
    {
        // Réglages par défaut de Keycloak : rôles dans le jeton d'accès seulement
        $this->keycloak->idClaims = FakeKeycloak::claims();
        $this->keycloak->accessClaims = FakeKeycloak::claims(extra: ['aud' => 'account', 'resource_access' => [FakeKeycloak::CLIENT => ['roles' => ['lupa-operateur']], 'account' => ['roles' => ['lupa-admin']]]]);

        $identity = $this->complete();
        self::assertSame('alice', $identity['username']);
        self::assertSame(['lupa-operateur'], $identity['roles'], 'seuls les rôles de ce client comptent');
        self::assertSame('operator', OidcClient::lupaRole($identity['roles'], SsoSettings::DEFAULT_ROLES));
        parse_str((string) $this->keycloak->lastTokenRequest, $body);
        self::assertSame($this->flow->verifier, $body['code_verifier']);
    }

    public function testRolesInIdTokenAndRealmAndGroupsSources(): void
    {
        $claims = ['realm_access' => ['roles' => ['lupa-lecteur']], 'groups' => ['/lupa-admin', 'autre']];
        self::assertSame(['lupa-lecteur'], OidcClient::roles($claims, FakeKeycloak::CLIENT, 'realm'));
        self::assertSame(['lupa-admin', 'autre'], OidcClient::roles($claims, FakeKeycloak::CLIENT, 'groups'));
        self::assertSame([], OidcClient::roles($claims, FakeKeycloak::CLIENT, 'client'));
        // Le plus fort l'emporte ; aucun rôle connu : null
        self::assertSame('admin', OidcClient::lupaRole(['lupa-lecteur', 'lupa-admin'], SsoSettings::DEFAULT_ROLES));
        self::assertNull(OidcClient::lupaRole(['autre'], SsoSettings::DEFAULT_ROLES));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badTokens(): iterable
    {
        yield 'autre émetteur' => [['iss' => 'https://pirate.test/realms/lupa'], 'émetteur'];
        yield 'autre client' => [['aud' => 'autre-client'], 'délivré à ce client'];
        yield 'azp inattendu' => [['azp' => 'autre-client'], 'azp'];
        yield 'expiré' => [['exp' => time() - 3600], 'expiré'];
        yield 'nonce différent' => [['nonce' => 'rejoué'], 'nonce'];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('badTokens')]
    public function testRejectedIdTokens(array $override, string $reason): void
    {
        $this->keycloak->idClaims = $override + FakeKeycloak::claims(extra: ['resource_access' => [FakeKeycloak::CLIENT => ['roles' => ['lupa-admin']]]]);
        if (isset($override['nonce'])) {
            $this->keycloak->nonce = null; // le nonce du test prime
        }
        $this->expectException(OidcException::class);
        $this->expectExceptionMessageMatches('/'.preg_quote($reason, '/').'/');
        $this->complete();
    }

    public function testForgedSignatureIsRejected(): void
    {
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        \assert($other instanceof \OpenSSLAsymmetricKey);
        $forged = $this->keycloak->sign(FakeKeycloak::claims(extra: ['nonce' => $this->flow->nonce]), $other);
        $this->expectExceptionMessage('Signature du jeton invalide.');
        $this->oidc->verify($forged, $this->oidc->discover(FakeKeycloak::ISSUER), FakeKeycloak::CLIENT, $this->flow->nonce);
    }

    public function testDiscoveryMustAnnounceTheConfiguredIssuer(): void
    {
        $this->keycloak->announcedIssuer = 'https://keycloak.test/realms/autre';
        $this->expectExceptionMessageMatches('/diffère de celui configuré/');
        $this->oidc->discover(FakeKeycloak::ISSUER);
    }

    public function testLogoutUrl(): void
    {
        $url = (string) $this->oidc->logoutUrl(FakeKeycloak::ISSUER, FakeKeycloak::CLIENT, 'jeton', 'https://remus.test/connexion');
        self::assertStringStartsWith(FakeKeycloak::ISSUER.'/protocol/openid-connect/logout?', $url);
        self::assertStringContainsString('post_logout_redirect_uri=https%3A%2F%2Fremus.test%2Fconnexion', $url);
    }

    public function testFlowCookieIsSealedSingleStateAndExpires(): void
    {
        $sealer = new class implements SecretSealer {
            public function seal(string $plain): string
            {
                return 'v1:'.base64_encode($plain);
            }

            public function open(string $sealed): string
            {
                return (string) base64_decode(substr($sealed, 3), true);
            }
        };
        $flow = OidcFlow::start('//pirate.test/'); // redirection ouverte refusée
        self::assertNull($flow->return);
        $cookie = $flow->seal($sealer);
        self::assertSame($flow->verifier, OidcFlow::resume($sealer, $cookie, $flow->state)->verifier);

        foreach ([[$cookie, 'autre-state'], ['v1:'.base64_encode('[]'), $flow->state], [null, $flow->state]] as [$value, $state]) {
            try {
                OidcFlow::resume($sealer, $value, $state);
                self::fail('flux accepté à tort');
            } catch (OidcException $e) {
                self::assertStringContainsString('expiré', $e->getMessage());
            }
        }
    }

    public function testSettingsValidation(): void
    {
        $valid = ['issuer' => 'https://keycloak.intranet/realms/lupa/', 'clientId' => 'lupa-remus', 'roleSource' => 'client', 'roles' => SsoSettings::DEFAULT_ROLES, 'enabled' => true];
        $result = SsoSettings::validate($valid);
        self::assertIsArray($result);
        self::assertSame('https://keycloak.intranet/realms/lupa', $result[0]['issuer']);
        self::assertNull($result[1], 'secret inchangé');
        self::assertIsString(SsoSettings::validate(['issuer' => 'keycloak'] + $valid));
        self::assertIsString(SsoSettings::validate(['roleSource' => 'ldap'] + $valid));
        self::assertIsString(SsoSettings::validate(['roles' => ['admin' => 'x', 'operator' => 'x', 'reader' => 'y']] + $valid));
    }

    /** @return array{subject: string, username: string, roles: list<string>, idToken: string} */
    private function complete(): array
    {
        return $this->oidc->complete(FakeKeycloak::ISSUER, FakeKeycloak::CLIENT, 'secret', 'client', 'code-123', 'https://remus.test/api/auth/oidc/callback', $this->flow);
    }
}
