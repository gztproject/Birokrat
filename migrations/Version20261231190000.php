<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let an organization switch modules on and off; equipment and rentals start off, except where they are in use.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE organization_settings ADD module_switches JSON DEFAULT NULL');
        // Who already keeps equipment or rentals goes on seeing them.
        $this->addSql(
            "UPDATE organization_settings SET module_switches = '{\"equipment\":true}'"
            .' WHERE organization_id IN ('
            .'SELECT organization_id FROM equipment_item UNION SELECT organization_id FROM rental_product UNION SELECT organization_id FROM rental'
            .')'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE organization_settings DROP module_switches');
    }
}
