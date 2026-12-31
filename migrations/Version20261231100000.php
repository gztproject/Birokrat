<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the equipment register, the rental price list with cross-rent items, and rentals with their lines.';
    }

    public function up(Schema $schema): void
    {
        $uuid = "CHAR(36) NOT NULL COMMENT '(DC2Type:uuid)'";
        $uuidOrNull = "CHAR(36) DEFAULT NULL COMMENT '(DC2Type:uuid)'";
        $audit = "created_by_id $uuid, updated_by_id $uuidOrNull, created_on DATETIME NOT NULL, updated_on DATETIME DEFAULT NULL";
        $table = 'DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB';

        $this->addSql("CREATE TABLE rental_product (id $uuid, organization_id $uuid, supplier_id $uuidOrNull, $audit, name VARCHAR(255) NOT NULL, unit VARCHAR(5) NOT NULL, per_day TINYINT(1) NOT NULL, quantity INT DEFAULT NULL, replacement_value NUMERIC(15, 2) DEFAULT NULL, price_first_day NUMERIC(10, 2) NOT NULL, price_extra_day NUMERIC(10, 2) DEFAULT NULL, supplier_price_first_day NUMERIC(10, 2) DEFAULT NULL, supplier_price_extra_day NUMERIC(10, 2) DEFAULT NULL, note VARCHAR(512) DEFAULT NULL, active TINYINT(1) NOT NULL, INDEX IDX_ACDE4232C8A3DE (organization_id), INDEX IDX_ACDE422ADD6D8C (supplier_id), INDEX IDX_ACDE42B03A8386 (created_by_id), INDEX IDX_ACDE42896DBBDE (updated_by_id), PRIMARY KEY(id)) $table");
        $this->addSql("CREATE TABLE equipment_item (id $uuid, organization_id $uuid, rental_product_id $uuidOrNull, $audit, inventory_number VARCHAR(30) DEFAULT NULL, manufacturer VARCHAR(100) DEFAULT NULL, model VARCHAR(255) NOT NULL, serial_number VARCHAR(100) DEFAULT NULL, category VARCHAR(100) DEFAULT NULL, quantity INT NOT NULL, purchase_date DATE DEFAULT NULL, purchase_price NUMERIC(15, 2) DEFAULT NULL, depreciation_rate NUMERIC(5, 2) DEFAULT NULL, note VARCHAR(512) DEFAULT NULL, written_off_on DATE DEFAULT NULL, write_off_reason VARCHAR(255) DEFAULT NULL, UNIQUE INDEX uniq_equipment_item_inventory_number (organization_id, inventory_number), INDEX IDX_259FF41832C8A3DE (organization_id), INDEX IDX_259FF418D5849BCC (rental_product_id), INDEX IDX_259FF418B03A8386 (created_by_id), INDEX IDX_259FF418896DBBDE (updated_by_id), PRIMARY KEY(id)) $table");
        $this->addSql("CREATE TABLE rental (id $uuid, organization_id $uuid, client_id $uuid, invoice_id $uuidOrNull, $audit, title VARCHAR(255) DEFAULT NULL, date_from DATE NOT NULL, date_to DATE NOT NULL, state INT NOT NULL, discount NUMERIC(5, 2) NOT NULL, note VARCHAR(1000) DEFAULT NULL, returned_on DATE DEFAULT NULL, date_cancelled DATE DEFAULT NULL, INDEX IDX_1619C27D32C8A3DE (organization_id), INDEX IDX_1619C27D19EB6921 (client_id), INDEX IDX_1619C27D2989F1FD (invoice_id), INDEX IDX_1619C27DB03A8386 (created_by_id), INDEX IDX_1619C27D896DBBDE (updated_by_id), PRIMARY KEY(id)) $table");
        $this->addSql("CREATE TABLE rental_line (id $uuid, rental_id $uuid, product_id $uuidOrNull, supplier_id $uuidOrNull, $audit, position INT NOT NULL, name VARCHAR(255) NOT NULL, unit VARCHAR(5) NOT NULL, per_day TINYINT(1) NOT NULL, quantity NUMERIC(10, 2) NOT NULL, price_first_day NUMERIC(10, 2) NOT NULL, price_extra_day NUMERIC(10, 2) DEFAULT NULL, discount NUMERIC(5, 2) NOT NULL, supplier_price_first_day NUMERIC(10, 2) DEFAULT NULL, supplier_price_extra_day NUMERIC(10, 2) DEFAULT NULL, INDEX IDX_5E58EB36A7CF2329 (rental_id), INDEX IDX_5E58EB364584665A (product_id), INDEX IDX_5E58EB362ADD6D8C (supplier_id), INDEX IDX_5E58EB36B03A8386 (created_by_id), INDEX IDX_5E58EB36896DBBDE (updated_by_id), PRIMARY KEY(id)) $table");

        $this->addSql('ALTER TABLE rental_product ADD CONSTRAINT FK_ACDE4232C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id)');
        $this->addSql('ALTER TABLE rental_product ADD CONSTRAINT FK_ACDE422ADD6D8C FOREIGN KEY (supplier_id) REFERENCES partner (id)');
        $this->addSql('ALTER TABLE rental_product ADD CONSTRAINT FK_ACDE42B03A8386 FOREIGN KEY (created_by_id) REFERENCES app_users (id)');
        $this->addSql('ALTER TABLE rental_product ADD CONSTRAINT FK_ACDE42896DBBDE FOREIGN KEY (updated_by_id) REFERENCES app_users (id)');

        $this->addSql('ALTER TABLE equipment_item ADD CONSTRAINT FK_259FF41832C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id)');
        $this->addSql('ALTER TABLE equipment_item ADD CONSTRAINT FK_259FF418D5849BCC FOREIGN KEY (rental_product_id) REFERENCES rental_product (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE equipment_item ADD CONSTRAINT FK_259FF418B03A8386 FOREIGN KEY (created_by_id) REFERENCES app_users (id)');
        $this->addSql('ALTER TABLE equipment_item ADD CONSTRAINT FK_259FF418896DBBDE FOREIGN KEY (updated_by_id) REFERENCES app_users (id)');

        $this->addSql('ALTER TABLE rental ADD CONSTRAINT FK_1619C27D32C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id)');
        $this->addSql('ALTER TABLE rental ADD CONSTRAINT FK_1619C27D19EB6921 FOREIGN KEY (client_id) REFERENCES partner (id)');
        $this->addSql('ALTER TABLE rental ADD CONSTRAINT FK_1619C27D2989F1FD FOREIGN KEY (invoice_id) REFERENCES invoice (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE rental ADD CONSTRAINT FK_1619C27DB03A8386 FOREIGN KEY (created_by_id) REFERENCES app_users (id)');
        $this->addSql('ALTER TABLE rental ADD CONSTRAINT FK_1619C27D896DBBDE FOREIGN KEY (updated_by_id) REFERENCES app_users (id)');

        $this->addSql('ALTER TABLE rental_line ADD CONSTRAINT FK_5E58EB36A7CF2329 FOREIGN KEY (rental_id) REFERENCES rental (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE rental_line ADD CONSTRAINT FK_5E58EB364584665A FOREIGN KEY (product_id) REFERENCES rental_product (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE rental_line ADD CONSTRAINT FK_5E58EB362ADD6D8C FOREIGN KEY (supplier_id) REFERENCES partner (id)');
        $this->addSql('ALTER TABLE rental_line ADD CONSTRAINT FK_5E58EB36B03A8386 FOREIGN KEY (created_by_id) REFERENCES app_users (id)');
        $this->addSql('ALTER TABLE rental_line ADD CONSTRAINT FK_5E58EB36896DBBDE FOREIGN KEY (updated_by_id) REFERENCES app_users (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE rental_line');
        $this->addSql('DROP TABLE rental');
        $this->addSql('DROP TABLE equipment_item');
        $this->addSql('DROP TABLE rental_product');
    }
}
