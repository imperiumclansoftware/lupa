<?php

namespace Sas\Bundle\Sso;

use Sas\Bundle\SecretSealer;

/**
 * Connexion Keycloak en cours : state, nonce, vérificateur PKCE et page de retour. Le cookie de session de Lupa
 * est en SameSite=Strict, donc absent au retour de Keycloak (navigation venue d'un autre site) : ces valeurs
 * voyagent dans un cookie dédié, chiffré et authentifié (SecretSealer), SameSite=Lax, valable 10 minutes.
 */
final readonly class OidcFlow
{
    public const string COOKIE = 'sas_oidc';
    public const int TTL = 600;

    private function __construct(
        public string $state,
        public string $nonce,
        public string $verifier,
        public ?string $return,
        public int $expires,
    ) {
    }

    public static function start(?string $return): self
    {
        return new self(
            OidcClient::b64(random_bytes(32)),
            OidcClient::b64(random_bytes(32)),
            OidcClient::b64(random_bytes(48)),
            self::safeReturn($return),
            time() + self::TTL,
        );
    }

    public function seal(SecretSealer $sealer): string
    {
        return $sealer->seal((string) json_encode([$this->state, $this->nonce, $this->verifier, $this->return, $this->expires], \JSON_THROW_ON_ERROR));
    }

    /**
     * Flux retrouvé depuis le cookie, s'il est intact, non expiré et que le state correspond.
     *
     * @throws OidcException
     */
    public static function resume(SecretSealer $sealer, ?string $cookie, string $state): self
    {
        try {
            $data = null !== $cookie && '' !== $cookie ? json_decode($sealer->open($cookie), true) : null;
        } catch (\Throwable) {
            $data = null;
        }
        if (!\is_array($data) || 5 !== \count($data) || !\is_string($data[0]) || !\is_string($data[1]) || !\is_string($data[2]) || !\is_int($data[4])) {
            throw new OidcException('La demande de connexion a expiré ou ne vient pas de ce navigateur. Recommencez.');
        }
        $flow = new self($data[0], $data[1], $data[2], \is_string($data[3]) ? self::safeReturn($data[3]) : null, $data[4]);
        if ($flow->expires < time() || '' === $state || !hash_equals($flow->state, $state)) {
            throw new OidcException('La demande de connexion a expiré ou ne vient pas de ce navigateur. Recommencez.');
        }

        return $flow;
    }

    /** Chemin interne uniquement (pas de redirection ouverte) */
    public static function safeReturn(?string $value): ?string
    {
        return null !== $value && str_starts_with($value, '/') && !str_starts_with($value, '//') && !str_contains($value, '\\') && \strlen($value) <= 500 ? $value : null;
    }
}
