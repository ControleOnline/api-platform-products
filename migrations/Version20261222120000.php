<?php

declare(strict_types=1);

namespace DoctrineMigrations\Products;

use ControleOnline\Migration\TenantAwareMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * Stock rules (api-platform-products#75): per-product exceptions (NULL = inherit from store/company).
 * "Avise-me quando chegar" uses the `integration` table (no table of its own).
 */
final class Version20261222120000 extends TenantAwareMigration
{
    private const COLUMNS = [
        'use_stock' => 'TINYINT(1) DEFAULT NULL',
        'sell_without_stock' => 'TINYINT(1) DEFAULT NULL',
        'show_out_of_stock' => 'TINYINT(1) DEFAULT NULL',
    ];

    public function getDescription(): string
    {
        return 'product: use_stock, sell_without_stock, show_out_of_stock';
    }

    public function up(Schema $schema): void
    {
        if ($this->tableExists('product')) {
            foreach (self::COLUMNS as $column => $definition) {
                if (!$this->columnExists('product', $column)) {
                    $this->addSql(sprintf('ALTER TABLE `product` ADD `%s` %s', $column, $definition));
                }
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
