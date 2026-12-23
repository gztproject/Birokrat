<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the registration number (matična številka) of organizations and partners, and copy it and the country code onto invoices for the e-SLOG export.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE organization ADD registration_number VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE partner ADD registration_number VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE invoice ADD issuer_registration_number VARCHAR(20) DEFAULT NULL, ADD issuer_country_code VARCHAR(2) DEFAULT NULL, ADD recepient_registration_number VARCHAR(20) DEFAULT NULL, ADD recepient_country_code VARCHAR(2) DEFAULT NULL');

        // The address copied onto an invoice ends with the country's name. The code is
        // read from that copy, not from where the issuer or the recipient is today.
        $this->addSql("UPDATE invoice i JOIN country c ON RIGHT(i.issuer_address, CHAR_LENGTH(c.name) + 2) = CONCAT(', ', c.name) SET i.issuer_country_code = c.a2");
        $this->addSql("UPDATE invoice i JOIN country c ON RIGHT(i.recepient_address, CHAR_LENGTH(c.name) + 2) = CONCAT(', ', c.name) SET i.recepient_country_code = c.a2");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE invoice DROP issuer_registration_number, DROP issuer_country_code, DROP recepient_registration_number, DROP recepient_country_code');
        $this->addSql('ALTER TABLE partner DROP registration_number');
        $this->addSql('ALTER TABLE organization DROP registration_number');
    }
}
