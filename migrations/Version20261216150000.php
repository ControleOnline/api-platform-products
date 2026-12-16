<?php

declare(strict_types=1);

namespace DoctrineMigrations\Products;

use ControleOnline\Migration\TenantAwareMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * Product cost (api-platform-products#48): the real cost when known, or an estimate (a share of the sale price)
 * flagged by cost_estimated while the real purchase prices do not arrive; price_floor = price snapshot the minimum
 * price never goes below while the cost is only an estimate.
 */
final class Version20261216150000 extends TenantAwareMigration
{
    private const COLUMNS = [
        'cost_price' => 'DECIMAL(12,4) DEFAULT NULL',
        'cost_estimated' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'cost_source' => 'VARCHAR(40) DEFAULT NULL',
        'cost_updated_at' => 'DATETIME DEFAULT NULL',
        'price_floor' => 'DECIMAL(12,2) DEFAULT NULL',
        'price_floor_at' => 'DATETIME DEFAULT NULL',
    ];

    public function getDescription(): string
    {
        return 'product: cost_price, cost_estimated, cost_source, cost_updated_at, price_floor, price_floor_at';
    }

    public function up(Schema $schema): void
    {
        if (!$this->tableExists('product')) {
            return;
        }

        foreach (self::COLUMNS as $column => $definition) {
            if (!$this->columnExists('product', $column)) {
                $this->addSql(sprintf('ALTER TABLE `product` ADD `%s` %s', $column, $definition));
            }
        }
    }

    public function down(Schema $schema): void
    {
        if (!$this->tableExists('product')) {
            return;
        }

        foreach (array_keys(self::COLUMNS) as $column) {
            if ($this->columnExists('product', $column)) {
                $this->addSql(sprintf('ALTER TABLE `product` DROP `%s`', $column));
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

    private function columnExists(string $table, string $column): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [$table, $column]
        );
    }
}
