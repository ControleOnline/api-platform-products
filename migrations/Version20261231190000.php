<?php

declare(strict_types=1);

namespace DoctrineMigrations\Products;

use ControleOnline\Migration\TenantAwareMigration;
use ControleOnline\Service\ProductBarcodeRule;
use Doctrine\DBAL\Schema\Schema;

/**
 * One barcode per product in each company (app-community#2343). With duplicates already stored the unique index is
 * not created: they are printed and `products:barcodes:duplicates --lock` creates it after the cleanup.
 */
final class Version20261231190000 extends TenantAwareMigration
{
    public function getDescription(): string
    {
        return 'product_barcode: company_id, owner_code and unique barcode per company';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $report = (new ProductBarcodeRule())->apply($this->connection);
        foreach ($report['warnings'] as $warning) {
            $this->warnIf(true, $warning);
        }
        foreach ($report['duplicates'] as $group) {
            $this->write(sprintf(
                'Código duplicado %s (empresa %d): produtos %s',
                $group['code'],
                $group['company_id'],
                implode(', ', array_column($group['products'], 'id'))
            ));
        }
        if (!$report['locked']) {
            $this->write('Índice único NÃO criado; limpe os duplicados e rode products:barcodes:duplicates --lock.');
        }
    }

    public function down(Schema $schema): void
    {
        // The rule is kept.
    }
}
