<?php

declare(strict_types=1);

namespace DoctrineMigrations\Products;

use ControleOnline\Migration\TenantAwareMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * "Avise-me quando chegar" (api-platform-products#75) uses the `integration` table (Messenger), not a table of its
 * own: drops product_stock_alert, created by Version20261222120000 in staging.
 */
final class Version20261222140000 extends TenantAwareMigration
{
    public function getDescription(): string
    {
        return 'drop product_stock_alert (stock alerts live in integration)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS `product_stock_alert`');
    }

    public function down(Schema $schema): void
    {
        // Intentionally empty: the table is not part of the model anymore.
    }
}
