<?php

namespace Sas\Bundle\Sso;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client OpenID Connect pour Keycloak (ADR 0012) : découverte, flux authorization code + PKCE S256, client
 * confidentiel. Le jeton d'identité est vérifié entièrement (signature RS256 avec la JWKS de l'émetteur,
 * émetteur, audience, azp, dates, nonce). Les rôles sont lus dans le jeton d'identité ou, à défaut, dans le
 * jeton d'accès reçu du même échange et vérifié de la même façon (Keycloak, réglages par défaut).
 */
final class OidcClient
{
    private const int LEEWAY = 60;

    /** @var array<string, array{issuer: string, authorization_endpoint: string, token_endpoint: string, jwks_uri: string, end_session_endpoint: ?string}> */
    private array $discovery = [];

    /** @var array<string, list<array<mixed>>> */
    private array $jwks = [];

    public function __construct(
        private readonly HttpClientInterface $http,
    ) {
    }

    /**
     * Document de découverte de l'émetteur (mis en cache le temps de la requête).
     *
     * @return array{issuer: string, authorization_endpoint: string, token_endpoint: string, jwks_uri: string, end_session_endpoint: ?string}
     *
     * @throws OidcException
     */
    public function discover(string $issuer): array
    {
        if (isset($this->discovery[$issuer])) {
            return $this->discovery[$issuer];
        }
        try {
            $doc = $this->http->request('GET', $issuer.'/.well-known/openid-configuration', ['timeout' => 10])->toArray();
        } catch (ExceptionInterface $e) {
            throw new OidcException('Keycloak est injoignable (découverte OpenID Connect impossible).', previous: $e);
        }
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
            if (!\is_string($doc[$key] ?? null) || !preg_match('#^https?://#', $doc[$key])) {
                throw new OidcException(sprintf('Document de découverte incomplet : « %s » absent.', $key));
            }
        }
        // L'émetteur annoncé doit être exactement celui configuré (sinon jetons d'un autre domaine acceptés)
        if (($doc['issuer'] ?? null) !== $issuer) {
            throw new OidcException(sprintf('L\'émetteur annoncé par Keycloak (%s) diffère de celui configuré (%s).', \is_string($doc['issuer'] ?? null) ? $doc['issuer'] : '?', $issuer));
        }
        $algs = $doc['id_token_signing_alg_values_supported'] ?? ['RS256'];
        if (\is_array($algs) && !\in_array('RS256', $algs, true)) {
            throw new OidcException('L\'émetteur ne signe pas ses jetons en RS256.');
        }

