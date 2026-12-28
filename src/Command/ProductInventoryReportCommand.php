<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Read-only: where is the stock of a product, warehouse by warehouse (display "consulta" bug, Jagunços).
 *
 *   products:inventory:report --domain=<t> --company=1 --code=<EAN|SKU|P<id>|id|name part> [--code=...] [--json]
 *
 * Shows the matching products (by barcode, SKU, id or name), the warehouses (type, supplier) with
 * available/sales/purchases/transit, and the merge target of products merged by the Mercado Livre
 * duplicate merge. Never writes.
 */
#[AsCommand(name: 'products:inventory:report', description: 'Só leitura: estoque por depósito dos produtos achados por EAN, SKU, id ou nome.')]
class ProductInventoryReportCommand extends DefaultCommand
{
    public function __construct(
        LockFactory $lockFactory,
        DatabaseSwitchService $databaseSwitchService,
        LoggerService $loggerService,
        SkyNetService $skyNetService,
        private readonly EntityManagerInterface $manager,
    ) {
        $this->lockFactory = $lockFactory;
        $this->databaseSwitchService = $databaseSwitchService;
        $this->loggerService = $loggerService;
        $this->skyNetService = $skyNetService;
        parent::__construct('products:inventory:report');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people)')
            ->addOption('code', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'EAN, SKU, P<id>, id ou parte do nome (repetível)')
            ->addOption('warehouses', null, InputOption::VALUE_NONE, 'Lista também os depósitos da empresa com a soma dos saldos');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (trim((string) $input->getOption('domain')) === '') {
            $output->writeln('<error>Informe --domain=<domínio do tenant>.</error>');
            return Command::INVALID;
        }

        return parent::execute($input, $output);
    }

    protected function runCommand(): int
    {
        $company = (int) $this->input->getOption('company');
        if ($company < 1) {
            $this->output->writeln('<error>Informe --company.</error>');
            return Command::INVALID;
        }
        $db = $this->manager->getConnection();
        $result = ['company' => $company, 'products' => []];

        if ($this->input->getOption('warehouses')) {
            $result['warehouses'] = $db->fetchAllAssociative(
                'SELECT i.id, i.inventory AS name, i.type, i.supplier_id, COUNT(pi.id) AS line_count, COALESCE(SUM(pi.available), 0) AS available_sum
                   FROM inventory i LEFT JOIN product_inventory pi ON pi.inventory_id = i.id
                  WHERE i.people_id = :c GROUP BY i.id, i.inventory, i.type, i.supplier_id ORDER BY i.id',
                ['c' => $company]
            );
        }

        foreach ((array) $this->input->getOption('code') as $code) {
            $code = trim((string) $code);
            if ($code === '') {
                continue;
            }
            $numeric = ctype_digit($code) ? ltrim($code, '0') : strtoupper($code);
            $ids = $db->fetchFirstColumn(
                'SELECT DISTINCT p.id FROM product p
                   LEFT JOIN product_barcode b ON b.product_id = p.id
                  WHERE p.company_id = :c AND (p.sku = :code OR p.id = :pid OR p.product LIKE :like
                        OR (b.code IS NOT NULL AND (b.code = :code OR TRIM(LEADING "0" FROM b.code) = :num)))
                  ORDER BY p.id LIMIT 40',
                [
                    'c' => $company, 'code' => $code, 'num' => $numeric,
                    'pid' => (int) preg_replace('/^P/i', '', $code), 'like' => '%' . $code . '%',
                ]
            );
            $entry = ['query' => $code, 'matches' => []];
            foreach ($ids as $id) {
                $product = $db->fetchAssociative(
                    'SELECT id, product, sku, price, active, type, default_in_inventory_id, default_out_inventory_id FROM product WHERE id = :id',
                    ['id' => $id]
                );
                $product['barcodes'] = $this->safe(fn () => $db->fetchFirstColumn('SELECT DISTINCT code FROM product_barcode WHERE product_id = :id', ['id' => $id]));
                $product['merged_into'] = $this->safe(fn () => $db->fetchOne(
                    "SELECT de.data_value FROM extra_data de JOIN extra_fields ef ON ef.id = de.extra_fields_id
                      WHERE ef.field_name = 'merged_into' AND de.entity_name = 'Product' AND de.entity_id = :id ORDER BY de.id DESC LIMIT 1",
                    ['id' => (string) $id]
                ));
                $product['stock'] = $db->fetchAllAssociative(
                    'SELECT pi.inventory_id, i.inventory AS warehouse, i.type, i.supplier_id, i.people_id,
                            pi.available, pi.sales, pi.purchases, pi.transit, pi.minimum, pi.maximum, pi.external_stock
                       FROM product_inventory pi JOIN inventory i ON i.id = pi.inventory_id
                      WHERE pi.product_id = :id ORDER BY pi.inventory_id',
                    ['id' => $id]
                );
                $entry['matches'][] = $product;
            }
            $result['products'][] = $entry;
        }

        $this->output->writeln((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }

    private function safe(callable $read): mixed
    {
        try {
            return $read();
        } catch (\Throwable) {
            return null;
        }
    }
}
