<?php

namespace ControleOnline\Service\Inventory;

use ControleOnline\Service\Inventory\InventoryMergePlanner as Plan;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Merges one warehouse (inventory) into another of the same company (api-platform-products#65).
 *
 * The system keeps the stock in product_inventory counters and has neither an internal transfer between warehouses
 * of the same company nor a soft delete for inventory, so this is the official path to retire a warehouse:
 * rows only in the source move to the target; rows in both are merged (sum or keep the quantities, min/max from the
 * source or the target); order lines, product defaults, showcase items/links and the given JSON configs are repointed;
 * with $deleteSource the source warehouse is deleted once it has no rows and no references left.
 * A JSON backup is written before any change; restore() undoes it by difference (sales booked after the merge stay).
 */
class InventoryMergeService
{
    private const ROW_FIELDS = [
        'id', 'inventory_id', 'product_id', 'available', 'sales', 'purchases', 'transit', 'minimum', 'maximum',
        'auto_manage_stock', 'auto_manage_price', 'minimum_price', 'maximum_price', 'restock_limit_pct',
        'restock_max_quantity', 'restock_suggestion', 'restock_suggestion_source', 'restock_suggestion_at',
        'external_stock', 'auto_managed_at', 'auto_manage_log',
    ];

    /** table => column, the references repointed by id (backup keeps the ids). */
    private const REFERENCES = [
        'order_product_in' => ['order_product', 'in_inventory_id'],
        'order_product_out' => ['order_product', 'out_inventory_id'],
        'product_default_in' => ['product', 'default_in_inventory_id'],
        'product_default_out' => ['product', 'default_out_inventory_id'],
        'showcase_item_out' => ['product_showcase_item', 'out_inventory_id'],
    ];

    public function __construct(private readonly EntityManagerInterface $manager)
    {
    }

    /**
     * @param list<string> $configKeys
     * @return array<string, mixed>
     */
    public function merge(
        int $companyId,
        int $fromId,
        int $intoId,
        string $quantities = Plan::QUANTITIES_SUM,
        string $minMax = Plan::MINMAX_FROM,
        array $configKeys = [],
        bool $deleteSource = false,
        bool $dryRun = false,
        ?string $backupDir = null,
    ): array {
        if (!in_array($quantities, [Plan::QUANTITIES_SUM, Plan::QUANTITIES_KEEP], true)
            || !in_array($minMax, [Plan::MINMAX_FROM, Plan::MINMAX_INTO], true)) {
            throw new \InvalidArgumentException('Use --quantities=sum|keep e --minmax=from|into.');
        }
        if ($fromId === $intoId) {
            throw new \InvalidArgumentException('Origem e destino são o mesmo depósito.');
        }
        $connection = $this->connection();
        $from = $this->inventory($connection, $fromId, $companyId);
        $into = $this->inventory($connection, $intoId, $companyId);
        if ($from === null || $into === null) {
            throw new \InvalidArgumentException('Os dois depósitos precisam existir e ser da empresa informada.');
        }

        $sourceRows = $this->rows($connection, $fromId);
        $targetRows = [];
        foreach ($this->rows($connection, $intoId) as $row) {
            $targetRows[(int) $row['product_id']] = $row;
        }

        $rows = [];
        $units = ['moved' => 0.0, 'added' => 0.0, 'dropped' => 0.0];
        foreach ($sourceRows as $row) {
            $productId = (int) $row['product_id'];
            $target = $targetRows[$productId] ?? null;
            if ($target === null) {
                $rows[] = ['action' => 'move', 'id' => (int) $row['id'], 'product_id' => $productId, 'available' => (float) $row['available']];
                $units['moved'] += (float) $row['available'];
                continue;
            }
            $change = Plan::mergeRow($row, $target, $quantities, $minMax);
            $units[$quantities === Plan::QUANTITIES_SUM ? 'added' : 'dropped'] += (float) $row['available'];
            $rows[] = [
                'action' => 'merge',
                'product_id' => $productId,
                'from_row' => $row,
                'into_id' => (int) $target['id'],
                'into_before' => $target,
                'delta' => $change['delta'],
                'set' => $change['set'],
            ];
        }

        $references = [];
        foreach (self::REFERENCES as $name => [$table, $column]) {
            $references[$name] = array_map('intval', $connection->fetchFirstColumn(
                sprintf('SELECT id FROM %s WHERE %s = ? ORDER BY id', $table, $column),
                [$fromId]
            ));
        }
        $showcaseLinks = [];
        foreach ($connection->fetchFirstColumn('SELECT product_showcase_id FROM product_showcase_inventory WHERE inventory_id = ?', [$fromId]) as $showcaseId) {
            $exists = (bool) $connection->fetchOne(
                'SELECT 1 FROM product_showcase_inventory WHERE product_showcase_id = ? AND inventory_id = ?',
                [(int) $showcaseId, $intoId]
            );
            $showcaseLinks[] = ['product_showcase_id' => (int) $showcaseId, 'target_existed' => $exists];
        }

        $configs = [];
        foreach (array_values(array_unique(array_filter($configKeys))) as $key) {
            foreach ($connection->fetchAllAssociative('SELECT id, config_key, config_value FROM config WHERE people_id = ? AND config_key = ?', [$companyId, $key]) as $config) {
                $decoded = json_decode((string) $config['config_value'], true);
                if (!is_array($decoded)) {
                    continue;
                }
                [$new, $count] = Plan::replaceInventoryId($decoded, $fromId, $intoId);
                if ($count > 0) {
                    $configs[] = [
                        'id' => (int) $config['id'],
                        'config_key' => (string) $config['config_key'],
                        'before' => (string) $config['config_value'],
                        'after' => (string) json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ];
                }
            }
        }

        $summary = [
            'company' => $companyId,
            'from' => $from,
            'into' => $into,
            'quantities' => $quantities,
            'minmax' => $minMax,
            'dry_run' => $dryRun,
            'rows' => [
                'moved' => count(array_filter($rows, static fn(array $r): bool => $r['action'] === 'move')),
                'merged' => count(array_filter($rows, static fn(array $r): bool => $r['action'] === 'merge')),
                'minmax_from_source' => count(array_filter($rows, static fn(array $r): bool => $r['action'] === 'merge' && array_key_exists('minimum', $r['set']))),
            ],
            'units' => array_map(static fn(float $v): float => round($v, 4), $units),
            'references' => array_map('count', $references) + ['showcase_links' => count($showcaseLinks)],
            'configs' => array_map(static fn(array $c): array => ['key' => $c['config_key'], 'before' => $c['before'], 'after' => $c['after']], $configs),
            'delete_source' => $deleteSource,
            'source_deleted' => false,
            'backup' => null,
            'items' => array_map(static fn(array $r): array => $r['action'] === 'move'
                ? ['product_id' => $r['product_id'], 'action' => 'move', 'available' => $r['available']]
                : ['product_id' => $r['product_id'], 'action' => 'merge', 'from_available' => (float) $r['from_row']['available'],
                    'into_available' => (float) $r['into_before']['available'], 'delta' => $r['delta'],
                    'set' => array_diff_key($r['set'], ['auto_manage_log' => true])], $rows),
        ];
        if ($dryRun) {
            return $summary;
        }

        $backup = [
            'company' => $companyId,
            'database' => (string) $connection->getDatabase(),
            'created_at' => date('c'),
            'from' => $from,
            'into' => $into,
            'quantities' => $quantities,
            'minmax' => $minMax,
            'rows' => $rows,
            'references' => $references,
            'showcase_links' => $showcaseLinks,
            'configs' => $configs,
            'source_deleted' => false,
        ];
        $file = $this->writeBackup($backup, $backupDir ?? getcwd() . '/var/backups');
        $summary['backup'] = $file;

        $this->transactional(function (Connection $connection) use ($rows, $references, $showcaseLinks, $configs, $fromId, $intoId): void {
            foreach ($rows as $row) {
                if ($row['action'] === 'move') {
                    $connection->executeStatement('UPDATE product_inventory SET inventory_id = ? WHERE id = ?', [$intoId, $row['id']]);
                    continue;
                }
                $this->applyChange($connection, $row['into_id'], $row['delta'], $row['set']);
                $connection->executeStatement('DELETE FROM product_inventory WHERE id = ?', [(int) $row['from_row']['id']]);
            }
            foreach ($references as $name => $ids) {
                [$table, $column] = self::REFERENCES[$name];
                foreach (array_chunk($ids, 500) as $chunk) {
                    $connection->executeStatement(
                        sprintf('UPDATE %s SET %s = ? WHERE id IN (%s) AND %s = ?', $table, $column, implode(',', array_map('intval', $chunk)), $column),
                        [$intoId, $fromId]
                    );
                }
            }
            foreach ($showcaseLinks as $link) {
                if (!$link['target_existed']) {
                    $connection->executeStatement('INSERT IGNORE INTO product_showcase_inventory (product_showcase_id, inventory_id) VALUES (?, ?)', [$link['product_showcase_id'], $intoId]);
                }
                $connection->executeStatement('DELETE FROM product_showcase_inventory WHERE product_showcase_id = ? AND inventory_id = ?', [$link['product_showcase_id'], $fromId]);
            }
            foreach ($configs as $config) {
                $connection->executeStatement('UPDATE config SET config_value = ? WHERE id = ?', [$config['after'], $config['id']]);
            }
        });

        if ($deleteSource) {
            $left = $this->remainingReferences($connection, $fromId);
            $summary['source_remaining_references'] = $left;
            if (array_sum($left) === 0) {
                $connection->executeStatement('DELETE FROM inventory WHERE id = ? AND people_id = ?', [$fromId, $companyId]);
                $summary['source_deleted'] = true;
                $backup['source_deleted'] = true;
                $this->rewriteBackup($file, $backup);
            }
        }

        return $summary;
    }

    /** Undoes a merge from its backup, by difference: quantities booked after the merge are kept. */
    public function restore(string $file, bool $dryRun = false): array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($data) || !isset($data['from']['id'], $data['into']['id'], $data['rows'])) {
            throw new \InvalidArgumentException('Backup inválido: ' . $file);
        }
        $connection = $this->connection();
        if ((string) $connection->getDatabase() !== (string) ($data['database'] ?? '')) {
            throw new \InvalidArgumentException(sprintf('O backup é da base %s; o comando está na base %s.', $data['database'] ?? '?', $connection->getDatabase()));
        }
        $fromId = (int) $data['from']['id'];
        $intoId = (int) $data['into']['id'];
        $report = ['backup' => $file, 'dry_run' => $dryRun, 'inventory_recreated' => false, 'moved_back' => 0, 'merged_back' => 0, 'kept_fields' => [], 'references' => 0, 'configs' => 0, 'configs_kept' => []];

        $this->transactional(function (Connection $connection) use ($data, $fromId, $intoId, $dryRun, &$report): void {
            $exists = (bool) $connection->fetchOne('SELECT 1 FROM inventory WHERE id = ?', [$fromId]);
            if (!$exists) {
                $report['inventory_recreated'] = true;
                if (!$dryRun) {
                    $connection->executeStatement(
                        'INSERT INTO inventory (id, inventory, type, people_id) VALUES (?, ?, ?, ?)',
                        [$fromId, $data['from']['inventory'], $data['from']['type'], (int) $data['from']['people_id']]
                    );
                }
            }
            foreach ($data['rows'] as $row) {
                if ($row['action'] === 'move') {
                    $report['moved_back']++;
                    if (!$dryRun) {
                        $connection->executeStatement('UPDATE product_inventory SET inventory_id = ? WHERE id = ? AND inventory_id = ?', [$fromId, (int) $row['id'], $intoId]);
                    }
                    continue;
                }
                $report['merged_back']++;
                $current = $connection->fetchAssociative('SELECT * FROM product_inventory WHERE id = ?', [(int) $row['into_id']]);
                $delta = array_map(static fn($v): float => -1 * (float) $v, $row['delta']);
                $set = [];
                if (is_array($current)) {
                    foreach ($row['set'] as $field => $mergedValue) {
                        $decision = Plan::restoreValue($current[$field] ?? null, $mergedValue, $row['into_before'][$field] ?? null);
                        if ($decision['restore']) {
                            $set[$field] = $decision['value'];
                        } else {
                            $report['kept_fields'][] = ['product_inventory_id' => (int) $row['into_id'], 'field' => $field];
                        }
                    }
                }
                if (!$dryRun) {
                    if (is_array($current)) {
                        $this->applyChange($connection, (int) $row['into_id'], $delta, $set);
                    }
                    $source = array_intersect_key($row['from_row'], array_flip(self::ROW_FIELDS));
                    $source['inventory_id'] = $fromId;
                    $connection->executeStatement(
                        sprintf('INSERT IGNORE INTO product_inventory (%s) VALUES (%s)', implode(', ', array_keys($source)), implode(', ', array_fill(0, count($source), '?'))),
                        array_values($source)
                    );
                }
            }
            foreach ($data['references'] as $name => $ids) {
                if (!isset(self::REFERENCES[$name]) || $ids === []) {
                    continue;
                }
                [$table, $column] = self::REFERENCES[$name];
                $report['references'] += count($ids);
                if (!$dryRun) {
                    foreach (array_chunk($ids, 500) as $chunk) {
                        $connection->executeStatement(
                            sprintf('UPDATE %s SET %s = ? WHERE id IN (%s) AND %s = ?', $table, $column, implode(',', array_map('intval', $chunk)), $column),
                            [$fromId, $intoId]
                        );
                    }
                }
            }
            foreach ($data['showcase_links'] ?? [] as $link) {
                if (!$dryRun) {
                    $connection->executeStatement('INSERT IGNORE INTO product_showcase_inventory (product_showcase_id, inventory_id) VALUES (?, ?)', [(int) $link['product_showcase_id'], $fromId]);
                    if (!$link['target_existed']) {
                        $connection->executeStatement('DELETE FROM product_showcase_inventory WHERE product_showcase_id = ? AND inventory_id = ?', [(int) $link['product_showcase_id'], $intoId]);
                    }
                }
            }
            foreach ($data['configs'] ?? [] as $config) {
                $current = $connection->fetchOne('SELECT config_value FROM config WHERE id = ?', [(int) $config['id']]);
                if ($current === $config['after']) {
                    $report['configs']++;
                    if (!$dryRun) {
                        $connection->executeStatement('UPDATE config SET config_value = ? WHERE id = ?', [$config['before'], (int) $config['id']]);
                    }
                } else {
                    $report['configs_kept'][] = $config['config_key'];
                }
            }
        });

        return $report;
    }

    /** @return array<string, int> references to the warehouse that still block its deletion */
    public function remainingReferences(Connection $connection, int $inventoryId): array
    {
        $left = ['product_inventory' => (int) $connection->fetchOne('SELECT COUNT(*) FROM product_inventory WHERE inventory_id = ?', [$inventoryId])];
        foreach (self::REFERENCES as $name => [$table, $column]) {
            $left[$name] = (int) $connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s = ?', $table, $column), [$inventoryId]);
        }
        $left['showcase_links'] = (int) $connection->fetchOne('SELECT COUNT(*) FROM product_showcase_inventory WHERE inventory_id = ?', [$inventoryId]);

        return $left;
    }

    /** @param array<string, float> $delta @param array<string, mixed> $set */
    private function applyChange(Connection $connection, int $rowId, array $delta, array $set): void
    {
        $parts = [];
        $params = ['id' => $rowId];
        foreach ($delta as $field => $value) {
            if (in_array($field, Plan::COUNTERS, true)) {
                $parts[] = sprintf('%1$s = %1$s + :d_%1$s', $field);
                $params['d_' . $field] = (float) $value;
            }
        }
        foreach ($set as $field => $value) {
            if (in_array($field, self::ROW_FIELDS, true) && !in_array($field, ['id', 'inventory_id', 'product_id'], true)) {
                $parts[] = sprintf('%1$s = :s_%1$s', $field);
                $params['s_' . $field] = $value;
            }
        }
        if ($parts !== []) {
            $connection->executeStatement(sprintf('UPDATE product_inventory SET %s WHERE id = :id', implode(', ', $parts)), $params);
        }
    }

    private function inventory(Connection $connection, int $id, int $companyId): ?array
    {
        $row = $connection->fetchAssociative('SELECT id, inventory, type, people_id FROM inventory WHERE id = ? AND people_id = ?', [$id, $companyId]);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    private function rows(Connection $connection, int $inventoryId): array
    {
        return $connection->fetchAllAssociative(
            sprintf('SELECT %s FROM product_inventory WHERE inventory_id = ? ORDER BY id', implode(', ', self::ROW_FIELDS)),
            [$inventoryId]
        );
    }

    private function writeBackup(array $backup, string $backupDir): string
    {
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
            throw new \RuntimeException('Não consegui criar a pasta de backup ' . $backupDir);
        }
        $file = sprintf(
            '%s/products-inventory-merge-%s-c%d-%d-into-%d-%s.json',
            rtrim($backupDir, '/'),
            preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $backup['database']),
            (int) $backup['company'],
            (int) $backup['from']['id'],
            (int) $backup['into']['id'],
            date('Ymd-His')
        );
        $this->rewriteBackup($file, $backup);

        return $file;
    }

    private function rewriteBackup(string $file, array $backup): void
    {
        if (@file_put_contents($file, json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
            throw new \RuntimeException('Não consegui gravar o backup ' . $file);
        }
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
