<?php

namespace App\Command;

use Sas\Bundle\Sso\SsoSettings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Secours (Keycloak injoignable ou mal configuré) : désactive Keycloak et rétablit la connexion par mot de passe. */
#[AsCommand(name: 'app:sso:disable', description: 'Désactive la connexion Keycloak et rétablit la connexion par mot de passe')]
final readonly class SsoDisableCommand
{
    public function __construct(private SsoSettings $settings)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $this->settings->disable();
        $io->success('Connexion Keycloak désactivée ; les comptes locaux peuvent se connecter avec leur mot de passe.');

        return 0;
    }
}
