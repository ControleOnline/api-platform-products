<?php

namespace ControleOnline\Service\Inventory;

use ControleOnline\Service\ProductAutoManageService;
use ControleOnline\Service\ProductEstimatedCostService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Order counters of each stock (product_inventory.sales / purchases / transit), kept by the application
 * (api-platform-products#84). The tenant databases have NO trigger for them (checked on jaguncos_erp: SHOW TRIGGERS
 * and information_schema.routines are empty), so they were always 0.
 *
 * - sales: units of open sale orders (real status open/pending) leaving this stock: sold, not delivered yet.
 *   Informative: the Mercado Livre integration already takes the units out of "available" when the sale arrives,
 *   so the purchase need does not subtract it again (ProductAutoManageService::analyze).
 * - purchases: units of open purchase orders (open/pending) coming into this stock. Estimated bookkeeping purchases
 *   (app EstimatedPurchase) and the drafts the auto management rebuilds every day are not orders placed: out.
 * - transit: units of open transfer orders coming into this stock.
 * - open transfers leaving a stock (e.g. a Full shipment in preparation) also count in its "sales": the units are
 *   reserved there from the preparation on and are no longer sellable in other channels (decision of the owner in
 *   api-platform-products#25: "a preparação para o Full já baixa do vendável").
 *
 * refresh() recomputes everything of a company (or only some products) and writes only what changed;
 * InventoryCountersListener calls it after each flush that touches orders or order items.
 */
class InventoryCountersService
{
    private const OPEN = ['open', 'pending'];

    /**
     * A paid Mercado Livre sale is "closed" since integration#349, but it is still waiting to ship while its label
     * says paid / ready to ship: it keeps counting in "sales" like before.
     */
    private const ML_WAITING_LABELS = ['paid', 'ready to ship'];

    public function __construct(private readonly EntityManagerInterface $manager)
    {
    }

    /**
     * @param list<int>|null $productIds null = every product of the company
     * @return array{company:int, rows:int, changed:int, inserted:int, dry_run:bool, changes:list<array<string,mixed>>}
     */
    public function refresh(int $companyId, bool $dryRun = false, ?array $productIds = null): array
    {
        $summary = ['company' => $companyId, 'rows' => 0, 'changed' => 0, 'inserted' => 0, 'dry_run' => $dryRun, 'changes' => []];
        if ($productIds !== null) {
            $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
            if ($productIds === []) {
                return $summary;
            }
        }

        $wanted = $this->computed($companyId, $productIds);
        $current = $this->current($companyId, $productIds);
        $summary['rows'] = count($current);

        $updates = [];
        $inserts = [];
        foreach ($current as $key => $row) {
            $target = $wanted[$key] ?? ['sales' => 0.0, 'purchases' => 0.0, 'transit' => 0.0];
            unset($wanted[$key]);
            if (self::same($row, $target)) {
                continue;
            }
            $updates[] = ['id' => (int) $row['id']] + $target;
            $summary['changes'][] = ['inventory_id' => (int) $row['inventory_id'], 'product_id' => (int) $row['product_id'], 'before' => self::counters($row), 'after' => $target];
        }
        foreach ($wanted as $key => $target) {
            if ($target['sales'] == 0 && $target['purchases'] == 0 && $target['transit'] == 0) {
                continue;
            }
            [$inventoryId, $productId] = array_map('intval', explode(':', $key));
            $inserts[] = ['inventory_id' => $inventoryId, 'product_id' => $productId] + $target;
            $summary['changes'][] = ['inventory_id' => $inventoryId, 'product_id' => $productId, 'before' => null, 'after' => $target];
        }
        $summary['changed'] = count($updates);
        $summary['inserted'] = count($inserts);

        if ($dryRun || ($updates === [] && $inserts === [])) {
            return $summary;
        }

        $connection = $this->connection();
        foreach ($updates as $update) {
            $connection->executeStatement(
                'UPDATE product_inventory SET sales = :sales, purchases = :purchases, transit = :transit WHERE id = :id',
                $update
            );
        }
        foreach ($inserts as $insert) {
            $connection->executeStatement(
                'INSERT INTO product_inventory (inventory_id, product_id, available, sales, purchases, transit, minimum, maximum)
                 VALUES (:inventory_id, :product_id, 0, :sales, :purchases, :transit, 0, 0)
                 ON DUPLICATE KEY UPDATE sales = VALUES(sales), purchases = VALUES(purchases), transit = VALUES(transit)',
                $insert
            );
        }

        return $summary;
    }

    /** Companies that own stocks (the ones refreshed by the routine and the command). @return list<int> */
    public function companies(): array
    {
        return array_map('intval', $this->connection()->fetchFirstColumn('SELECT DISTINCT people_id FROM inventory ORDER BY people_id'));
    }

    /** @return array<string, array{sales: float, purchases: float, transit: float}> keyed "inventory:product" */
    private function computed(int $companyId, ?array $productIds): array
    {
        $out = [];
        $add = function (array $rows, string $field) use (&$out): void {
            foreach ($rows as $row) {
                $key = (int) $row['inventory_id'] . ':' . (int) $row['product_id'];
                $out[$key] ??= ['sales' => 0.0, 'purchases' => 0.0, 'transit' => 0.0];
                $out[$key][$field] += round((float) $row['qty'], 3);
            }
        };

        [$productSql, $productParams, $productTypes] = $this->productFilter($productIds);
        $inventories = 'SELECT id FROM inventory WHERE people_id = :company';

        $add($this->connection()->fetchAllAssociative(
            "SELECT op.out_inventory_id AS inventory_id, op.product_id, SUM(op.quantity) AS qty
             FROM order_product op
             INNER JOIN orders o ON o.id = op.order_id
             INNER JOIN status s ON s.id = o.status_id
             WHERE o.order_type = 'sale' AND op.order_product_id IS NULL
               AND (s.real_status IN (:open) OR (o.app = 'MercadoLivre' AND s.real_status = 'closed' AND s.status IN (:mlWaiting)))
               AND op.out_inventory_id IN ($inventories) $productSql
             GROUP BY op.out_inventory_id, op.product_id",
            ['company' => $companyId, 'open' => self::OPEN, 'mlWaiting' => self::ML_WAITING_LABELS] + $productParams,
            ['open' => ArrayParameterType::STRING, 'mlWaiting' => ArrayParameterType::STRING] + $productTypes
        ), 'sales');

        $add($this->connection()->fetchAllAssociative(
            "SELECT op.out_inventory_id AS inventory_id, op.product_id, SUM(op.quantity) AS qty
             FROM order_product op
             INNER JOIN orders o ON o.id = op.order_id
             INNER JOIN status s ON s.id = o.status_id
             WHERE o.order_type = 'transfer' AND s.real_status IN (:open) AND op.order_product_id IS NULL
               AND op.out_inventory_id IN ($inventories) $productSql
             GROUP BY op.out_inventory_id, op.product_id",
            ['company' => $companyId, 'open' => self::OPEN] + $productParams,
            ['open' => ArrayParameterType::STRING] + $productTypes
        ), 'sales');

        // COALESCE: a manual draft with NULL other_informations must stay counted (NOT (... LIKE NULL) is NULL).
        $add($this->connection()->fetchAllAssociative(
            "SELECT op.in_inventory_id AS inventory_id, op.product_id, SUM(op.quantity) AS qty
             FROM order_product op
             INNER JOIN orders o ON o.id = op.order_id
             INNER JOIN status s ON s.id = o.status_id
             WHERE o.order_type = 'purchase' AND s.real_status IN (:open) AND op.order_product_id IS NULL
               AND (o.app IS NULL OR o.app <> :estimatedApp)
               AND NOT (s.status = :draft AND COALESCE(o.other_informations, '') LIKE :auto)
               AND op.in_inventory_id IN ($inventories) $productSql
             GROUP BY op.in_inventory_id, op.product_id",
            [
                'company' => $companyId,
                'open' => self::OPEN,
                'estimatedApp' => ProductEstimatedCostService::APP,
                'draft' => ProductAutoManageService::DRAFT_STATUS,
                'auto' => '%"' . ProductAutoManageService::AUTO_PURCHASE_KEY . '"%',
            ] + $productParams,
            ['open' => ArrayParameterType::STRING] + $productTypes
        ), 'purchases');

        $add($this->connection()->fetchAllAssociative(
            "SELECT op.in_inventory_id AS inventory_id, op.product_id, SUM(op.quantity) AS qty
             FROM order_product op
             INNER JOIN orders o ON o.id = op.order_id
             INNER JOIN status s ON s.id = o.status_id
             WHERE o.order_type = 'transfer' AND s.real_status IN (:open) AND op.order_product_id IS NULL
               AND op.in_inventory_id IN ($inventories) $productSql
             GROUP BY op.in_inventory_id, op.product_id",
            ['company' => $companyId, 'open' => self::OPEN] + $productParams,
            ['open' => ArrayParameterType::STRING] + $productTypes
        ), 'transit');

        return $out;
    }

    /** @return array<string, array<string, mixed>> keyed "inventory:product" */
    private function current(int $companyId, ?array $productIds): array
    {
        [$productSql, $productParams, $productTypes] = $this->productFilter($productIds, 'pi');
        $out = [];
        foreach ($this->connection()->fetchAllAssociative(
            "SELECT pi.id, pi.inventory_id, pi.product_id, pi.sales, pi.purchases, pi.transit
             FROM product_inventory pi INNER JOIN inventory i ON i.id = pi.inventory_id
             WHERE i.people_id = :company $productSql",
            ['company' => $companyId] + $productParams,
            $productTypes
        ) as $row) {
            $out[(int) $row['inventory_id'] . ':' . (int) $row['product_id']] = $row;
        }

        return $out;
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>} */
    private function productFilter(?array $productIds, string $alias = 'op'): array
    {
        if ($productIds === null) {
            return ['', [], []];
        }

        return [sprintf(' AND %s.product_id IN (:products)', $alias), ['products' => $productIds], ['products' => ArrayParameterType::INTEGER]];
    }

    /** @param array<string, mixed> $row @return array{sales: float, purchases: float, transit: float} */
    private static function counters(array $row): array
    {
        return ['sales' => (float) $row['sales'], 'purchases' => (float) $row['purchases'], 'transit' => (float) $row['transit']];
    }

    /** @param array<string, mixed> $row */
    private static function same(array $row, array $target): bool
    {
        foreach (['sales', 'purchases', 'transit'] as $field) {
            if (abs((float) $row[$field] - (float) $target[$field]) > 0.0005) {
                return false;
            }
        }

        return true;
    }

    private function connection(): Connection
    {
        return $this->manager->getConnection();
    }
}
