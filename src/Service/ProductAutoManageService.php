<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Inventory;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderProduct;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\Status;
use ControleOnline\Event\ProductInventoryPriceRangeChangedEvent;
use ControleOnline\Service\AutoManage\AutoManageCalculator as Calc;
use ControleOnline\Service\AutoManage\AutoManageSettings;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Stock/price auto management per stock (ProductInventory) and the purchase suggestion
 * (api-platform-products#27). Formulas live in AutoManageCalculator; this service only gathers the data,
 * stores the results and creates the purchase orders.
 *
 * Writes of the algorithm-owned columns go through DBAL on purpose: the routine runs without a logged user,
 * and the catalog write listener only accepts ORM writes from a user with catalog rights.
 */
class ProductAutoManageService
{
    /** Product types without own stock to buy. */
    private const EXCLUDED_TYPES = ['custom', 'component', 'manufactured', 'recipe', 'service'];
    private const SALE_REAL_STATUSES = ['open', 'closed'];
    private const OPEN_PURCHASE_REAL_STATUSES = ['open', 'pending'];
    public const AUTO_PURCHASE_KEY = 'auto_purchase';
    public const DRAFT_STATUS = 'draft';

    public function __construct(
        private EntityManagerInterface $manager,
        private ConfigService $configService,
        private StatusService $statusService,
        private ?EventDispatcherInterface $dispatcher = null,
    ) {}

    public function getSettings(People $company): AutoManageSettings
    {
        $values = [];
        foreach (AutoManageSettings::KEYS as $name => $key) {
            $value = $this->configService->getConfig($company, $key);
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                $value = is_scalar($decoded) ? $decoded : trim($value, "\" \t\n");
            }
            $values[$name] = $value;
        }

        return new AutoManageSettings($values);
    }

    /** Companies of the tenant with stock rows (the routine runs for each). @return list<People> */
    public function getManagedCompanies(): array
    {
        $ids = $this->connection()->fetchFirstColumn(
            'SELECT DISTINCT p.company_id FROM product p INNER JOIN product_inventory pi ON pi.product_id = p.id WHERE p.company_id IS NOT NULL'
        );
        $companies = [];
        foreach ($ids as $id) {
            $company = $this->manager->getRepository(People::class)->find((int) $id);
            if ($company instanceof People) {
                $companies[] = $company;
            }
        }

        return $companies;
    }

    /**
     * Recalculates every stock of the company. Stocks with the flag on get the new values stored; stocks with
     * the flag off only get the suggestion in auto_manage_log.
     */
    public function recalculate(People $company): array
    {
        $settings = $this->getSettings($company);
        $analysis = $this->analyze($company, $settings, null, null);
        $connection = $this->connection();
        $now = (new \DateTime())->format('Y-m-d H:i:s');
        $summary = ['company' => (int) $company->getId(), 'products' => 0, 'stock_updated' => 0, 'price_updated' => 0, 'rows_created' => 0, 'without_cost' => 0, 'without_supplier' => 0];
        $priceChanged = [];

        foreach ($analysis as $product) {
            $summary['products']++;
            if ($product['unit_cost'] === null) {
                $summary['without_cost']++;
            }
            if ($product['supplier_id'] === null) {
                $summary['without_supplier']++;
            }

            if ($product['own_row'] === null && $product['target_inventory_id'] !== null && $product['daily_demand'] > 0) {
                $connection->executeStatement(
                    'INSERT INTO product_inventory (inventory_id, product_id, available, sales, purchases, transit, minimum, maximum) VALUES (?, ?, 0, 0, 0, 0, 0, 0)',
                    [$product['target_inventory_id'], $product['product_id']]
                );
                $product['own_row'] = [
                    'pi_id' => (int) $connection->lastInsertId(),
                    'auto_manage_stock' => 1,
                    'auto_manage_price' => 1,
                    'minimum' => 0,
                    'maximum' => 0,
                    'minimum_price' => null,
                    'maximum_price' => null,
                ];
                $product['rows'][] = $product['own_row'] + ['is_fulfillment' => false, 'price_range' => $product['own_price_range']];
                $summary['rows_created']++;
            }

            foreach ($product['rows'] as $row) {
                $isOwnPrimary = $product['own_row'] !== null && (int) $row['pi_id'] === (int) $product['own_row']['pi_id'];
                $set = ['auto_managed_at = :at', 'auto_manage_log = :log'];
                $params = ['at' => $now, 'id' => (int) $row['pi_id']];
                $log = [
                    'calculated_at' => $now,
                    'reference_days' => $settings->referenceDays(),
                    'units_sold' => $product['units_sold'],
                    'daily_demand' => round($product['daily_demand'], 4),
                    'lead_time_days' => $product['lead_time_days'],
                    'safety_days' => $settings->get('safetyDays'),
                    'cycle_days' => $settings->get('cycleDays'),
                    'unit_cost' => $product['unit_cost'],
                    'cost_source' => $product['cost_source'],
                    'stock_suggestion' => $isOwnPrimary ? $product['stock_range'] : null,
                    'full_commitment' => $product['full_commitment'],
                    'price_suggestion' => $row['price_range'],
                    'fee_pct' => $row['fee_pct'] ?? null,
                    'stock_applied' => false,
                    'price_applied' => false,
                ];

                if ($isOwnPrimary && (int) $row['auto_manage_stock'] === 1) {
                    if ((int) $row['minimum'] !== $product['stock_range']['minimum'] || (int) $row['maximum'] !== $product['stock_range']['maximum']) {
                        $summary['stock_updated']++;
                    }
                    $set[] = 'minimum = :minimum';
                    $set[] = 'maximum = :maximum';
                    $params['minimum'] = $product['stock_range']['minimum'];
                    $params['maximum'] = $product['stock_range']['maximum'];
                    $log['stock_applied'] = true;
                }

                $range = $row['price_range'];
                if ($settings->priceEnabled() && (int) $row['auto_manage_price'] === 1 && $range['minimum'] !== null) {
                    if ((float) $row['minimum_price'] !== (float) $range['minimum'] || (float) $row['maximum_price'] !== (float) $range['maximum']) {
                        $summary['price_updated']++;
                        $priceChanged[] = (int) $row['pi_id'];
                    }
                    $set[] = 'minimum_price = :minimum_price';
                    $set[] = 'maximum_price = :maximum_price';
                    $params['minimum_price'] = number_format((float) $range['minimum'], 2, '.', '');
                    $params['maximum_price'] = number_format((float) $range['maximum'], 2, '.', '');
                    $log['price_applied'] = true;
                }

                $params['log'] = json_encode($log, JSON_UNESCAPED_UNICODE);
                $connection->executeStatement(
                    sprintf('UPDATE product_inventory SET %s WHERE id = :id', implode(', ', $set)),
                    $params
                );
            }
        }

        if ($priceChanged !== [] && $this->dispatcher) {
            $this->dispatcher->dispatch(new ProductInventoryPriceRangeChangedEvent((int) $company->getId(), $priceChanged));
        }
        $summary['price_changed_ids'] = $priceChanged;
        $summary['price_enabled'] = $settings->priceEnabled();

        return $summary;
    }

    /**
     * Purchase suggestion of a period (week, month or custom from/to), ranked by total profit in the period
     * and grouped by supplier. $onlyNeeded = only products with something to buy.
     */
    public function getPurchasingSuggestion(People $company, ?string $period, ?string $from, ?string $to, bool $onlyNeeded = true): array
    {
        $settings = $this->getSettings($company);
        [$start, $end, $resolved] = Calc::resolvePeriod($period, $from, $to);
        $analysis = $this->analyze($company, $settings, $start, $end);
        $rows = [];

        foreach ($analysis as $product) {
            if ($onlyNeeded ? $product['needed'] <= 0 : ($product['needed'] <= 0 && $product['period_units'] <= 0)) {
                continue;
            }
            $rows[] = $this->suggestionRow($company, $product);
        }

        $groups = Calc::groupBySupplier($rows);
        $items = [];
        foreach ($groups as $group) {
            foreach ($group['rows'] as $row) {
                $items[] = $row;
            }
        }

        return [
            'period' => $resolved,
            'from' => $start->format('Y-m-d'),
            'to' => $end->format('Y-m-d'),
            'items' => $items,
            'groups' => $groups,
            'settings' => $settings->toArray(),
        ];
    }

    /** Due when no automatic purchase order was created in the configured interval. */
    public function isPurchaseGenerationDue(People $company, ?AutoManageSettings $settings = null): bool
    {
        $settings ??= $this->getSettings($company);
        $last = $this->connection()->fetchOne(
            "SELECT MAX(o.order_date) FROM orders o WHERE o.client_id = ? AND o.order_type = 'purchase' AND o.other_informations LIKE ?",
            [(int) $company->getId(), '%"' . self::AUTO_PURCHASE_KEY . '"%']
        );
        if (!$last) {
            return true;
        }

        $next = (new \DateTimeImmutable((string) $last))->modify(sprintf('+%d days', $settings->purchaseIntervalDays()));

        return $next->setTime(0, 0) <= new \DateTimeImmutable();
    }

    /**
     * Creates one purchase order per supplier for the stocks with auto_manage_stock on that fell below the
     * minimum. Orders start as real status "pending", label "draft", for the buyer to review and send.
     */
    public function generatePurchaseOrders(People $company, bool $force = false): array
    {
        $settings = $this->getSettings($company);
        if (!$force && !$this->isPurchaseGenerationDue($company, $settings)) {
            return ['company' => (int) $company->getId(), 'skipped' => 'not_due', 'orders' => []];
        }

        $analysis = $this->analyze($company, $settings, null, null);
        $bySupplier = [];
        $withoutSupplier = [];
        foreach ($analysis as $product) {
            if ($product['needed'] <= 0 || $product['own_row'] === null || (int) $product['own_row']['auto_manage_stock'] !== 1) {
                continue;
            }
            if ($product['supplier_id'] === null) {
                $withoutSupplier[] = ['product_id' => $product['product_id'], 'product_name' => $product['product_name'], 'needed' => $product['needed']];
                continue;
            }
            $bySupplier[$product['supplier_id']][] = $product;
        }

        $created = [];
        if ($bySupplier !== []) {
            $status = $this->draftStatus();
            $productStatus = $this->statusService->discoveryStatus('open', 'open', 'order_product');
            foreach ($bySupplier as $supplierId => $products) {
                $supplier = $this->manager->getRepository(People::class)->find((int) $supplierId);
                if (!$supplier instanceof People) {
                    continue;
                }
                $order = new Order();
                $order->setStatus($status);
                $order->setProvider($supplier);
                $order->setClient($company);
                $order->setPayer($company);
                $order->setOrderType('purchase');
                $order->setApp('StockAdjustment');
                $order->setOrderDate(new \DateTime());
                $order->setAlterDate(new \DateTime());
                $order->setComments('Pedido de compra automático (estoque abaixo do mínimo)');
                $order->addOtherInformations(self::AUTO_PURCHASE_KEY, [
                    'generated_at' => date('c'),
                    'frequency' => $settings->get('purchaseFrequency'),
                    'products' => array_map(static fn(array $p): int => (int) $p['product_id'], $products),
                ]);
                $total = 0.0;
                $this->manager->persist($order);

                foreach ($products as $product) {
                    $productEntity = $this->manager->getRepository(Product::class)->find((int) $product['product_id']);
                    $inventory = $product['own_inventory_id'] ? $this->manager->getRepository(Inventory::class)->find((int) $product['own_inventory_id']) : null;
                    if (!$productEntity instanceof Product) {
                        continue;
                    }
                    $unitCost = (float) ($product['unit_cost'] ?? 0);
                    $orderProduct = new OrderProduct();
                    $orderProduct->setOrder($order);
                    $orderProduct->setProduct($productEntity);
                    $orderProduct->setStatus($productStatus);
                    $orderProduct->setQuantity((float) $product['needed']);
                    $orderProduct->setPrice($unitCost);
                    $orderProduct->setTotal($unitCost * $product['needed']);
                    if ($inventory instanceof Inventory) {
                        $orderProduct->setInInventory($inventory);
                    }
                    $order->addOrderProduct($orderProduct);
                    $this->manager->persist($orderProduct);
                    $total += $unitCost * $product['needed'];
                }

                $order->setPrice(round($total, 2));
                $this->manager->flush();
                $created[] = [
                    'order_id' => (int) $order->getId(),
                    'supplier_id' => (int) $supplierId,
                    'items' => count($products),
                    'total' => round($total, 2),
                ];
            }
        }

        return [
            'company' => (int) $company->getId(),
            'status' => 'pending/' . self::DRAFT_STATUS,
            'orders' => $created,
            'without_supplier' => $withoutSupplier,
        ];
    }

    private function draftStatus(): Status
    {
        $repository = $this->manager->getRepository(Status::class);
        $status = $repository->findOneBy(['realStatus' => 'pending', 'status' => self::DRAFT_STATUS, 'context' => 'order']);
        if ($status instanceof Status) {
            return $status;
        }

        $status = new Status();
        $status->setRealStatus('pending');
        $status->setStatus(self::DRAFT_STATUS);
        $status->setContext('order');
        $status->setVisibility('1');
        $status->setNotify(0);
        $status->setSystem(0);
        $status->setColor('#64748B');
        $this->manager->persist($status);
        $this->manager->flush();

        return $status;
    }

    private function suggestionRow(People $company, array $product): array
    {
        return [
            'company_id' => (int) $company->getId(),
            'company_name' => $company->getName(),
            'company_alias' => $company->getAlias(),
            'product_id' => $product['product_id'],
            'sku' => $product['sku'],
            'product_name' => $product['product_name'],
            'description' => $product['description'],
            'type' => $product['type'],
            'unity' => $product['unity'],
            'stock' => $product['own_stock'],
            'position' => $product['position'],
            'minimum' => $product['own_minimum'],
            'maximum' => $product['own_maximum'],
            'needed' => $product['needed'],
            'auto_manage_stock' => $product['own_row'] !== null ? (int) $product['own_row']['auto_manage_stock'] === 1 : true,
            'own_inventory_id' => $product['own_inventory_id'],
            'own_product_inventory_id' => $product['own_row']['pi_id'] ?? null,
            'full_stock' => $product['full_stock'],
            'full_suggestion' => $product['full_suggestion'],
            'full_commitment' => $product['full_commitment'],
            'supplier_id' => $product['supplier_id'],
            'supplier_name' => $product['supplier_name'],
            'lead_time_days' => $product['lead_time_days'],
            'sold_quantity' => $product['period_units'],
            'revenue' => $product['period_revenue'],
            'price' => $product['price'],
            'unit_cost' => $product['unit_cost'],
            'unit_profit' => $product['unit_cost'] !== null ? round($product['price'] - $product['unit_cost'], 2) : null,
            'total_profit' => Calc::periodProfit($product['period_revenue'], $product['period_units'], $product['unit_cost']),
            'margin_pct' => Calc::marginPct($product['price'], $product['unit_cost']),
            'daily_demand' => round($product['daily_demand'], 4),
        ];
    }

    /**
     * One entry per stockable product of the company with everything the formulas need.
     * $periodStart/$periodEnd: optional extra sales window used for the profit ranking.
     */
    private function analyze(People $company, AutoManageSettings $settings, ?\DateTimeImmutable $periodStart, ?\DateTimeImmutable $periodEnd): array
    {
        $companyId = (int) $company->getId();
        $connection = $this->connection();
        $now = new \DateTimeImmutable();
        $referenceStart = $now->modify(sprintf('-%d days', $settings->referenceDays()))->setTime(0, 0);

        $products = $connection->fetchAllAssociative(
            'SELECT p.id, p.product, p.description, p.sku, p.price, p.type, p.default_in_inventory_id, pu.product_unit AS unity
             FROM product p LEFT JOIN product_unity pu ON pu.id = p.product_unity_id
             WHERE p.company_id = :company AND p.active = 1 AND p.type NOT IN (:types)',
            ['company' => $companyId, 'types' => self::EXCLUDED_TYPES],
            ['types' => ArrayParameterType::STRING]
        );
        if ($products === []) {
            return [];
        }

        $stockRows = [];
        foreach ($connection->fetchAllAssociative(
            "SELECT pi.id AS pi_id, pi.product_id, pi.inventory_id, pi.available, pi.sales AS reserved, pi.purchases, pi.transit,
                    pi.minimum, pi.maximum, pi.auto_manage_stock, pi.auto_manage_price, pi.minimum_price, pi.maximum_price,
                    pi.restock_limit_pct, pi.restock_max_quantity, pi.restock_suggestion, pi.external_stock,
                    i.inventory AS inventory_name, i.type AS inventory_type,
                    (SELECT COUNT(*) FROM product_showcase_inventory psi INNER JOIN product_showcase ps ON ps.id = psi.product_showcase_id
                      WHERE psi.inventory_id = i.id AND ps.integration_key = 'mercadolivre') AS ml_channel
             FROM product_inventory pi
             INNER JOIN inventory i ON i.id = pi.inventory_id
             INNER JOIN product p ON p.id = pi.product_id
             WHERE p.company_id = :company",
            ['company' => $companyId]
        ) as $row) {
            $row['is_fulfillment'] = Calc::isFulfillmentInventory($row['inventory_type'], $row['inventory_name']);
            $stockRows[(int) $row['product_id']][] = $row;
        }

        $inventories = $connection->fetchAllAssociative('SELECT id, inventory, type FROM inventory WHERE people_id = ? ORDER BY id', [$companyId]);
        $ownInventories = array_values(array_filter($inventories, static fn(array $i): bool => !Calc::isFulfillmentInventory($i['type'], $i['inventory']) && $i['type'] !== 'damaged'));
        $ownInventoryIds = array_map(static fn(array $i): int => (int) $i['id'], $ownInventories);

        $suppliers = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT pp.product_id, pp.people_id, pp.cost_price, pp.lead_time_days, pp.priority, pe.name, pe.alias
             FROM product_people pp INNER JOIN people pe ON pe.id = pp.people_id INNER JOIN product p ON p.id = pp.product_id
             WHERE p.company_id = ?',
            [$companyId]
        ) as $row) {
            $suppliers[(int) $row['product_id']][] = $row;
        }

        $referenceSales = $this->salesByProduct($companyId, $referenceStart, $now);
        $periodSales = $periodStart && $periodEnd ? $this->salesByProduct($companyId, $periodStart, $periodEnd) : [];
        $openPurchases = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT op.product_id, SUM(op.quantity) AS qty FROM order_product op
             INNER JOIN orders o ON o.id = op.order_id INNER JOIN status s ON s.id = o.status_id
             WHERE o.client_id = :company AND o.order_type = :type AND s.real_status IN (:statuses) AND op.order_product_id IS NULL
             GROUP BY op.product_id',
            ['company' => $companyId, 'type' => 'purchase', 'statuses' => self::OPEN_PURCHASE_REAL_STATUSES],
            ['statuses' => ArrayParameterType::STRING]
        ) as $row) {
            $openPurchases[(int) $row['product_id']] = (float) $row['qty'];
        }
        $lastPurchaseCost = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT op.product_id, op.price FROM order_product op INNER JOIN orders o ON o.id = op.order_id
             WHERE o.client_id = :company AND o.order_type = :type AND op.price > 0 AND o.order_date >= :since
             ORDER BY o.order_date DESC, op.id DESC',
            ['company' => $companyId, 'type' => 'purchase', 'since' => $now->modify('-365 days')->format('Y-m-d')]
        ) as $row) {
            $lastPurchaseCost[(int) $row['product_id']] ??= (float) $row['price'];
        }

        $result = [];
        foreach ($products as $product) {
            $productId = (int) $product['id'];
            $price = (float) $product['price'];
            $rows = $stockRows[$productId] ?? [];

            // Preferred supplier: lowest priority; cost: the preferred one that has a cost.
            $productSuppliers = $suppliers[$productId] ?? [];
            usort($productSuppliers, static fn(array $a, array $b): int => [(int) $a['priority'], (float) ($a['cost_price'] ?: PHP_INT_MAX)] <=> [(int) $b['priority'], (float) ($b['cost_price'] ?: PHP_INT_MAX)]);
            $supplier = $productSuppliers[0] ?? null;
            $unitCost = null;
            $costSource = null;
            foreach ($productSuppliers as $candidate) {
                if ((float) $candidate['cost_price'] > 0) {
                    $unitCost = (float) $candidate['cost_price'];
                    $costSource = 'supplier';
                    break;
                }
            }
            if ($unitCost === null && isset($lastPurchaseCost[$productId])) {
                $unitCost = $lastPurchaseCost[$productId];
                $costSource = 'last_purchase';
            }
            $leadTime = $supplier && (int) $supplier['lead_time_days'] > 0 ? (int) $supplier['lead_time_days'] : (int) $settings->get('defaultLeadTimeDays');

            $sold = $referenceSales[$productId] ?? ['qty' => 0.0, 'revenue' => 0.0, 'max_price' => 0.0];
            $daily = Calc::dailyDemand($sold['qty'], $settings->referenceDays());
            $stockRange = Calc::stockRange($daily, $leadTime, (float) $settings->get('safetyDays'), (float) $settings->get('cycleDays'));

            $ownRows = array_values(array_filter($rows, static fn(array $r): bool => !$r['is_fulfillment'] && $r['inventory_type'] !== 'damaged'));
            $fullRows = array_values(array_filter($rows, static fn(array $r): bool => $r['is_fulfillment']));

            // Primary own stock = where purchases come in (default inbound warehouse), else the own row with more stock.
            $ownRow = null;
            foreach ($ownRows as $row) {
                if ((int) $row['inventory_id'] === (int) $product['default_in_inventory_id']) {
                    $ownRow = $row;
                }
            }
            if ($ownRow === null && $ownRows !== []) {
                usort($ownRows, static fn(array $a, array $b): int => [(float) $b['available'], (int) $a['pi_id']] <=> [(float) $a['available'], (int) $b['pi_id']]);
                $ownRow = $ownRows[0];
            }
            $targetInventoryId = in_array((int) $product['default_in_inventory_id'], $ownInventoryIds, true)
                ? (int) $product['default_in_inventory_id']
                : ($ownInventoryIds[0] ?? null);

            $fullCommitment = 0;
            $fullStock = null;
            $fullSuggestion = null;
            foreach ($fullRows as $row) {
                $limit = $row['restock_limit_pct'] !== null ? (float) $row['restock_limit_pct'] : (float) $settings->get('fullRestockPct');
                $cap = $row['restock_max_quantity'] !== null ? (float) $row['restock_max_quantity'] : null;
                $suggestion = $row['restock_suggestion'] !== null ? (float) $row['restock_suggestion'] : null;
                $fullCommitment += Calc::fullCommitment($suggestion, $limit, $cap);
                $fullStock = ($fullStock ?? 0) + (float) ($row['external_stock'] ?? $row['available']);
                if ($suggestion !== null) {
                    $fullSuggestion = ($fullSuggestion ?? 0) + $suggestion;
                }
            }

            $ownStock = 0.0;
            $ownPurchases = 0.0;
            foreach ($ownRows as $row) {
                $ownStock += (float) $row['available'] + (float) $row['transit'] - (float) $row['reserved'];
                $ownPurchases += (float) $row['purchases'];
            }
            $position = $ownStock + max($ownPurchases, $openPurchases[$productId] ?? 0.0);

            $autoStock = $ownRow === null || (int) $ownRow['auto_manage_stock'] === 1;
            $ownMinimum = $autoStock ? $stockRange['minimum'] : (int) $ownRow['minimum'];
            $ownMaximum = $autoStock ? $stockRange['maximum'] : (int) $ownRow['maximum'];
            $needed = Calc::purchaseNeed($position, $ownMinimum, $ownMaximum, $fullCommitment);

            $priceRows = [];
            foreach ($rows as $row) {
                // Mercado Livre fee for stocks that sell there: linked to an ML showcase, or a marketplace (Full) warehouse.
                $feePct = (int) $row['ml_channel'] > 0 || $row['is_fulfillment']
                    ? (float) $settings->get('mercadoLivreFeePct')
                    : (float) $settings->get('feePct');
                $row['fee_pct'] = $feePct;
                $row['price_range'] = Calc::priceRange($unitCost, (float) $settings->get('minMarkupPct'), (float) $settings->get('targetMarkupPct'), $feePct, (float) $settings->get('taxPct'), (float) $sold['max_price'], $price);
                $priceRows[] = $row;
            }

            $period = $periodSales[$productId] ?? ['qty' => 0.0, 'revenue' => 0.0, 'max_price' => 0.0];
            $result[] = [
                'product_id' => $productId,
                'product_name' => (string) ($product['product'] ?? ''),
                'description' => (string) ($product['description'] ?? ''),
                'sku' => (string) ($product['sku'] ?? ''),
                'type' => (string) $product['type'],
                'unity' => (string) ($product['unity'] ?? ''),
                'price' => $price,
                'rows' => $priceRows,
                'own_row' => $ownRow,
                'own_inventory_id' => $ownRow !== null ? (int) $ownRow['inventory_id'] : $targetInventoryId,
                'target_inventory_id' => $targetInventoryId,
                'own_price_range' => Calc::priceRange($unitCost, (float) $settings->get('minMarkupPct'), (float) $settings->get('targetMarkupPct'), (float) $settings->get('feePct'), (float) $settings->get('taxPct'), (float) $sold['max_price'], $price),
                'own_stock' => round($ownStock, 3),
                'position' => round($position, 3),
                'own_minimum' => $ownMinimum,
                'own_maximum' => $ownMaximum,
                'stock_range' => $stockRange,
                'needed' => $needed,
                'full_stock' => $fullStock,
                'full_suggestion' => $fullSuggestion,
                'full_commitment' => $fullCommitment,
                'supplier_id' => $supplier ? (int) $supplier['people_id'] : null,
                'supplier_name' => $supplier ? (string) (($supplier['alias'] ?? '') !== '' ? $supplier['alias'] : $supplier['name']) : null,
                'lead_time_days' => $leadTime,
                'unit_cost' => $unitCost,
                'cost_source' => $costSource,
                'units_sold' => $sold['qty'],
                'daily_demand' => $daily,
                'period_units' => $period['qty'],
                'period_revenue' => $period['revenue'],
            ];
        }

        return $result;
    }

    /**
     * Units and revenue sold per product: sale orders of the company, real status open or closed (canceled and
     * waiting payment excluded; carts are order_type "cart"), root items only, every channel.
     *
     * @return array<int, array{qty: float, revenue: float, max_price: float}>
     */
    private function salesByProduct(int $companyId, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $sales = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT op.product_id, SUM(op.quantity) AS qty, SUM(op.total) AS revenue, MAX(op.price) AS max_price
             FROM order_product op
             INNER JOIN orders o ON o.id = op.order_id
             INNER JOIN status s ON s.id = o.status_id
             WHERE o.provider_id = :company AND o.order_type = :type AND s.real_status IN (:statuses)
               AND op.order_product_id IS NULL AND o.order_date BETWEEN :start AND :end
             GROUP BY op.product_id',
            [
                'company' => $companyId,
                'type' => 'sale',
                'statuses' => self::SALE_REAL_STATUSES,
                'start' => $start->format('Y-m-d H:i:s'),
                'end' => $end->format('Y-m-d H:i:s'),
            ],
            ['statuses' => ArrayParameterType::STRING]
        ) as $row) {
            $sales[(int) $row['product_id']] = [
                'qty' => (float) $row['qty'],
                'revenue' => (float) $row['revenue'],
                'max_price' => (float) $row['max_price'],
            ];
        }

        return $sales;
    }

    private function connection(): Connection
    {
        return $this->manager->getConnection();
    }
}
