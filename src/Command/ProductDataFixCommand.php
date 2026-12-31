<?php

namespace ControleOnline\Command;

use ControleOnline\Service\DatabaseSwitchService;
use ControleOnline\Service\Inventory\DataFixInput;
use ControleOnline\Service\LoggerService;
use ControleOnline\Service\ProductBarcodeRule;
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
 * --barcode=<product>:<code>       adds the code to the product (source "operator"). Refused when another product of
 *                                  the company has the code (variations of one product may share it).
 * --stock=<product>:<inventory>:<qty> sets the available quantity of that warehouse (creates the row if missing).
 * --name=<product>:<new name>      renames the product (e.g. the model printed on the box).
 *
 * Every applied run first writes a JSON backup (rows before the change, 0600) to ~/backups and stops if it
 * cannot; --revert=<file> restores exactly those rows, only in the same tenant database.
 *
 * --stock sets the available quantity directly (no purchase order): owner's decision of 28/12/2026 for the
 * shop-floor counts (api-platform-products#118); the backup keeps the previous value.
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
            'database' => (string) $db->getDatabase(),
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

        $rule = new ProductBarcodeRule();
        $claimed = [];
        foreach ($barcodes as [$product, $code]) {
            $normalized = ProductBarcodeRule::normalize($code);
            $other = $rule->conflict($db, $product, $code);
            if ($other === null && ($claimed[$normalized] ?? $product) !== $product) {
                $id = $claimed[$normalized];
                $other = ['id' => $id, 'name' => (string) $db->fetchOne('SELECT product FROM product WHERE id = :id', ['id' => $id])];
            }
            if ($other !== null) {
                $this->output->writeln('<error>' . ProductBarcodeRule::message($other['id'], $other['name']) . '</error>');
                return Command::INVALID;
            }
            $claimed[$normalized] = $product;
        }

        $plan = [];
        foreach ($barcodes as [$product, $code]) {
            $others = array_values(array_unique(array_map('intval', array_column(array_filter(
                $backup['product_barcode'],
                static fn (array $r) => $r['code'] === $code && (int) $r['product_id'] !== $product
            ), 'product_id'))));
            $plan[] = ['barcode' => $code, 'product' => $product, 'also_on' => $others];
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

        try {
            $file = $this->writeBackup($backup);
        } catch (\RuntimeException $error) {
            $this->output->writeln(sprintf('<error>Backup não gravado, nada foi alterado: %s</error>', $error->getMessage()));
            return Command::FAILURE;
        }
        $db->transactional(function (Connection $db) use ($barcodes, $stocks, $names, $company, $rule): void {
            foreach ($names as [$product, $name]) {
                $db->executeStatement('UPDATE product SET product = :n WHERE id = :p', ['n' => $name, 'p' => $product]);
            }
            foreach ($barcodes as [$product, $code]) {
                $db->executeStatement(
                    "INSERT INTO product_barcode (product_id, variation_id, variation, code, source, created_at)
                     VALUES (:p, '', NULL, :code, 'operator', NOW())
                     ON DUPLICATE KEY UPDATE source = source",
                    ['p' => $product, 'code' => $code]
                );
                $rule->sync($db, $product);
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
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('não foi possível criar ' . $dir);
        }
        $json = json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $file = sprintf(
            '%s/products-data-fix-%s-%s-%s.json',
            $dir,
            preg_replace('/[^a-z0-9.-]/i', '_', (string) $backup['domain']),
            date('Ymd-His'),
            bin2hex(random_bytes(3))
        );
        $previous = umask(0077);
        try {
            $handle = @fopen($file, 'x');
            if ($handle === false || fwrite($handle, $json) !== strlen($json) || !fclose($handle)) {
                throw new \RuntimeException('não foi possível gravar ' . $file);
            }
        } finally {
            umask($previous);
        }

        return $file;
    }

    private function revert(Connection $db, string $file): int
    {
        $backup = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($backup) || !isset($backup['company'], $backup['domain'])) {
            $this->output->writeln('<error>Backup inválido.</error>');
            return Command::INVALID;
        }
        $domain = (string) $this->input->getOption('domain');
        if ($backup['domain'] !== $domain || (isset($backup['database']) && $backup['database'] !== (string) $db->getDatabase())) {
            $this->output->writeln(sprintf('<error>O backup é de %s; o comando está em %s.</error>', $backup['domain'], $domain));
            return Command::INVALID;
        }
        $company = (int) $backup['company'];
        $ownProducts = static fn (array $ids): bool => $ids === [] || (int) $db->fetchOne(
            'SELECT COUNT(*) FROM product WHERE company_id = :c AND id IN (:ids)',
            ['c' => $company, 'ids' => array_values(array_unique($ids))],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER]
        ) === count(array_unique($ids));
        $ids = array_merge(
            array_map('intval', array_column((array) ($backup['product_barcode'] ?? []), 'product_id')),
            array_map('intval', array_column((array) ($backup['stock_keys'] ?? []), 'product_id')),
            array_map('intval', array_column((array) ($backup['product_names'] ?? []), 'id'))
        );
        if (!$ownProducts($ids)) {
            $this->output->writeln('<error>O backup cita produtos que não são da empresa.</error>');
            return Command::INVALID;
        }
        $db->transactional(function (Connection $db) use ($backup, $company): void {
            foreach ((array) ($backup['product_names'] ?? []) as $row) {
                $db->executeStatement('UPDATE product SET product = :n WHERE id = :p', ['n' => (string) $row['product'], 'p' => (int) $row['id']]);
            }
            foreach ((array) ($backup['barcode_codes'] ?? []) as $code) {
                $db->executeStatement(
                    'DELETE b FROM product_barcode b JOIN product p ON p.id = b.product_id WHERE p.company_id = :c AND b.code = :code',
                    ['c' => $company, 'code' => (string) $code]
                );
            }
            foreach ((array) ($backup['product_barcode'] ?? []) as $row) {
                $db->executeStatement(
                    'INSERT INTO product_barcode (product_id, variation_id, variation, code, source, created_at)
                     VALUES (:p, :vid, :v, :code, :source, :created)',
                    [
                        'p' => (int) $row['product_id'], 'vid' => (string) ($row['variation_id'] ?? ''),
                        'v' => $row['variation'] ?? null, 'code' => (string) $row['code'],
                        'source' => (string) ($row['source'] ?? 'operator'), 'created' => (string) ($row['created_at'] ?? date('Y-m-d H:i:s')),
                    ]
                );
                (new ProductBarcodeRule())->sync($db, (int) $row['product_id']);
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
