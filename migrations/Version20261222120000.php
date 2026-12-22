<?php

declare(strict_types=1);

namespace DoctrineMigrations\Products;

use ControleOnline\Migration\TenantAwareMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * Stock rules (api-platform-products#75): per-product exceptions (NULL = inherit from store/company) and the
 * "Avise-me quando chegar" list (product_stock_alert).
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
        return 'product: use_stock, sell_without_stock, show_out_of_stock; product_stock_alert';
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

        $this->addSql('CREATE TABLE IF NOT EXISTS `product_stock_alert` (
  `id` INT AUTO_INCREMENT NOT NULL,
  `company_id` INT NOT NULL,
  `product_id` INT NOT NULL,
  `showcase_id` INT DEFAULT NULL,
  `people_id` INT DEFAULT NULL,
  `name` VARCHAR(120) DEFAULT NULL,
  `email` VARCHAR(190) DEFAULT NULL,
  `phone` VARCHAR(40) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `notified_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_stock_alert_pending` (`product_id`, `notified_at`),
  KEY `product_stock_alert_company` (`company_id`)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS `product_stock_alert`');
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
