<?php

namespace App\Tests\Support;

use Sas\Bundle\Sso\OidcClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Keycloak simulé pour les tests (ADR 0012) : découverte, JWKS d'une vraie clé RSA 2048 bits, point d'échange du
 * code qui renvoie les jetons préparés par le test. Aucun réseau.
 */
final class FakeKeycloak
{
    public const string ISSUER = 'https://keycloak.test/realms/lupa';
    public const string CLIENT = 'lupa-romulus';

    private \OpenSSLAsymmetricKey $key;

    /** @var array<string, mixed>|null revendications du prochain jeton d'identité (le nonce est ajouté) */
    public ?array $idClaims = null;

    /** @var array<string, mixed>|null revendications du prochain jeton d'accès */
    public ?array $accessClaims = null;

    /** Dernière requête reçue par le point d'échange du code */
    public ?string $lastTokenRequest = null;

    public ?string $nonce = null;

    public string $announcedIssuer = self::ISSUER;

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        \assert($key instanceof \OpenSSLAsymmetricKey);
        $this->key = $key;
    }

    public function http(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if (str_ends_with($url, '/.well-known/openid-configuration')) {
                return new MockResponse((string) json_encode([
                    'issuer' => $this->announcedIssuer,
                    'authorization_endpoint' => self::ISSUER.'/protocol/openid-connect/auth',
                    'token_endpoint' => self::ISSUER.'/protocol/openid-connect/token',
                    'jwks_uri' => self::ISSUER.'/protocol/openid-connect/certs',
                    'end_session_endpoint' => self::ISSUER.'/protocol/openid-connect/logout',
                    'id_token_signing_alg_values_supported' => ['RS256', 'ES256'],
                ]));
            }
            if (str_ends_with($url, '/certs')) {
                $details = openssl_pkey_get_details($this->key);
                \assert(\is_array($details));

                return new MockResponse((string) json_encode(['keys' => [
                    ['kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'alg' => 'RS256', 'n' => OidcClient::b64($details['rsa']['n']), 'e' => OidcClient::b64($details['rsa']['e'])],
                ]]));
            }
            if (str_ends_with($url, '/token')) {
                $this->lastTokenRequest = \is_string($options['body'] ?? null) ? $options['body'] : null;
                $tokens = ['token_type' => 'Bearer'];
                if (null !== $this->idClaims) {
                    $tokens['id_token'] = $this->sign($this->idClaims + ['nonce' => $this->nonce]);
                }
                if (null !== $this->accessClaims) {
                    $tokens['access_token'] = $this->sign($this->accessClaims);
                }

                return new MockResponse((string) json_encode($tokens));
            }

            return new MockResponse('', ['http_code' => 404]);
        });
    }

    /**
     * Revendications d'un jeton d'identité valide pour ce client.
     *
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    public static function claims(string $subject = 'f6f1c3e2-1111-4c5e-9d2a-000000000001', string $username = 'alice', array $extra = []): array
    {
        return $extra + [
            'iss' => self::ISSUER,
            'aud' => self::CLIENT,
            'azp' => self::CLIENT,
            'sub' => $subject,
            'preferred_username' => $username,
            'iat' => time(),
            'exp' => time() + 300,
        ];
    }

    /** @param array<string, mixed> $claims */
    public function sign(array $claims, ?\OpenSSLAsymmetricKey $key = null): string
    {
        $header = OidcClient::b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'k1']));
        $payload = OidcClient::b64((string) json_encode($claims));
        openssl_sign($header.'.'.$payload, $signature, $key ?? $this->key, \OPENSSL_ALGO_SHA256);

        return $header.'.'.$payload.'.'.OidcClient::b64($signature);
    }
}
