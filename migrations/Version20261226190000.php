<?php

declare(strict_types=1);

namespace DoctrineMigrations\Products;

use ControleOnline\Migration\TenantAwareMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * Dropshipping supplier stock (api-platform-integration#533): inventory.supplier_id points to the supplier people
 * that owns an inventory of type "dropshipping". NULL for every other warehouse.
 */
final class Version20261226190000 extends TenantAwareMigration
{
    public function getDescription(): string
    {
        return 'inventory: supplier_id (dropshipping supplier stock)';
    }

    public function up(Schema $schema): void
    {
        if ($this->tableExists('inventory') && !$this->columnExists('inventory', 'supplier_id')) {
            $this->addSql('ALTER TABLE `inventory` ADD `supplier_id` INT DEFAULT NULL');
            $this->addSql('CREATE INDEX `IDX_INVENTORY_SUPPLIER` ON `inventory` (`supplier_id`)');
        }
    }

    public function down(Schema $schema): void
    {
        if ($this->tableExists('inventory') && $this->columnExists('inventory', 'supplier_id')) {
            $this->addSql('DROP INDEX `IDX_INVENTORY_SUPPLIER` ON `inventory`');
            $this->addSql('ALTER TABLE `inventory` DROP `supplier_id`');
        }
    }

    private function tableExists(string $table): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );
    }

    private function columnExists(string $table, string $column): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [$table, $column]
        );
    }
}
