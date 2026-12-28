<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Inventory\DataFixInput;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\SkyNetService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Operator fixes found on the shop floor (api-platform-products#118): the barcode printed on the box and the
 * physical count of a warehouse.
 *
 *   products:data:fix --domain=<t> --company=1 --barcode=2422:7895315018412 --stock=2422:18:10 [--dry-run]
 *   products:data:fix --domain=<t> --revert=/path/backup.json
 *
 * --barcode=<product>:<code>       records the code on the product (source "operator") and removes the same code
 *                                  from the company's other products, so the scan finds only this one.
 * --stock=<product>:<inventory>:<qty> sets the available quantity of that warehouse (creates the row if missing).
 * --name=<product>:<new name>      renames the product (e.g. the model printed on the box).
 *
 * Every applied run writes a JSON backup (rows before the change) to ~/backups and prints its path;
 * --revert=<file> restores exactly those rows.
 */
#[AsCommand(name: 'products:data:fix', description: '[products:data:fix] Grava código de barras da caixa e contagem física por depósito (com --dry-run, backup e --revert).')]
class ProductDataFixCommand extends DefaultCommand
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
        parent::__construct('products:data:fix');
    }

    protected function configure(): void
    {
        $this
            ->addOption('company', null, InputOption::VALUE_REQUIRED, 'ID da empresa (people)')
            ->addOption('barcode', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, '<produto>:<código> (repetível)')
            ->addOption('name', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, '<produto>:<nome novo> (repetível)')
            ->addOption('stock', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, '<produto>:<depósito>:<quantidade> (repetível)')
            ->addOption('revert', null, InputOption::VALUE_REQUIRED, 'Arquivo de backup a restaurar')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Só mostra o que mudaria');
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
        $db = $this->manager->getConnection();
        $revert = trim((string) $this->input->getOption('revert'));
        if ($revert !== '') {
            return $this->revert($db, $revert);
        }

        $company = (int) $this->input->getOption('company');
        if ($company < 1) {
            $this->output->writeln('<error>Informe --company.</error>');
            return Command::INVALID;
        }
        $barcodes = [];
        foreach ((array) $this->input->getOption('barcode') as $value) {
            $parsed = DataFixInput::barcode((string) $value);
            if ($parsed === null) {
                $this->output->writeln(sprintf('<error>--barcode inválido: %s (use produto:código)</error>', $value));
                return Command::INVALID;
            }
            $barcodes[] = $parsed;
        }
        $stocks = [];
        foreach ((array) $this->input->getOption('stock') as $value) {
            $parsed = DataFixInput::stock((string) $value);
            if ($parsed === null) {
                $this->output->writeln(sprintf('<error>--stock inválido: %s (use produto:depósito:quantidade)</error>', $value));
                return Command::INVALID;
            }
            $stocks[] = $parsed;
        }
        $names = [];
        foreach ((array) $this->input->getOption('name') as $value) {
            $parsed = DataFixInput::name((string) $value);
            if ($parsed === null) {
                $this->output->writeln(sprintf('<error>--name inválido: %s (use produto:nome)</error>', $value));
                return Command::INVALID;
            }
            $names[] = $parsed;
        }
        if ($barcodes === [] && $stocks === [] && $names === []) {
            $this->output->writeln('<error>Informe --barcode, --stock e/ou --name.</error>');
            return Command::INVALID;
        }

        $productIds = array_unique(array_merge(array_column($barcodes, 0), array_column($stocks, 0), array_column($names, 0)));
        foreach ($productIds as $id) {
            if ((int) $db->fetchOne('SELECT COUNT(*) FROM product WHERE id = :id AND company_id = :c', ['id' => $id, 'c' => $company]) !== 1) {
                $this->output->writeln(sprintf('<error>Produto %d não é da empresa %d.</error>', $id, $company));
                return Command::INVALID;
            }
        }
        foreach ($stocks as [, $inventory]) {
            if ((int) $db->fetchOne('SELECT COUNT(*) FROM inventory WHERE id = :id AND people_id = :c', ['id' => $inventory, 'c' => $company]) !== 1) {
                $this->output->writeln(sprintf('<error>Depósito %d não é da empresa %d.</error>', $inventory, $company));
                return Command::INVALID;
            }
        }

        $codes = array_values(array_unique(array_column($barcodes, 1)));
        $backup = [
            'domain' => (string) $this->input->getOption('domain'),
            'company' => $company,
            'created_at' => date('c'),
            'barcode_codes' => $codes,
            'product_barcode' => $codes === [] ? [] : $db->fetchAllAssociative(
                'SELECT b.* FROM product_barcode b JOIN product p ON p.id = b.product_id
                  WHERE p.company_id = :c AND b.code IN (:codes)',
                ['c' => $company, 'codes' => $codes],
                ['codes' => \Doctrine\DBAL\ArrayParameterType::STRING]
            ),
            'product_inventory' => [],
            'stock_keys' => [],
            'product_names' => [],
        ];
        foreach ($names as [$product, $name]) {
            $backup['product_names'][] = ['id' => $product, 'product' => (string) $db->fetchOne('SELECT product FROM product WHERE id = :id', ['id' => $product])];
        }
        foreach ($stocks as [$product, $inventory]) {
            $backup['stock_keys'][] = ['product_id' => $product, 'inventory_id' => $inventory];
            $row = $db->fetchAssociative(
                'SELECT * FROM product_inventory WHERE product_id = :p AND inventory_id = :i',
                ['p' => $product, 'i' => $inventory]
            );
            if ($row !== false) {
                $backup['product_inventory'][] = $row;
            }
        }

        $plan = [];
        foreach ($barcodes as [$product, $code]) {
            $others = array_values(array_unique(array_map('intval', array_column(array_filter(
                $backup['product_barcode'],
                static fn (array $r) => $r['code'] === $code && (int) $r['product_id'] !== $product
            ), 'product_id'))));
            $plan[] = ['barcode' => $code, 'product' => $product, 'removed_from' => $others];
        }
        foreach ($stocks as [$product, $inventory, $qty]) {
            $before = null;
            foreach ($backup['product_inventory'] as $row) {
                if ((int) $row['product_id'] === $product && (int) $row['inventory_id'] === $inventory) {
                    $before = (int) $row['available'];
                }
            }
            $plan[] = ['stock' => $product, 'inventory' => $inventory, 'before' => $before, 'after' => $qty];
        }

        foreach ($names as $i => [$product, $name]) {
            $plan[] = ['name' => $product, 'before' => $backup['product_names'][$i]['product'], 'after' => $name];
        }

        if ($this->input->getOption('dry-run')) {
            $this->output->writeln((string) json_encode(['dry_run' => true, 'plan' => $plan], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return Command::SUCCESS;
        }

        $file = $this->writeBackup($backup);
        $db->transactional(function (Connection $db) use ($barcodes, $stocks, $names, $company): void {
            foreach ($names as [$product, $name]) {
                $db->executeStatement('UPDATE product SET product = :n WHERE id = :p', ['n' => $name, 'p' => $product]);
            }
            foreach ($barcodes as [$product, $code]) {
                $db->executeStatement(
                    'DELETE b FROM product_barcode b JOIN product p ON p.id = b.product_id
                      WHERE p.company_id = :c AND b.code = :code AND b.product_id <> :p',
                    ['c' => $company, 'code' => $code, 'p' => $product]
                );
                $db->executeStatement(
                    "INSERT INTO product_barcode (product_id, variation_id, variation, code, source, created_at)
                     VALUES (:p, '', NULL, :code, 'operator', NOW())
                     ON DUPLICATE KEY UPDATE source = source",
                    ['p' => $product, 'code' => $code]
                );
            }
            foreach ($stocks as [$product, $inventory, $qty]) {
                $updated = $db->executeStatement(
                    'UPDATE product_inventory SET available = :q WHERE product_id = :p AND inventory_id = :i',
                    ['q' => $qty, 'p' => $product, 'i' => $inventory]
                );
                if ($updated === 0 && (int) $db->fetchOne('SELECT COUNT(*) FROM product_inventory WHERE product_id = :p AND inventory_id = :i', ['p' => $product, 'i' => $inventory]) === 0) {
                    $db->executeStatement(
                        'INSERT INTO product_inventory (product_id, inventory_id, available) VALUES (:p, :i, :q)',
                        ['p' => $product, 'i' => $inventory, 'q' => $qty]
                    );
                }
            }
        });

        $this->output->writeln((string) json_encode(['applied' => true, 'plan' => $plan, 'backup' => $file], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }

    private function writeBackup(array $backup): string
    {
        $dir = rtrim((string) (getenv('HOME') ?: sys_get_temp_dir()), '/') . '/backups';
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $file = sprintf('%s/products-data-fix-%s-%s.json', $dir, preg_replace('/[^a-z0-9.-]/i', '_', $backup['domain']), date('Ymd-His'));
        file_put_contents($file, json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        chmod($file, 0600);

        return $file;
    }

    private function revert(Connection $db, string $file): int
    {
        $backup = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($backup) || !isset($backup['company'])) {
            $this->output->writeln('<error>Backup inválido.</error>');
            return Command::INVALID;
        }
        $db->transactional(function (Connection $db) use ($backup): void {
            foreach ((array) ($backup['product_names'] ?? []) as $row) {
                $db->executeStatement('UPDATE product SET product = :n WHERE id = :p', ['n' => (string) $row['product'], 'p' => (int) $row['id']]);
            }
            foreach ((array) ($backup['barcode_codes'] ?? []) as $code) {
                $db->executeStatement(
                    'DELETE b FROM product_barcode b JOIN product p ON p.id = b.product_id WHERE p.company_id = :c AND b.code = :code',
                    ['c' => (int) $backup['company'], 'code' => (string) $code]
                );
            }
            foreach ((array) ($backup['product_barcode'] ?? []) as $row) {
                $db->insert('product_barcode', $row);
            }
            foreach ((array) ($backup['stock_keys'] ?? []) as $key) {
                $before = null;
                foreach ((array) ($backup['product_inventory'] ?? []) as $row) {
                    if ((int) $row['product_id'] === (int) $key['product_id'] && (int) $row['inventory_id'] === (int) $key['inventory_id']) {
                        $before = $row;
                    }
                }
                $params = ['p' => $key['product_id'], 'i' => $key['inventory_id']];
                if ($before === null) {
                    // The row did not exist: the fix created it.
                    $db->executeStatement('DELETE FROM product_inventory WHERE product_id = :p AND inventory_id = :i', $params);
                } else {
                    $db->executeStatement('UPDATE product_inventory SET available = :q WHERE product_id = :p AND inventory_id = :i', $params + ['q' => (int) $before['available']]);
                }
            }
        });
        $this->output->writeln(sprintf('Restaurado: %s', $file));

        return Command::SUCCESS;
    }
}