        return $this->discovery[$issuer] = [
            'issuer' => $issuer,
            'authorization_endpoint' => $doc['authorization_endpoint'],
            'token_endpoint' => $doc['token_endpoint'],
            'jwks_uri' => $doc['jwks_uri'],
            'end_session_endpoint' => \is_string($doc['end_session_endpoint'] ?? null) ? $doc['end_session_endpoint'] : null,
        ];
    }

    /**
     * Vérification des réglages (bouton « Tester ») : découverte et clés de signature.
     *
     * @throws OidcException
     */
    public function probe(string $issuer): string
    {
        $doc = $this->discover($issuer);
        $keys = \count($this->keys($doc['jwks_uri']));

        return sprintf('Émetteur %s joignable : %d clé(s) de signature RSA%s.', $issuer, $keys, null !== $doc['end_session_endpoint'] ? ', déconnexion prise en charge' : '');
    }

    /** Adresse de connexion de Keycloak (le visiteur y est redirigé) */
    public function authorizationUrl(string $issuer, string $clientId, string $redirectUri, OidcFlow $flow): string
    {
        $endpoint = $this->discover($issuer)['authorization_endpoint'];

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => 'openid profile',
            'state' => $flow->state,
            'nonce' => $flow->nonce,
            'code_challenge' => self::b64(hash('sha256', $flow->verifier, true)),
            'code_challenge_method' => 'S256',
        ], '', '&', \PHP_QUERY_RFC3986);
    }

    /**
     * Échange du code contre les jetons, puis vérification : identité et rôles Keycloak.
     *
     * @return array{subject: string, username: string, roles: list<string>, idToken: string}
     *
     * @throws OidcException
     */
    public function complete(string $issuer, string $clientId, string $secret, string $roleSource, string $code, string $redirectUri, OidcFlow $flow): array
    {
        $doc = $this->discover($issuer);
        try {
            $tokens = $this->http->request('POST', $doc['token_endpoint'], [
                'timeout' => 10,
                'auth_basic' => [$clientId, $secret],
                'body' => [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $redirectUri,
                    'code_verifier' => $flow->verifier,
                ],
            ])->toArray();
        } catch (ExceptionInterface $e) {
            throw new OidcException('Keycloak a refusé l\'échange du code (secret du client, adresse de retour ?) ou est injoignable.', previous: $e);
        }
        $idToken = $tokens['id_token'] ?? null;
        if (!\is_string($idToken)) {
            throw new OidcException('Keycloak n\'a pas renvoyé de jeton d\'identité (portée « openid » ?).');
        }
        $claims = $this->verify($idToken, $doc, $clientId, $flow->nonce);

        $roles = self::roles($claims, $clientId, $roleSource);
        // Réglages par défaut de Keycloak : rôles et groupes absents du jeton d'identité, présents dans le jeton d'accès
        if ([] === $roles && \is_string($tokens['access_token'] ?? null) && 3 === \count(explode('.', $tokens['access_token']))) {
            $roles = self::roles($this->verify($tokens['access_token'], $doc, $clientId, null), $clientId, $roleSource);
        }

        $subject = $claims['sub'] ?? null;
        if (!\is_string($subject) || !preg_match('/^[A-Za-z0-9._:@-]{1,128}$/', $subject)) {
            throw new OidcException('Identifiant Keycloak (sub) invalide.');
        }
        $username = $claims['preferred_username'] ?? null;
        if (!\is_string($username) || !preg_match('/^[\p{L}\p{N}._@+-]{1,180}$/u', $username)) {
            throw new OidcException('Nom d\'utilisateur Keycloak (preferred_username) absent ou invalide.');
        }

        return ['subject' => $subject, 'username' => $username, 'roles' => $roles, 'idToken' => $idToken];
    }

    /**
     * Rôle de Lupa le plus fort parmi les rôles Keycloak, ou null.
     *
     * @param list<string>                                           $keycloakRoles
     * @param array{admin: string, operator: string, reader: string} $mapping
     */
    public static function lupaRole(array $keycloakRoles, array $mapping): ?string
    {
        foreach (SsoSettings::ROLES as $role) {
            if (\in_array($mapping[$role], $keycloakRoles, true)) {
                return $role;
            }
        }

        return null;
    }

    /** Déconnexion côté Keycloak (fin de session SSO), si l'émetteur la propose */
    public function logoutUrl(string $issuer, string $clientId, string $idToken, string $redirectUri): ?string
    {
        try {
            $endpoint = $this->discover($issuer)['end_session_endpoint'];
        } catch (OidcException) {
            return null;
        }

        return null === $endpoint ? null : $endpoint.(str_contains($endpoint, '?') ? '&' : '?').http_build_query([
            'client_id' => $clientId,
            'id_token_hint' => $idToken,
            'post_logout_redirect_uri' => $redirectUri,
        ], '', '&', \PHP_QUERY_RFC3986);
    }

    /**
     * Jeton signé par l'émetteur, pour ce client, en cours de validité (et nonce du flux pour le jeton d'identité).
     *
     * @param array{issuer: string, jwks_uri: string} $doc
     *
     * @return array<string, mixed>
     *
     * @throws OidcException
     */
    public function verify(string $jwt, array $doc, string $clientId, ?string $nonce): array
    {
        $parts = explode('.', $jwt);
        if (3 !== \count($parts)) {
            throw new OidcException('Jeton mal formé.');
        }
        [$h, $p, $s] = $parts;
        $header = json_decode((string) Jwk::decode($h), true);
        $claims = json_decode((string) Jwk::decode($p), true);
        $signature = Jwk::decode($s);
        if (!\is_array($header) || !\is_array($claims) || null === $signature || 'RS256' !== ($header['alg'] ?? null)) {
            throw new OidcException('Jeton mal formé ou algorithme refusé (RS256 attendu).');
        }
        $pem = $this->publicKey($doc['jwks_uri'], \is_string($header['kid'] ?? null) ? $header['kid'] : null);
        if (1 !== openssl_verify($h.'.'.$p, $signature, $pem, \OPENSSL_ALGO_SHA256)) {
            throw new OidcException('Signature du jeton invalide.');
        }

        $now = time();
        $aud = $claims['aud'] ?? null;
        $audiences = \is_array($aud) ? $aud : [$aud];
        $azp = $claims['azp'] ?? null;
        if (($claims['iss'] ?? null) !== $doc['issuer']) {
            throw new OidcException('Jeton refusé : émetteur inattendu.');
        }
        // Jeton d'identité : audience = ce client ; jeton d'accès Keycloak : délivré à ce client (azp)
        if (null !== $nonce ? !\in_array($clientId, $audiences, true) : $azp !== $clientId) {
            throw new OidcException('Jeton refusé : il n\'a pas été délivré à ce client.');
        }
        if (null !== $azp && $azp !== $clientId) {
            throw new OidcException('Jeton refusé : partie autorisée (azp) inattendue.');
        }
        if (!\is_int($claims['exp'] ?? null) || $claims['exp'] < $now - self::LEEWAY
            || (isset($claims['iat']) && (!\is_int($claims['iat']) || $claims['iat'] > $now + self::LEEWAY))) {
            throw new OidcException('Jeton refusé : expiré ou daté dans le futur (horloges des serveurs ?).');
        }
        if (null !== $nonce && (!\is_string($claims['nonce'] ?? null) || '' === $nonce || !hash_equals($nonce, $claims['nonce']))) {
            throw new OidcException('Jeton refusé : nonce différent (réponse rejouée ?).');
        }

        /** @var array<string, mixed> $claims */
        return $claims;
    }

    /**
     * Rôles Keycloak lus dans les revendications, selon la source choisie.
     *
     * @param array<string, mixed> $claims
     *
     * @return list<string>
     */
    public static function roles(array $claims, string $clientId, string $source): array
    {
        $values = match ($source) {
            'realm' => \is_array($claims['realm_access'] ?? null) ? ($claims['realm_access']['roles'] ?? []) : [],
            'groups' => $claims['groups'] ?? [],
            default => \is_array($claims['resource_access'] ?? null) && \is_array($claims['resource_access'][$clientId] ?? null)
                ? ($claims['resource_access'][$clientId]['roles'] ?? []) : [],
        };
        $roles = [];
        foreach (\is_array($values) ? $values : [] as $value) {
            if (\is_string($value) && '' !== $value) {
                // Groupes avec chemin complet (« /lupa-admin ») ou non
                $roles[] = 'groups' === $source ? ltrim($value, '/') : $value;
            }
        }

        return array_values(array_unique($roles));
    }

    /** @return list<array<mixed>> */
    private function keys(string $uri): array
    {
        if (!isset($this->jwks[$uri])) {
            try {
                $set = $this->http->request('GET', $uri, ['timeout' => 10])->toArray();
            } catch (ExceptionInterface $e) {
                throw new OidcException('Clés de signature de Keycloak injoignables.', previous: $e);
            }
            $this->jwks[$uri] = array_values(array_filter((array) ($set['keys'] ?? []), static fn ($k) => \is_array($k) && 'RSA' === ($k['kty'] ?? null) && 'enc' !== ($k['use'] ?? null)));
        }

        return $this->jwks[$uri];
    }

    private function publicKey(string $uri, ?string $kid): string
    {
        foreach ($this->keys($uri) as $jwk) {
            if ((null === $kid || ($jwk['kid'] ?? null) === $kid) && null !== ($pem = Jwk::toPem($jwk))) {
                return $pem;
            }
        }
        throw new OidcException('Clé de signature du jeton introuvable chez Keycloak.');
    }

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
