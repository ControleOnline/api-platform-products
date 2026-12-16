<?php

namespace ControleOnline\Service;

use ControleOnline\Service\AutoManage\CostEstimatePlanner as Planner;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Estimated product cost while the real purchase prices are unknown (api-platform-products#48).
 *
 * cost = ratio (default 50%) × current sale price, stored on product.cost_price with cost_estimated = 1. Real costs
 * (supplier, CSV of real costs, a cost already stored as real) are never overwritten, so the real cost replaces the
 * estimate as soon as it arrives. Rules in CostEstimatePlanner.
 *
 * Opt-in per company, in the config "estimated-purchase" (shared with ProductEstimatedCostService):
 *   product_cost_auto  = true → the products_auto_manage routine refreshes the estimate every day
 *   product_cost_ratio = 0.5
 * Writes go through DBAL (no logged user in the routine; the catalog write listener only accepts users).
 */
class ProductCostEstimateService
{
    public const CONFIG_KEY = ProductEstimatedCostService::CONFIG_KEY;
    public const DEFAULT_RATIO = 0.5;
    private const EXCLUDED_TYPES = ['custom', 'component', 'manufactured', 'recipe', 'service'];

    public function __construct(private readonly EntityManagerInterface $manager)
    {
    }

    public function isAutoEnabled(int $companyId): bool
    {
        return filter_var($this->settings($companyId)['product_cost_auto'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    public function ratio(int $companyId): float
    {
        $settings = $this->settings($companyId);

        return Planner::normalizeRatio($settings['product_cost_ratio'] ?? null)
            ?? Planner::normalizeRatio($settings['pct'] ?? null)
            ?? self::DEFAULT_RATIO;
    }

    /**
     * Plans (and, unless $dryRun, applies in one transaction) the estimated cost of every product of the company.
     * $backupDir: where the JSON backup of the rows about to change is written before the change.
     * $enableAuto: also stores the ratio and turns the daily refresh on for the company.
     */
    public function estimate(int $companyId, ?float $ratio = null, bool $onlyMissing = false, bool $dryRun = false, ?string $backupDir = null, bool $enableAuto = false): array
    {
        $ratio ??= $this->ratio($companyId);
        $plan = $this->plan($companyId, $ratio, $onlyMissing);
        $changes = array_values(array_filter($plan, static fn (array $row): bool => $row['action'] !== Planner::ACTION_KEEP));
        $summary = [
            'company' => $companyId,
            'ratio' => $ratio,
            'only_missing' => $onlyMissing,
            'dry_run' => $dryRun,
            'products' => count($plan),
            'changes' => count($changes),
            'by_reason' => array_count_values(array_column($plan, 'reason')),
            'estimated_after' => count(array_filter($plan, static fn (array $r): bool => $r['estimated'] && $r['cost'] !== null && $r['action'] !== Planner::ACTION_CLEAR)),
            'without_cost_after' => count(array_filter($plan, static fn (array $r): bool => $r['cost'] === null && $r['reason'] !== 'supplier_cost')),
            'backup' => null,
            'items' => $plan,
        ];

        if ($dryRun) {
            return $summary;
        }

        $connection = $this->connection();
        if ($changes !== [] && $backupDir !== null) {
            $summary['backup'] = $this->backup($companyId, $changes, $backupDir);
        }

        $connection->beginTransaction();
        try {
            $now = date('Y-m-d H:i:s');
            foreach ($changes as $row) {
                if ($row['action'] === Planner::ACTION_CLEAR) {
                    $connection->executeStatement(
                        'UPDATE product SET cost_price = NULL, cost_estimated = 0, cost_source = NULL, cost_updated_at = ? WHERE id = ?',
                        [$now, $row['product_id']]
                    );
                    continue;
                }
                $connection->executeStatement(
                    'UPDATE product SET cost_price = ?, cost_estimated = ?, cost_source = ?, cost_updated_at = ? WHERE id = ?',
                    [number_format((float) $row['cost'], 4, '.', ''), $row['estimated'] ? 1 : 0, $row['source'], $now, $row['product_id']]
                );
            }
            if ($enableAuto) {
                $settings = $this->settings($companyId);
                $this->storeSettings($companyId, array_merge($settings, [
                    'product_cost_auto' => true,
                    'product_cost_ratio' => $ratio,
                    'product_cost_enabled_at' => $settings['product_cost_enabled_at'] ?? date('c'),
                ]));
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        return $summary;
    }

    /** Daily refresh by the routine: only for companies that turned it on. */
    public function refresh(int $companyId): ?array
    {
        if (!$this->isAutoEnabled($companyId)) {
            return null;
        }
        $result = $this->estimate($companyId);
        unset($result['items']);

        return $result;
    }

    /** Puts back the cost columns saved in a backup file written by estimate(). */
    public function restore(string $file, bool $dryRun = false): array
    {
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || !is_array($data['rows'] ?? null)) {
            throw new \RuntimeException('Backup inválido: ' . $file);
        }
        if ($dryRun) {
            return ['restored' => count($data['rows']), 'dry_run' => true];
        }
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            foreach ($data['rows'] as $row) {
                $connection->executeStatement(
                    'UPDATE product SET cost_price = ?, cost_estimated = ?, cost_source = ?, cost_updated_at = ? WHERE id = ?',
                    [$row['cost_price'], (int) $row['cost_estimated'], $row['cost_source'], $row['cost_updated_at'], (int) $row['id']]
                );
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        return ['restored' => count($data['rows']), 'dry_run' => false];
    }

    /** @return list<array<string, mixed>> */
    private function plan(int $companyId, float $ratio, bool $onlyMissing): array
    {
        $connection = $this->connection();
        $products = $connection->fetchAllAssociative(
            'SELECT p.id, p.sku, p.product, p.price, p.cost_price, p.cost_estimated, p.cost_source, p.price_floor
               FROM product p
              WHERE p.company_id = :company AND p.active = 1 AND p.type NOT IN (:types)
              ORDER BY p.id',
            ['company' => $companyId, 'types' => self::EXCLUDED_TYPES],
            ['types' => ArrayParameterType::STRING]
        );

        $supplier = array_flip(array_map('intval', $connection->fetchFirstColumn(
            'SELECT DISTINCT pp.product_id FROM product_people pp INNER JOIN product p ON p.id = pp.product_id
              WHERE p.company_id = ? AND pp.cost_price > 0',
            [$companyId]
        )));
        $listing = [];
        try {
            foreach ($connection->fetchAllAssociative(
                "SELECT psi.product_id, MIN(psi.price) AS price
                   FROM product_showcase_item psi
                   INNER JOIN product_showcase ps ON ps.id = psi.showcase_id
                   INNER JOIN product p ON p.id = psi.product_id
                  WHERE p.company_id = ? AND ps.integration_key = 'mercadolivre' AND psi.active = 1 AND psi.price > 0
                  GROUP BY psi.product_id",
                [$companyId]
            ) as $row) {
                $listing[(int) $row['product_id']] = (float) $row['price'];
            }
        } catch (\Throwable) {
            $listing = []; // schemas without showcases: the product price is used
        }
        $realCsv = [];
        foreach ((array) ($this->settings($companyId)['real_costs'] ?? []) as $productId => $row) {
            $cost = is_array($row) ? ($row['cost'] ?? null) : $row;
            if (is_numeric($cost)) {
                $realCsv[(int) $productId] = (float) $cost;
            }
        }

        $plan = [];
        foreach ($products as $product) {
            $productId = (int) $product['id'];
            $decision = Planner::plan(
                [
                    'cost_price' => $product['cost_price'] !== null ? (float) $product['cost_price'] : null,
                    'cost_estimated' => (bool) $product['cost_estimated'],
                    'cost_source' => $product['cost_source'],
                ],
                isset($supplier[$productId]),
                $realCsv[$productId] ?? null,
                $listing[$productId] ?? null,
                (float) $product['price'],
                $ratio,
                $onlyMissing,
                $product['price_floor'] !== null ? (float) $product['price_floor'] : null,
            );
            $plan[] = [
                'product_id' => $productId,
                'sku' => (string) ($product['sku'] ?? ''),
                'product' => (string) ($product['product'] ?? ''),
                'price' => (float) $product['price'],
                'ml_price' => $listing[$productId] ?? null,
                'price_floor' => $product['price_floor'] !== null ? (float) $product['price_floor'] : null,
                'previous_cost' => $product['cost_price'] !== null ? (float) $product['cost_price'] : null,
                'previous_estimated' => (bool) $product['cost_estimated'],
            ] + $decision;
        }

        return $plan;
    }

    private function backup(int $companyId, array $changes, string $backupDir): string
    {
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
            throw new \RuntimeException('Não consegui criar a pasta de backup ' . $backupDir);
        }
        $ids = array_map(static fn (array $row): int => (int) $row['product_id'], $changes);
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT id, cost_price, cost_estimated, cost_source, cost_updated_at FROM product WHERE id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $database = (string) $this->connection()->getDatabase();
        $file = sprintf('%s/products-cost-estimate-%s-c%d-%s.json', rtrim($backupDir, '/'), preg_replace('/[^A-Za-z0-9_.-]/', '_', $database), $companyId, date('Ymd-His'));
        $payload = json_encode(['company' => $companyId, 'database' => $database, 'created_at' => date('c'), 'rows' => $rows], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (@file_put_contents($file, $payload) === false) {
            throw new \RuntimeException('Não consegui gravar o backup ' . $file);
        }

        return $file;
    }

    private function settings(int $companyId): array
    {
        $raw = $this->connection()->fetchOne('SELECT config_value FROM config WHERE people_id = ? AND config_key = ?', [$companyId, self::CONFIG_KEY]);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function storeSettings(int $companyId, array $settings): void
    {
        $connection = $this->connection();
        $value = json_encode($settings, JSON_UNESCAPED_UNICODE);
        $id = $connection->fetchOne('SELECT id FROM config WHERE people_id = ? AND config_key = ?', [$companyId, self::CONFIG_KEY]);
        if ($id !== false) {
            $connection->update('config', ['config_value' => $value], ['id' => (int) $id]);

            return;
        }
        $module = $connection->fetchOne("SELECT id FROM module WHERE name IN ('products', 'config', 'common') ORDER BY FIELD(name, 'products', 'config', 'common') LIMIT 1");
        $connection->insert('config', [
            'people_id' => $companyId,
            'config_key' => self::CONFIG_KEY,
            'config_value' => $value,
            'visibility' => 'private',
            'module_id' => (int) $module,
            'context' => 'products',
        ]);
    }

    private function connection(): Connection
    {
        return $this->manager->getConnection();
    }
}
