<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Comptes Keycloak (ADR 0012) : identifiant « sub » de l'émetteur OpenID Connect. */
final class Version20261216120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Comptes Keycloak (sso_subject)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD COLUMN sso_subject VARCHAR(128) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_8D93D6497847F59E ON "user" (sso_subject)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_8D93D6497847F59E');
        $this->addSql('ALTER TABLE "user" DROP COLUMN sso_subject');
    }
}
