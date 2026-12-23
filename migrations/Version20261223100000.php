<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record from which tax year an organization is taxed on flat-rate expenses and whether its owner is insured from the activity.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE organization_settings ADD flat_rate_from_year INT DEFAULT NULL, ADD insured_from_activity TINYINT(1) DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE organization_settings DROP flat_rate_from_year, DROP insured_from_activity');
    }
}
