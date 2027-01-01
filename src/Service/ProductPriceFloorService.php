<?php

namespace ControleOnline\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Maintenance of product.price_floor (api-platform-products#26). The floor is calculated by the auto management from
 * the real cost and the configured components (ProductAutoManageService::recalculate); the snapshot floor of #48
 * (price of the day, while the cost was an estimate) no longer exists. This service only clears/restores the stored
 * floors and turns the price automation on/off. Written with DBAL, backup JSON before every change, one transaction.
 */
class ProductPriceFloorService
{
    public function __construct(private readonly EntityManagerInterface $manager)
    {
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
     * Turns the price automation on (auto-manage-price-enabled = 1) or off (= 0; the floors stay stored). Returns the
     * previous values.
     */
    public function setPriceAutomation(int $companyId, bool $enabled, bool $dryRun = false): array
    {
        $values = ['auto-manage-price-enabled' => $enabled ? '1' : '0'];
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
