<?php

namespace ControleOnline\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Price floor snapshot (api-platform-products#48): the price of each product on the day the price automation is
 * turned on. While the cost of the product is only an estimate, the automatic minimum price never goes below it
 * (config auto-manage-price-floor-enabled). Floor = the price the listing has TODAY on Mercado Livre (highest
 * active listing price of the product); the product price is only the fallback when the product has no listing price.
 * The ERP price may be outdated and must never raise a listing by itself. fromMarketplaceSnapshot() sets the floors
 * from a snapshot of mercadolivre:pricing:sync --snapshot (price per listing). Written with DBAL, backup JSON before every change, one transaction.
 */
class ProductPriceFloorService
{
    private const EXCLUDED_TYPES = ['custom', 'component', 'manufactured', 'recipe', 'service'];

    public function __construct(private readonly EntityManagerInterface $manager)
    {
    }

    /** $refresh = also overwrite floors already stored (default: only products without a floor). */
    public function snapshot(int $companyId, bool $refresh = false, bool $dryRun = false, ?string $backupDir = null): array
    {
        $connection = $this->connection();
        $products = $connection->fetchAllAssociative(
            'SELECT p.id, p.sku, p.price, p.price_floor FROM product p
              WHERE p.company_id = :company AND p.active = 1 AND p.type NOT IN (:types) ORDER BY p.id',
            ['company' => $companyId, 'types' => self::EXCLUDED_TYPES],
            ['types' => ArrayParameterType::STRING]
        );
        $listing = [];
        try {
            foreach ($connection->fetchAllAssociative(
                "SELECT psi.product_id, MAX(psi.price) AS price FROM product_showcase_item psi
                   INNER JOIN product_showcase ps ON ps.id = psi.showcase_id
                   INNER JOIN product p ON p.id = psi.product_id
                  WHERE p.company_id = ? AND ps.integration_key = 'mercadolivre' AND psi.active = 1 AND psi.price > 0
                  GROUP BY psi.product_id",
                [$companyId]
            ) as $row) {
                $listing[(int) $row['product_id']] = (float) $row['price'];
            }
        } catch (\Throwable) {
            $listing = [];
        }

        $changes = [];
        $items = [];
        foreach ($products as $product) {
            $id = (int) $product['id'];
            $floor = round(($listing[$id] ?? 0.0) > 0 ? $listing[$id] : (float) $product['price'], 2);
            $current = $product['price_floor'] !== null ? (float) $product['price_floor'] : null;
            $action = 'keep';
            if ($floor > 0 && ($current === null || ($refresh && abs($current - $floor) >= 0.005))) {
                $action = 'set';
                $changes[$id] = $floor;
            }
            $items[] = ['product_id' => $id, 'sku' => (string) $product['sku'], 'price' => (float) $product['price'], 'ml_price' => $listing[$id] ?? null, 'previous_floor' => $current, 'floor' => $action === 'set' ? $floor : $current, 'action' => $action];
        }

        $summary = ['company' => $companyId, 'products' => count($products), 'changes' => count($changes), 'dry_run' => $dryRun, 'backup' => null, 'items' => $items];
        if ($dryRun || $changes === []) {
            return $summary;
        }
        if ($backupDir !== null) {
            $summary['backup'] = $this->backup($companyId, array_keys($changes), $backupDir);
        }
        $this->transactional(function (Connection $connection) use ($changes): void {
            $now = date('Y-m-d H:i:s');
            foreach ($changes as $id => $floor) {
                $connection->executeStatement('UPDATE product SET price_floor = ?, price_floor_at = ? WHERE id = ?', [number_format($floor, 2, '.', ''), $now, $id]);
            }
        });

        return $summary;
    }

    /**
     * Floors from the Mercado Livre price snapshot (rows: product_id, item_id, price): floor = the snapshot price of
     * the listing of the product (highest when the product has more than one listing). Products without a row keep
     * their floor. Backup first, one transaction.
     */
    public function fromMarketplaceSnapshot(int $companyId, string $file, bool $dryRun = false, ?string $backupDir = null): array
    {
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || !is_array($data['rows'] ?? null)) {
            throw new \RuntimeException('Snapshot inválido: ' . $file);
        }
        $prices = [];
        foreach ($data['rows'] as $row) {
            $id = (int) ($row['product_id'] ?? 0);
            if ($id > 0 && is_numeric($row['price'] ?? null) && (float) $row['price'] > 0) {
                $prices[$id] = max($prices[$id] ?? 0.0, round((float) $row['price'], 2));
            }
        }
        $current = [];
        if ($prices !== []) {
            foreach ($this->connection()->fetchAllAssociative(
                'SELECT id, sku, price, price_floor FROM product WHERE company_id = :company AND id IN (:ids)',
                ['company' => $companyId, 'ids' => array_keys($prices)],
                ['ids' => ArrayParameterType::INTEGER]
            ) as $row) {
                $current[(int) $row['id']] = $row;
            }
        }
        $changes = [];
        $items = [];
        foreach ($current as $id => $row) {
            $previous = $row['price_floor'] !== null ? (float) $row['price_floor'] : null;
            $set = $previous === null || abs($previous - $prices[$id]) >= 0.005;
            if ($set) {
                $changes[$id] = $prices[$id];
            }
            $items[] = ['product_id' => $id, 'sku' => (string) $row['sku'], 'price' => (float) $row['price'], 'ml_price' => $prices[$id], 'previous_floor' => $previous, 'floor' => $prices[$id], 'action' => $set ? 'set' : 'keep'];
        }
        $summary = ['company' => $companyId, 'products' => count($current), 'changes' => count($changes), 'dry_run' => $dryRun, 'backup' => null, 'items' => $items];
        if ($dryRun || $changes === []) {
            return $summary;
        }
        if ($backupDir !== null) {
            $summary['backup'] = $this->backup($companyId, array_keys($changes), $backupDir);
        }
        $this->transactional(function (Connection $connection) use ($changes): void {
            $now = date('Y-m-d H:i:s');
            foreach ($changes as $id => $floor) {
                $connection->executeStatement('UPDATE product SET price_floor = ?, price_floor_at = ? WHERE id = ?', [number_format($floor, 2, '.', ''), $now, $id]);
            }
        });

        return $summary;
    }

    /** Removes every floor of the company (backup first). */
    public function clear(int $companyId, bool $dryRun = false, ?string $backupDir = null): array
    {
        $ids = array_map('intval', $this->connection()->fetchFirstColumn('SELECT id FROM product WHERE company_id = ? AND price_floor IS NOT NULL', [$companyId]));
        $summary = ['company' => $companyId, 'cleared' => count($ids), 'dry_run' => $dryRun, 'backup' => null];
        if ($dryRun || $ids === []) {
            return $summary;
        }
        if ($backupDir !== null) {
            $summary['backup'] = $this->backup($companyId, $ids, $backupDir);
        }
        $this->transactional(static function (Connection $connection) use ($ids): void {
            $connection->executeStatement('UPDATE product SET price_floor = NULL, price_floor_at = NULL WHERE id IN (:ids)', ['ids' => $ids], ['ids' => ArrayParameterType::INTEGER]);
        });

        return $summary;
    }

    public function restore(string $file, bool $dryRun = false): array
    {
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || !is_array($data['rows'] ?? null)) {
            throw new \RuntimeException('Backup inválido: ' . $file);
        }
        if (!$dryRun) {
            $this->transactional(static function (Connection $connection) use ($data): void {
                foreach ($data['rows'] as $row) {
                    $connection->executeStatement('UPDATE product SET price_floor = ?, price_floor_at = ? WHERE id = ?', [$row['price_floor'], $row['price_floor_at'], (int) $row['id']]);
                }
            });
        }

        return ['restored' => count($data['rows']), 'dry_run' => $dryRun];
    }

    /**
     * Turns the price automation with floor on (auto-manage-price-enabled = 1, auto-manage-price-floor-enabled = 1)
     * or off (auto-manage-price-enabled = 0; the floors stay stored). Returns the previous values.
     */
    public function setPriceAutomation(int $companyId, bool $enabled, bool $dryRun = false): array
    {
        $values = $enabled
            ? ['auto-manage-price-enabled' => '1', 'auto-manage-price-floor-enabled' => '1']
            : ['auto-manage-price-enabled' => '0'];
        $previous = [];
        foreach (array_keys($values) as $key) {
            $value = $this->connection()->fetchOne('SELECT config_value FROM config WHERE people_id = ? AND config_key = ?', [$companyId, $key]);
            $previous[$key] = $value === false ? null : $value;
        }
        if (!$dryRun) {
            $this->transactional(function (Connection $connection) use ($companyId, $values): void {
                $module = $connection->fetchOne("SELECT id FROM module WHERE name IN ('products', 'config', 'common') ORDER BY FIELD(name, 'products', 'config', 'common') LIMIT 1");
                foreach ($values as $key => $value) {
                    $updated = $connection->executeStatement('UPDATE config SET config_value = ? WHERE people_id = ? AND config_key = ?', [$value, $companyId, $key]);
                    if ($updated === 0 && $connection->fetchOne('SELECT COUNT(*) FROM config WHERE people_id = ? AND config_key = ?', [$companyId, $key]) == 0) {
                        $connection->insert('config', ['people_id' => $companyId, 'config_key' => $key, 'config_value' => $value, 'visibility' => 'private', 'module_id' => (int) $module, 'context' => 'products']);
                    }
                }
            });
        }

        return ['company' => $companyId, 'previous' => $previous, 'new' => $values, 'dry_run' => $dryRun];
    }

    private function backup(int $companyId, array $ids, string $backupDir): string
    {
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
            throw new \RuntimeException('Não consegui criar a pasta de backup ' . $backupDir);
        }
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT id, sku, price, price_floor, price_floor_at FROM product WHERE id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $database = (string) $this->connection()->getDatabase();
        $file = sprintf('%s/products-price-floor-%s-c%d-%s.json', rtrim($backupDir, '/'), preg_replace('/[^A-Za-z0-9_.-]/', '_', $database), $companyId, date('Ymd-His'));
        if (@file_put_contents($file, json_encode(['company' => $companyId, 'database' => $database, 'created_at' => date('c'), 'rows' => $rows], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
            throw new \RuntimeException('Não consegui gravar o backup ' . $file);
        }

        return $file;
    }

    private function transactional(callable $fn): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $fn($connection);
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    private function connection(): Connection
    {
        return $this->manager->getConnection();
    }
}
