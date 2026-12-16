<?php

namespace Sas\Bundle\Sso;

use Doctrine\DBAL\Connection;
use Sas\Bundle\SecretSealer;

/**
 * Connexion Keycloak (Réglages › Authentification, ADR 0012), dans la table « setting » : émetteur OpenID
 * Connect, client confidentiel (secret chiffré), correspondance des rôles Keycloak avec les rôles de Lupa.
 */
final readonly class SsoSettings
{
    public const string KEY = 'sso.oidc';

    /** D'où viennent les rôles : rôles du client, rôles du domaine (realm) ou groupes */
    public const array SOURCES = ['client', 'realm', 'groups'];

    /** Rôles de Lupa, du plus fort au plus faible : le plus fort trouvé l'emporte */
    public const array ROLES = ['admin', 'operator', 'reader'];

    public const array DEFAULT_ROLES = ['admin' => 'lupa-admin', 'operator' => 'lupa-operateur', 'reader' => 'lupa-lecteur'];

    public function __construct(
        private Connection $db,
        private SecretSealer $sealer,
    ) {
    }

    /**
     * Configuration enregistrée, sans le secret du client.
     *
     * @return array{enabled: bool, label: string, issuer: string, clientId: string, hasSecret: bool, roleSource: string, roles: array{admin: string, operator: string, reader: string}, localLogin: bool}|null
     */
    public function config(): ?array
    {
        $data = $this->stored();
        if (null === $data) {
            return null;
        }
        $hasSecret = '' !== $data['secret'];
        unset($data['secret']);

        return $data + ['hasSecret' => $hasSecret];
    }

    /** Connexion Keycloak proposée sur l'écran de connexion */
    public function enabled(): bool
    {
        $config = $this->config();

        return null !== $config && $config['enabled'] && $config['hasSecret'];
    }

    /** Connexion par identifiant et mot de passe de Lupa (toujours possible si Keycloak est inactif) */
    public function localLoginAllowed(): bool
    {
        return !$this->enabled() || ($this->config()['localLogin'] ?? true);
    }

    /** Secret du client, en clair (échange du code) */
    public function secret(): string
    {
        $sealed = $this->stored()['secret'] ?? '';

        return '' === $sealed ? '' : $this->sealer->open($sealed);
    }

    /**
     * @param array{enabled: bool, label: string, issuer: string, clientId: string, roleSource: string, roles: array{admin: string, operator: string, reader: string}, localLogin: bool} $config
     * @param string|null                                                                                                                                                                $secret null = inchangé
     */
    public function save(array $config, ?string $secret): void
    {
        $sealed = null !== $secret ? $this->sealer->seal($secret) : ($this->stored()['secret'] ?? '');
        $this->write($config + ['secret' => $sealed]);
    }

    /** Secours (commande console) : désactive Keycloak et rétablit la connexion locale */
    public function disable(): void
    {
        $data = $this->stored();
        if (null !== $data) {
            $data['enabled'] = false;
            $data['localLogin'] = true;
            $this->write($data);
        }
    }

    /**
     * Valeurs saisies nettoyées et secret (null = inchangé), ou message d'erreur.
     *
     * @param array<mixed> $input
     *
     * @return array{array{enabled: bool, label: string, issuer: string, clientId: string, roleSource: string, roles: array{admin: string, operator: string, reader: string}, localLogin: bool}, ?string}|string
     */
    public static function validate(array $input): array|string
    {
        $text = static fn (mixed $v, int $max): string => \is_string($v) ? mb_substr(trim($v), 0, $max) : '';
        $issuer = rtrim($text($input['issuer'] ?? null, 500), '/');
        $clientId = $text($input['clientId'] ?? null, 200);
        $label = $text($input['label'] ?? null, 60) ?: 'Keycloak';
        $source = $input['roleSource'] ?? 'client';
        $secret = \is_string($input['secret'] ?? null) && '' !== $input['secret'] ? $input['secret'] : null;

        if (!preg_match('~^https?://[^\s/?#]+(/[^\s?#]*)?$~', $issuer)) {
            return 'Adresse de l\'émetteur invalide (ex. https://keycloak.intranet/realms/lupa).';
        }
        if (!preg_match('/^[A-Za-z0-9._:@-]{1,200}$/', $clientId)) {
            return 'Identifiant du client invalide (lettres, chiffres, « . _ : @ - »).';
        }
        if (!\in_array($source, self::SOURCES, true)) {
            return 'Source des rôles inconnue.';
        }
        if (null !== $secret && \strlen($secret) > 512) {
            return 'Secret du client trop long.';
        }
        $roles = [];
        foreach (self::ROLES as $role) {
            $name = ltrim($text(\is_array($input['roles'] ?? null) ? ($input['roles'][$role] ?? null) : null, 200), '/');
            if (!preg_match('#^[^\s,]{1,200}$#u', $name)) {
                return 'Nom de rôle Keycloak invalide pour « '.$role.' ».';
            }
            $roles[$role] = $name;
        }
        if (\count(array_unique($roles)) !== \count($roles)) {
            return 'Chaque rôle de Lupa doit correspondre à un rôle Keycloak différent.';
        }
        $localLogin = (bool) ($input['localLogin'] ?? true);
        $enabled = (bool) ($input['enabled'] ?? false);

        return [[
            'enabled' => $enabled,
            'label' => $label,
            'issuer' => $issuer,
            'clientId' => $clientId,
            'roleSource' => $source,
            'roles' => $roles,
            'localLogin' => $localLogin,
        ], $secret];
    }

    /**
     * @return array{enabled: bool, label: string, issuer: string, clientId: string, secret: string, roleSource: string, roles: array{admin: string, operator: string, reader: string}, localLogin: bool}|null
     */
    private function stored(): ?array
    {
        $raw = $this->db->fetchOne('SELECT value FROM setting WHERE name = ?', [self::KEY]);
        $data = \is_string($raw) ? json_decode($raw, true) : null;
        if (!\is_array($data) || !\is_string($data['issuer'] ?? null) || !\is_string($data['clientId'] ?? null)) {
            return null;
        }
        $text = static fn (mixed $v, string $default = ''): string => \is_string($v) ? $v : $default;
        $roles = \is_array($data['roles'] ?? null) ? $data['roles'] : [];

        return [
            'enabled' => (bool) ($data['enabled'] ?? false),
            'label' => $text($data['label'] ?? null, 'Keycloak'),
            'issuer' => $data['issuer'],
            'clientId' => $data['clientId'],
            'secret' => $text($data['secret'] ?? null),
            'roleSource' => \in_array($data['roleSource'] ?? null, self::SOURCES, true) ? $data['roleSource'] : 'client',
            'roles' => [
                'admin' => $text($roles['admin'] ?? null, self::DEFAULT_ROLES['admin']),
                'operator' => $text($roles['operator'] ?? null, self::DEFAULT_ROLES['operator']),
                'reader' => $text($roles['reader'] ?? null, self::DEFAULT_ROLES['reader']),
            ],
            'localLogin' => (bool) ($data['localLogin'] ?? true),
        ];
    }

    /** @param array<string, mixed> $data */
    private function write(array $data): void
    {
        $json = json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        $this->db->transactional(function () use ($json): void {
            $this->db->executeStatement('DELETE FROM setting WHERE name = ?', [self::KEY]);
            $this->db->insert('setting', ['name' => self::KEY, 'value' => $json]);
        });
    }
}
