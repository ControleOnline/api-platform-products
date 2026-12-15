<?php

declare(strict_types=1);

namespace DoctrineMigrations\Products;

use ControleOnline\Migration\TenantAwareMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * Stock/price auto management per stock (api-platform-products#27): flags, price range, Full restock
 * rule (channel suggestion × limit %, cap) and the trace of the last calculation, all on product_inventory.
 */
final class Version20261215210000 extends TenantAwareMigration
{
    private const COLUMNS = [
        'auto_manage_stock' => 'TINYINT(1) NOT NULL DEFAULT 1',
        'auto_manage_price' => 'TINYINT(1) NOT NULL DEFAULT 1',
        'minimum_price' => 'DECIMAL(10,2) DEFAULT NULL',
        'maximum_price' => 'DECIMAL(10,2) DEFAULT NULL',
        'restock_limit_pct' => 'DECIMAL(5,2) DEFAULT NULL',
        'restock_max_quantity' => 'INT DEFAULT NULL',
        'restock_suggestion' => 'INT DEFAULT NULL',
        'restock_suggestion_source' => 'VARCHAR(32) DEFAULT NULL',
        'restock_suggestion_at' => 'DATETIME DEFAULT NULL',
        'external_stock' => 'DOUBLE PRECISION DEFAULT NULL',
        'auto_managed_at' => 'DATETIME DEFAULT NULL',
        'auto_manage_log' => 'JSON DEFAULT NULL',
    ];

    public function getDescription(): string
    {
        return 'product_inventory: auto management flags, price range and Full restock fields';
    }

    public function up(Schema $schema): void
    {
        // inventory.type was an ENUM without a marketplace warehouse; keep every current value and add "fulfillment".
        $inventoryType = $this->columnType('inventory', 'type');
        if ($inventoryType !== null && str_starts_with($inventoryType, 'enum(') && !str_contains($inventoryType, "'fulfillment'")) {
            $values = substr($inventoryType, 5, -1);
            $this->addSql(sprintf(
                "ALTER TABLE `inventory` MODIFY `type` ENUM(%s,'fulfillment') CHARACTER SET utf8 NOT NULL DEFAULT 'internal'",
                $values
            ));
        }

        if (!$this->tableExists('product_inventory')) {
            return;
        }

        foreach (self::COLUMNS as $column => $definition) {
            if (!$this->columnExists('product_inventory', $column)) {
                $this->addSql(sprintf('ALTER TABLE `product_inventory` ADD `%s` %s', $column, $definition));
            }
        }
    }

    public function down(Schema $schema): void
    {
        if (!$this->tableExists('product_inventory')) {
            return;
        }

        foreach (array_keys(self::COLUMNS) as $column) {
            if ($this->columnExists('product_inventory', $column)) {
                $this->addSql(sprintf('ALTER TABLE `product_inventory` DROP `%s`', $column));
            }
        }
    }

    private function tableExists(string $table): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );
    }

    private function columnType(string $table, string $column): ?string
    {
        $type = $this->connection->fetchOne(
            'SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [$table, $column]
        );

        return is_string($type) ? strtolower($type) : null;
    }

    private function columnExists(string $table, string $column): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [$table, $column]
        );
    }
}
