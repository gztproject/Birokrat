<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Number the rentals, for their quote, reverz and return sheet.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE rental ADD number VARCHAR(20) DEFAULT NULL');
        // Rentals entered before they were numbered get theirs in the order they were written.
        $this->addSql(
            "UPDATE rental AS r JOIN ("
            ." SELECT id, CONCAT(YEAR(created_on), '-', LPAD(ROW_NUMBER() OVER (PARTITION BY organization_id, YEAR(created_on) ORDER BY created_on, id), 4, '0')) AS number"
            ." FROM rental"
            .") AS numbered ON numbered.id = r.id SET r.number = numbered.number"
        );
        $this->addSql('ALTER TABLE rental MODIFY number VARCHAR(20) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX rental_number ON rental (organization_id, number)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX rental_number ON rental');
        $this->addSql('ALTER TABLE rental DROP number');
    }
}
