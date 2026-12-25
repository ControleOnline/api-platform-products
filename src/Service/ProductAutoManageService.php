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
     * the flag off only get the suggestion in auto_manage_log. $dispatchPrices = false: the new price ranges are
     * stored but not sent to the marketplaces now (preview them with mercadolivre:pricing:sync --dry-run first).
     */
    public function recalculate(People $company, bool $dispatchPrices = true): array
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
                    'fee_source' => $row['fee_source'] ?? null,
                    'fixed_fee' => $row['fixed_fee'] ?? null,
                    'price_calculated' => $row['price_range_calculated'] ?? null,
                    'price_floor' => $product['price_floor'],
                    'price_floor_active' => (bool) ($row['price_floor_active'] ?? false),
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

                if (!$isOwnPrimary && !empty($row['is_fulfillment']) && isset($row['full_range']) && (int) ($row['auto_manage_stock'] ?? 0) === 1) {
                    if ((int) $row['minimum'] !== $row['full_range']['minimum'] || (int) $row['maximum'] !== $row['full_range']['maximum']) {
                        $summary['stock_updated']++;
                        $summary['full_stock_updated'] = ($summary['full_stock_updated'] ?? 0) + 1;
                    }
                    $set[] = 'minimum = :minimum';
                    $set[] = 'maximum = :maximum';
                    $params['minimum'] = $row['full_range']['minimum'];
                    $params['maximum'] = $row['full_range']['maximum'];
                    $log['stock_suggestion'] = $row['full_range'];
                    $log['full_units_sold'] = $row['full_units_sold'];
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

        if ($dispatchPrices && $priceChanged !== [] && $this->dispatcher) {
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
            // Open drafts of the routine, for the "Atualizar pedido N (rascunho)" action (#90).
            'drafts' => array_values(array_unique(array_values($this->openDrafts($company)))),
        ];
    }

    /**
     * What to send to the Full (#84, screen "Sugestão do Full"): per product with a Full stock, the Mercado Livre
     * replenishment suggestion, the share the company allows (restock_limit_pct, default fullRestockPct, and the
     * per-product cap), the Full stock (ERP and what Mercado Livre reports), the Full minimum/maximum and the own
     * stock that can supply it. "to_send" never goes beyond the own available stock. Ranked by units to send, then by
     * units sold from the Full in the reference window.
     *
     * @return array{items: list<array<string, mixed>>, totals: array<string, mixed>, settings: array<string, mixed>}
     */
    public function getFullSuggestion(People $company, bool $onlyToSend = true): array
    {
        $settings = $this->getSettings($company);
        $analysis = $this->analyze($company, $settings, null, null);
        $items = [];
        foreach ($analysis as $product) {
            $ownAvailable = 0.0;
            foreach ($product['rows'] as $row) {
                if (empty($row['is_fulfillment']) && ($row['inventory_type'] ?? '') !== 'damaged') {
                    $ownAvailable += (float) ($row['available'] ?? 0);
                }
            }
            foreach ($product['rows'] as $row) {
                if (empty($row['is_fulfillment'])) {
                    continue;
                }
                $limit = $row['restock_limit_pct'] !== null ? (float) $row['restock_limit_pct'] : (float) $settings->get('fullRestockPct');
                $cap = $row['restock_max_quantity'] !== null ? (int) $row['restock_max_quantity'] : null;
                $suggestion = $row['restock_suggestion'] !== null ? (float) $row['restock_suggestion'] : null;
                $commitment = Calc::fullCommitment($suggestion, $limit, $cap !== null ? (float) $cap : null);
                $toSend = (int) max(0, min($commitment, floor(max(0.0, $ownAvailable))));
                if ($onlyToSend && $commitment <= 0) {
                    continue;
                }
                $items[] = [
                    'product_id' => $product['product_id'],
                    'product_name' => $product['product_name'],
                    'sku' => $product['sku'],
                    'unity' => $product['unity'],
                    'price' => $product['price'],
                    'full_inventory_id' => (int) $row['inventory_id'],
                    'full_product_inventory_id' => (int) $row['pi_id'],
                    'full_available' => (float) $row['available'],
                    'full_external_stock' => $row['external_stock'] !== null ? (float) $row['external_stock'] : null,
                    'full_minimum' => (int) ($row['full_range']['minimum'] ?? $row['minimum']),
                    'full_maximum' => (int) ($row['full_range']['maximum'] ?? $row['maximum']),
                    'full_units_sold' => (float) ($row['full_units_sold'] ?? 0),
                    'full_daily_demand' => round((float) ($row['full_daily_demand'] ?? 0), 4),
                    'ml_suggestion' => $suggestion,
                    'limit_pct' => $limit,
                    'cap' => $cap,
                    'commitment' => $commitment,
                    'own_inventory_id' => $product['own_inventory_id'],
                    'own_available' => $ownAvailable,
                    'to_send' => $toSend,
                    'missing' => max(0, $commitment - $toSend),
                    'auto_manage_stock' => (int) ($row['auto_manage_stock'] ?? 1) === 1,
                    'unit_cost' => $product['unit_cost'],
                    'cost_estimated' => $product['cost_estimated'],
                ];
            }
        }
        usort($items, static fn(array $a, array $b): int => [$b['to_send'], $b['commitment'], $b['full_units_sold']] <=> [$a['to_send'], $a['commitment'], $a['full_units_sold']]);

        return [
            'items' => $items,
            'totals' => [
                'products' => count($items),
                'ml_suggestion' => array_sum(array_map(static fn(array $i): float => (float) ($i['ml_suggestion'] ?? 0), $items)),
                'commitment' => array_sum(array_column($items, 'commitment')),
                'to_send' => array_sum(array_column($items, 'to_send')),
                'missing' => array_sum(array_column($items, 'missing')),
            ],
            'settings' => ['full_restock_pct' => (float) $settings->get('fullRestockPct'), 'reference_days' => $settings->referenceDays()],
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
     * Purchase drafts of the stocks with auto_manage_stock on that fell below the minimum: one order per supplier,
     * and one single draft "Fornecedor a definir" (placeholder person of the tenant) for the products without a
     * supplier (#48). Items valued at the current cost (real or estimated), ranked by total profit in the last 30
     * days, then by units sold. Orders are real status "pending", label "draft", for the buyer to review and send.
     *
     * An open draft of the routine (still "draft") is rebuilt in place instead of creating another one; a draft
     * whose group has nothing left to buy is removed. New drafts only when the configured frequency is due
     * (or $force).
     */
    public function generatePurchaseOrders(People $company, bool $force = false): array
    {
        $settings = $this->getSettings($company);
        $drafts = $this->openDrafts($company);
        if (!$force && $drafts === [] && !$this->isPurchaseGenerationDue($company, $settings)) {
            return ['company' => (int) $company->getId(), 'skipped' => 'not_due', 'orders' => []];
        }

        [$start, $end] = Calc::resolvePeriod('month', null, null);
        $analysis = $this->analyze($company, $settings, $start, $end);
        $rows = [];
        foreach ($analysis as $product) {
            if ($product['needed'] <= 0 || $product['own_row'] === null || (int) $product['own_row']['auto_manage_stock'] !== 1) {
                continue;
            }
            $rows[] = $this->suggestionRow($company, $product);
        }

        $result = [
            'company' => (int) $company->getId(),
            'status' => 'pending/' . self::DRAFT_STATUS,
            'period' => ['from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d')],
            'orders' => [],
            'removed_drafts' => [],
            'without_supplier' => [],
        ];
        $touched = [];
        $groups = Calc::groupBySupplier($rows);
        if ($groups !== []) {
            $status = $this->draftStatus();
            $productStatus = $this->statusService->discoveryStatus('open', 'open', 'order_product');
            foreach ($groups as $group) {
                $placeholder = $group['supplier_id'] === null;
                $supplier = $placeholder
                    ? $this->placeholderSupplier()
                    : $this->manager->getRepository(People::class)->find((int) $group['supplier_id']);
                if (!$supplier instanceof People) {
                    continue;
                }
                $supplierId = (int) $supplier->getId();
                $existingId = $drafts[$supplierId] ?? null;
                $order = $existingId ? $this->manager->getRepository(Order::class)->find($existingId) : null;
                $order = $this->writeDraft($company, $supplier, $order instanceof Order ? $order : null, $group['rows'], $status, $productStatus, $settings, $placeholder, $start, $end);
                $touched[$supplierId] = true;

                $units = array_sum(array_map(static fn(array $r): float => (float) $r['needed'], $group['rows']));
                $result['orders'][] = [
                    'order_id' => (int) $order->getId(),
                    'action' => $existingId ? 'updated' : 'created',
                    'supplier_id' => $supplierId,
                    'supplier_name' => $placeholder ? self::PLACEHOLDER_SUPPLIER_NAME : (string) $group['supplier_name'],
                    'placeholder_supplier' => $placeholder,
                    'items' => count($group['rows']),
                    'units' => $units,
                    'estimated_items' => count(array_filter($group['rows'], static fn(array $r): bool => (bool) $r['cost_estimated'])),
                    'items_without_cost' => count(array_filter($group['rows'], static fn(array $r): bool => $r['unit_cost'] === null)),
                    'total' => round((float) $order->getPrice(), 2),
                ];
                if ($placeholder) {
                    $result['without_supplier'] = array_map(static fn(array $r): array => [
                        'product_id' => $r['product_id'],
                        'product_name' => $r['product_name'],
                        'needed' => $r['needed'],
                    ], $group['rows']);
                }
            }
        }

        foreach ($drafts as $supplierId => $orderId) {
            if (!isset($touched[$supplierId])) {
                $this->removeDraft($orderId);
                $result['removed_drafts'][] = $orderId;
            }
        }

        return $result;
    }

    /** Name of the placeholder supplier of the drafts with products without a supplier (#48). */
    public const PLACEHOLDER_SUPPLIER_NAME = 'Fornecedor a definir';

    /** @param list<array<string, mixed>> $rows ranked suggestion rows of one supplier group */
    private function writeDraft(People $company, People $supplier, ?Order $order, array $rows, Status $status, Status $productStatus, AutoManageSettings $settings, bool $placeholder, \DateTimeImmutable $start, \DateTimeImmutable $end): Order
    {
        $now = new \DateTime();
        $estimated = count(array_filter($rows, static fn(array $r): bool => (bool) $r['cost_estimated']));
        $withoutCost = count(array_filter($rows, static fn(array $r): bool => $r['unit_cost'] === null));
        $comments = 'Pedido de compra automático (estoque abaixo do mínimo), ordenado por lucro no período e giro.';
        if ($placeholder) {
            $comments .= ' Fornecedor a definir: escolha o fornecedor antes de enviar.';
        }
        if ($estimated > 0) {
            $comments .= sprintf(' %d de %d itens com custo ESTIMADO (%% do preço de venda) até chegarem os custos reais.', $estimated, count($rows));
        }
        if ($withoutCost > 0) {
            $comments .= sprintf(' %d itens sem custo.', $withoutCost);
        }

        if ($order === null) {
            $order = new Order();
            $order->setStatus($status);
            $order->setProvider($supplier);
            $order->setClient($company);
            $order->setPayer($company);
            $order->setOrderType('purchase');
            $order->setApp('StockAdjustment');
            $order->setOrderDate($now);
            $this->manager->persist($order);
        } else {
            // Rebuilt in place: the old lines go away without the order listeners (it is still a draft of the routine).
            $this->connection()->executeStatement('DELETE FROM order_product WHERE order_id = ?', [(int) $order->getId()]);
            $this->manager->refresh($order);
        }
        $order->setAlterDate($now);
        $order->setComments($comments);
        $order->addOtherInformations(self::AUTO_PURCHASE_KEY, [
            'generated_at' => date('c'),
            'frequency' => $settings->get('purchaseFrequency'),
            'ranking' => 'total_profit, sold_quantity',
            'period' => ['from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d')],
            'placeholder_supplier' => $placeholder,
            'estimated_items' => $estimated,
            'products' => array_map(static fn(array $r): int => (int) $r['product_id'], $rows),
        ]);

        $total = 0.0;
        foreach ($rows as $row) {
            $productEntity = $this->manager->getRepository(Product::class)->find((int) $row['product_id']);
            if (!$productEntity instanceof Product) {
                continue;
            }
            $inventory = $row['own_inventory_id'] ? $this->manager->getRepository(Inventory::class)->find((int) $row['own_inventory_id']) : null;
            $unitCost = round((float) ($row['unit_cost'] ?? 0), 2);
            $quantity = (float) $row['needed'];
            $orderProduct = new OrderProduct();
            $orderProduct->setOrder($order);
            $orderProduct->setProduct($productEntity);
            $orderProduct->setStatus($productStatus);
            $orderProduct->setQuantity($quantity);
            $orderProduct->setPrice($unitCost);
            $orderProduct->setTotal(round($unitCost * $quantity, 2));
            $orderProduct->setComment(match (true) {
                $row['unit_cost'] === null => 'sem custo',
                (bool) $row['cost_estimated'] => 'custo estimado',
                default => 'custo: ' . (string) $row['cost_source'],
            });
            if ($inventory instanceof Inventory) {
                $orderProduct->setInInventory($inventory);
            }
            $order->addOrderProduct($orderProduct);
            $this->manager->persist($orderProduct);
            $total += round($unitCost * $quantity, 2);
        }

        $order->setPrice(round($total, 2));
        $this->manager->flush();

        return $order;
    }

    /** Open drafts of the routine: supplier (provider) id => newest order id. @return array<int, int> */
    private function openDrafts(People $company): array
    {
        $statusId = $this->draftStatusId();
        if ($statusId === null) {
            return [];
        }
        $drafts = [];
        foreach ($this->connection()->fetchAllAssociative(
            "SELECT id, provider_id FROM orders WHERE client_id = ? AND order_type = 'purchase' AND status_id = ? AND other_informations LIKE ?
              ORDER BY id DESC",
            [(int) $company->getId(), $statusId, '%"' . self::AUTO_PURCHASE_KEY . '"%']
        ) as $row) {
            $drafts[(int) $row['provider_id']] ??= (int) $row['id'];
        }

        return $drafts;
    }

    private function removeDraft(int $orderId): void
    {
        $connection = $this->connection();
        if ((int) $connection->fetchOne('SELECT COUNT(*) FROM order_invoice WHERE order_id = ?', [$orderId]) > 0) {
            return;
        }
        try {
            $connection->transactional(static function (Connection $connection) use ($orderId): void {
                $connection->executeStatement('DELETE FROM order_product WHERE order_id = ?', [$orderId]);
                $connection->executeStatement('DELETE FROM orders WHERE id = ?', [$orderId]);
            });
        } catch (\Throwable) {
            // Referenced elsewhere: keep it (the buyer can cancel it).
        }
    }

    /** Placeholder person (company, people_type J) of the drafts without a supplier; never linked to products. */
    private function placeholderSupplier(): People
    {
        $repository = $this->manager->getRepository(People::class);
        $supplier = $repository->findOneBy(['name' => self::PLACEHOLDER_SUPPLIER_NAME, 'peopleType' => 'J'], ['id' => 'ASC']);
        if ($supplier instanceof People) {
            return $supplier;
        }
        $connection = $this->connection();
        $language = $connection->fetchOne("SELECT id FROM language WHERE language = 'pt-br' LIMIT 1");
        $connection->insert('people', [
            'name' => self::PLACEHOLDER_SUPPLIER_NAME,
            'alias' => self::PLACEHOLDER_SUPPLIER_NAME,
            'people_type' => 'J',
            'language_id' => $language ?: null,
            'enable' => 1,
        ]);

        return $repository->find((int) $connection->lastInsertId());
    }

    private function draftStatusId(): ?int
    {
        $id = $this->connection()->fetchOne(
            "SELECT id FROM status WHERE real_status = 'pending' AND status = ? AND context = 'order' ORDER BY id LIMIT 1",
            [self::DRAFT_STATUS]
        );

        return $id === false || $id === null ? null : (int) $id;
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
            'cost_source' => $product['cost_source'],
            'cost_estimated' => $product['cost_estimated'],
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
            'SELECT p.id, p.product, p.description, p.sku, p.price, p.type, p.default_in_inventory_id, pu.product_unit AS unity,
                    p.cost_price, p.cost_estimated, p.cost_source, p.price_floor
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
        // Sales that left each stock (out_inventory): the Full range uses only the sales shipped from the Full (#84).
        $referenceSalesByStock = $this->salesByProductAndStock($companyId, $referenceStart, $now);
        $marketplaceFees = $this->marketplaceFeeRates($companyId, $now->modify(sprintf('-%d days', (int) $settings->get('feeHistoryDays'))));
        $listingFees = $this->listingFeeConfigs($company);
        $periodSales = $periodStart && $periodEnd ? $this->salesByProduct($companyId, $periodStart, $periodEnd) : [];
        // The routine's own open drafts are rebuilt on every run: they are neither an open purchase nor a cost (#48).
        $ownDraft = ['draft' => $this->draftStatusId() ?? 0, 'auto' => '%"' . self::AUTO_PURCHASE_KEY . '"%'];
        $openPurchases = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT op.product_id, SUM(op.quantity) AS qty FROM order_product op
             INNER JOIN orders o ON o.id = op.order_id INNER JOIN status s ON s.id = o.status_id
             WHERE o.client_id = :company AND o.order_type = :type AND s.real_status IN (:statuses) AND op.order_product_id IS NULL
               AND NOT (o.status_id = :draft AND o.other_informations LIKE :auto)
             GROUP BY op.product_id',
            ['company' => $companyId, 'type' => 'purchase', 'statuses' => self::OPEN_PURCHASE_REAL_STATUSES] + $ownDraft,
            ['statuses' => ArrayParameterType::STRING]
        ) as $row) {
            $openPurchases[(int) $row['product_id']] = (float) $row['qty'];
        }
        // Last real purchase: estimated bookkeeping purchases (EstimatedPurchase) and own drafts are not real costs.
        $lastPurchaseCost = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT op.product_id, op.price FROM order_product op INNER JOIN orders o ON o.id = op.order_id
             WHERE o.client_id = :company AND o.order_type = :type AND op.price > 0 AND o.order_date >= :since
               AND (o.app IS NULL OR o.app <> :estimatedApp)
               AND NOT (o.status_id = :draft AND o.other_informations LIKE :auto)
             ORDER BY o.order_date DESC, op.id DESC',
            ['company' => $companyId, 'type' => 'purchase', 'since' => $now->modify('-365 days')->format('Y-m-d'), 'estimatedApp' => ProductEstimatedCostService::APP] + $ownDraft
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
            $productCost = $product['cost_price'] !== null && (float) $product['cost_price'] > 0 ? (float) $product['cost_price'] : null;
            $productCostEstimated = (int) ($product['cost_estimated'] ?? 0) === 1;
            if ($unitCost === null && $productCost !== null && !$productCostEstimated) {
                $unitCost = $productCost;
                $costSource = (string) ($product['cost_source'] ?: 'product');
            }
            if ($unitCost === null && isset($lastPurchaseCost[$productId])) {
                $unitCost = $lastPurchaseCost[$productId];
                $costSource = 'last_purchase';
            }
            // Estimated cost (share of the sale price) only when there is no real cost at all (#48).
            if ($unitCost === null && $productCost !== null) {
                $unitCost = $productCost;
                $costSource = (string) ($product['cost_source'] ?: 'estimated');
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
                // "available" is already net of the sales (the Mercado Livre integration takes the units out when the
                // sale arrives), so the open sales (product_inventory.sales) are not subtracted again (#84).
                $ownStock += (float) $row['available'] + (float) $row['transit'];
                $ownPurchases += (float) $row['purchases'];
            }
            $position = $ownStock + max($ownPurchases, $openPurchases[$productId] ?? 0.0);

            $autoStock = $ownRow === null || (int) $ownRow['auto_manage_stock'] === 1;
            $ownMinimum = $autoStock ? $stockRange['minimum'] : (int) $ownRow['minimum'];
            $ownMaximum = $autoStock ? $stockRange['maximum'] : (int) $ownRow['maximum'];
            $needed = Calc::purchaseNeed($position, $ownMinimum, $ownMaximum, $fullCommitment);

            // Mercado Livre fee: the effective rate of the product from the imported finance (commission by listing
            // type, fixed fee, shipping paid by the seller, Mercado Pago/financing fees, retained taxes), else the
            // rate of the whole company, else the configured percentage (#48).
            // Product history: commission share (config mercadoLivreFeePct) + the rest as a fixed amount per unit.
            $mlFixedFee = 0.0;
            $mlEffectivePct = null;
            $mlExtraTaxPct = 0.0;
            $listing = Calc::listingFees($listingFees['items'][$productId] ?? null, $listingFees['flex_per_delivery']);
            // The fees paid in the imported sales win when they are higher than the listing fees at the current price
            // (e.g. fixed fee or shipping missing in the downloaded data): the price never undercharges.
            if ($listing !== null && isset($marketplaceFees['products'][$productId])) {
                $history = $marketplaceFees['products'][$productId];
                $historySplit = Calc::splitFees($history['fees_per_unit'], $history['average_price'], (float) $settings->get('mercadoLivreFeePct'));
                if ($price * $historySplit['pct'] / 100 + $historySplit['fixed'] > $price * $listing['pct'] / 100 + $listing['fixed'] + 0.005) {
                    $listing = null;
                }
            }
            if ($listing !== null) {
                // Fees downloaded from Mercado Livre for the listing (integration#251): commission % + fixed fee +
                // shipping paid by the seller (own Flex delivery cost for Flex listings) + retained taxes observed.
                [$mlFeePct, $mlFixedFee, $mlFeeSource] = [$listing['pct'], $listing['fixed'], 'ml_listing_fees'];
                $mlExtraTaxPct = $listingFees['observed_tax_pct'];
                $mlEffectivePct = $price > 0 ? round($mlFeePct + $mlExtraTaxPct + $mlFixedFee / $price * 100, 2) : null;
            } elseif (isset($marketplaceFees['products'][$productId])) {
                $history = $marketplaceFees['products'][$productId];
                $split = Calc::splitFees($history['fees_per_unit'], $history['average_price'], (float) $settings->get('mercadoLivreFeePct'));
                [$mlFeePct, $mlFixedFee, $mlFeeSource, $mlEffectivePct] = [$split['pct'], $split['fixed'], 'finance_product', $history['effective_pct']];
            } elseif ($marketplaceFees['company'] !== null) {
                [$mlFeePct, $mlFeeSource, $mlEffectivePct] = [$marketplaceFees['company'], 'finance_company', $marketplaceFees['company']];
            } else {
                [$mlFeePct, $mlFeeSource] = [(float) $settings->get('mercadoLivreFeePct'), 'config'];
            }
            // Packaging per unit (product override, else the company default) is part of the unit cost of the price.
            $packaging = $listingFees['packaging_overrides'][$productId] ?? $listingFees['packaging_default'];
            $priceCost = $unitCost !== null ? $unitCost + $packaging : null;
            // Price floor (#48): only while there is no real cost (estimated or unknown cost).
            $floor = $product['price_floor'] !== null && (float) $product['price_floor'] > 0 ? (float) $product['price_floor'] : null;
            $floorActive = $settings->priceFloorEnabled() && $floor !== null && ($costSource === null || str_starts_with($costSource, 'estimated'));

            $priceRows = [];
            foreach ($rows as $row) {
                // Mercado Livre fee for stocks that sell there: linked to an ML showcase, or a marketplace (Full) warehouse.
                $isMarketplace = (int) $row['ml_channel'] > 0 || $row['is_fulfillment'];
                $feePct = $isMarketplace ? $mlFeePct : (float) $settings->get('feePct');
                $row['fee_pct'] = $feePct;
                $row['fee_source'] = $isMarketplace ? $mlFeeSource : 'config';
                $row['fixed_fee'] = $isMarketplace ? $mlFixedFee : 0.0;
                $rowTaxPct = (float) $settings->get('taxPct') + ($isMarketplace ? $mlExtraTaxPct : 0.0);
                $range = Calc::priceRange($priceCost, (float) $settings->get('minMarkupPct'), (float) $settings->get('targetMarkupPct'), $feePct, $rowTaxPct, (float) $sold['max_price'], $price, $row['fixed_fee']);
                $row['price_range_calculated'] = $range;
                $row['price_range'] = $floorActive ? Calc::applyPriceFloor($range, $floor) : $range;
                $row['price_floor_active'] = $floorActive;
                if ($row['is_fulfillment']) {
                    // Minimum/maximum of the Full (#84): same formula as the own stock, over the sales shipped from
                    // this Full warehouse; the per-product cap (restock_max_quantity) still limits it.
                    $fullSold = (float) ($referenceSalesByStock[$productId][(int) $row['inventory_id']] ?? 0.0);
                    $fullDaily = Calc::dailyDemand($fullSold, $settings->referenceDays());
                    $fullRange = Calc::stockRange($fullDaily, $leadTime, (float) $settings->get('safetyDays'), (float) $settings->get('cycleDays'));
                    if ($row['restock_max_quantity'] !== null && (int) $row['restock_max_quantity'] > 0) {
                        $cap = (int) $row['restock_max_quantity'];
                        $fullRange = ['minimum' => min($fullRange['minimum'], $cap), 'maximum' => min($fullRange['maximum'], $cap)];
                    }
                    $row['full_units_sold'] = $fullSold;
                    $row['full_daily_demand'] = $fullDaily;
                    $row['full_range'] = $fullRange;
                }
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
                'cost_estimated' => $costSource !== null && str_starts_with($costSource, 'estimated'),
                'price_floor' => $floor,
                'price_floor_active' => $floorActive,
                'ml_fee_pct' => $mlFeePct,
                'ml_fee_source' => $mlFeeSource,
                'ml_fixed_fee' => $mlFixedFee,
                'ml_extra_tax_pct' => $mlExtraTaxPct,
                'packaging_cost' => $packaging,
                'flex_cost_configured' => $listingFees['flex_per_delivery'] !== null,
                'ml_effective_fee_pct' => $mlEffectivePct,
                'units_sold' => $sold['qty'],
                'daily_demand' => $daily,
                'period_units' => $period['qty'],
                'period_revenue' => $period['revenue'],
            ];
        }

        return $result;
    }

    /**
     * Fee configs written by the Mercado Livre fees worker (integration#251): per-product listing fees, own Flex
     * delivery cost and packaging. Empty values count as 0 (the owner fills them in).
     *
     * @return array{items: array<int, list<array>>, flex_per_delivery: ?float, observed_tax_pct: float, packaging_default: float, packaging_overrides: array<int, float>}
     */
    private function listingFeeConfigs(People $company): array
    {
        $read = function (string $key) use ($company): array {
            $value = $this->configService->getConfig($company, $key, true);
            if (is_string($value)) {
                $value = json_decode($value, true);
            }

            return is_array($value) ? $value : [];
        };
        $items = [];
        foreach ($read('mercado-livre-fees-items') as $productId => $rows) {
            if (is_array($rows)) {
                $items[(int) $productId] = array_values(array_filter($rows, 'is_array'));
            }
        }
        $flex = $read('mercado-livre-flex-cost');
        $fees = $read('mercado-livre-fees');
        $packagingDefault = 0.0;
        foreach ((array) ($read('product-packaging-default')['items'] ?? []) as $item) {
            if (is_array($item)) {
                $packagingDefault += max(0, (float) ($item['unit_cost'] ?? 0)) * max(0, (float) ($item['quantity'] ?? 1));
            }
        }
        $overrides = [];
        foreach ($read('product-packaging-overrides') as $productId => $cost) {
            if (is_numeric($cost)) {
                $overrides[(int) $productId] = max(0, (float) $cost);
            }
        }

        return [
            'items' => $items,
            'flex_per_delivery' => is_numeric($flex['per_delivery'] ?? null) ? (float) $flex['per_delivery'] : null,
            'observed_tax_pct' => is_numeric($fees['observed']['total']['tax_pct'] ?? null) ? max(0, (float) $fees['observed']['total']['tax_pct']) : 0.0,
            'packaging_default' => round($packagingDefault, 4),
            'packaging_overrides' => $overrides,
        ];
    }

    /** Finance categories (created by the marketplace finance import) that are a cost of each sale (#48). */
    public const SALE_FEE_CATEGORIES = [
        'Tarifa de venda Mercado Livre',
        'Tarifa Mercado Pago',
        'Taxa de parcelamento',
        'Frete Mercado Envios',
        'Impostos retidos',
    ];

    /**
     * Effective Mercado Livre fee rate (% of the sale) per product and for the whole company, from the finance
     * entries imported for each sale since $since (canceled sales excluded). Each order's fees are split among its
     * items by revenue share.
     *
     * @return array{products: array<int, array{effective_pct: float, fees_per_unit: float, average_price: float}>, company: ?float, orders: int}
     */
    public function marketplaceFeeRates(int $companyId, \DateTimeImmutable $since): array
    {
        $connection = $this->connection();
        try {
            $fees = [];
            foreach ($connection->fetchAllAssociative(
                'SELECT o.id AS order_id, SUM(i.price) AS fees
                   FROM orders o
                   INNER JOIN status s ON s.id = o.status_id
                   INNER JOIN order_invoice oi ON oi.order_id = o.id
                   INNER JOIN invoice i ON i.id = oi.invoice_id
                   INNER JOIN category c ON c.id = i.category_id
                  WHERE o.provider_id = :company AND o.order_type = :type AND o.app = :app AND s.real_status IN (:statuses)
                    AND o.order_date >= :since AND c.name IN (:categories)
                  GROUP BY o.id',
                ['company' => $companyId, 'type' => 'sale', 'app' => 'MercadoLivre', 'statuses' => self::SALE_REAL_STATUSES, 'since' => $since->format('Y-m-d H:i:s'), 'categories' => self::SALE_FEE_CATEGORIES],
                ['statuses' => ArrayParameterType::STRING, 'categories' => ArrayParameterType::STRING]
            ) as $row) {
                $fees[(int) $row['order_id']] = (float) $row['fees'];
            }
            if ($fees === []) {
                return ['products' => [], 'company' => null, 'orders' => 0];
            }
            $items = $connection->fetchAllAssociative(
                'SELECT op.order_id, op.product_id, op.total, op.quantity FROM order_product op
                  WHERE op.order_id IN (:orders) AND op.order_product_id IS NULL AND op.total > 0',
                ['orders' => array_keys($fees)],
                ['orders' => ArrayParameterType::INTEGER]
            );
        } catch (\Throwable) {
            return ['products' => [], 'company' => null, 'orders' => 0]; // schema without the finance tables
        }

        $orderRevenue = [];
        foreach ($items as $item) {
            $orderRevenue[(int) $item['order_id']] = ($orderRevenue[(int) $item['order_id']] ?? 0) + (float) $item['total'];
        }
        $byProduct = [];
        $totalFees = 0.0;
        $totalRevenue = 0.0;
        foreach ($items as $item) {
            $orderId = (int) $item['order_id'];
            $revenue = (float) $item['total'];
            $share = $orderRevenue[$orderId] > 0 ? $revenue / $orderRevenue[$orderId] : 0;
            $productId = (int) $item['product_id'];
            $byProduct[$productId]['fees'] = ($byProduct[$productId]['fees'] ?? 0) + $fees[$orderId] * $share;
            $byProduct[$productId]['revenue'] = ($byProduct[$productId]['revenue'] ?? 0) + $revenue;
            $byProduct[$productId]['qty'] = ($byProduct[$productId]['qty'] ?? 0) + max(0, (float) $item['quantity']);
            $totalFees += $fees[$orderId] * $share;
            $totalRevenue += $revenue;
        }
        $products = [];
        foreach ($byProduct as $productId => $row) {
            $rate = Calc::effectiveFeePct($row['fees'], $row['revenue']);
            if ($rate !== null && ($row['qty'] ?? 0) > 0) {
                $products[$productId] = [
                    'effective_pct' => $rate,
                    'fees_per_unit' => round($row['fees'] / $row['qty'], 4),
                    'average_price' => round($row['revenue'] / $row['qty'], 4),
                ];
            }
        }

        return ['products' => $products, 'company' => Calc::effectiveFeePct($totalFees, $totalRevenue), 'orders' => count($fees)];
    }

    /**
     * Price preview of every product (read only, #48): current price, fees, cost, margin at the current price,
     * calculated and floored range of the marketplace stock. $assumeFloor: simulate the floor even if the company
     * has not turned it on yet (with the stored price_floor, else the current price as the floor).
     */
    public function pricePreview(People $company, bool $assumeFloor = false): array
    {
        $settings = $this->getSettings($company);
        if ($assumeFloor && !$settings->priceFloorEnabled()) {
            $settings = new AutoManageSettings(array_merge($settings->toArray(), ['priceFloorEnabled' => 1]));
        }
        $taxPct = (float) $settings->get('taxPct');
        $items = [];
        foreach ($this->analyze($company, $settings, null, null) as $product) {
            $row = null;
            foreach ($product['rows'] as $candidate) {
                if ((int) $candidate['ml_channel'] > 0 || $candidate['is_fulfillment']) {
                    $row = $candidate;
                    break;
                }
            }
            $price = $product['price'];
            $floor = $product['price_floor'] ?? ($assumeFloor ? $price : null);
            $calculated = $row['price_range_calculated'] ?? null;
            $range = $calculated;
            if ($calculated !== null && $floor !== null && ($product['cost_source'] === null || str_starts_with((string) $product['cost_source'], 'estimated')) && $settings->priceFloorEnabled()) {
                $range = Calc::applyPriceFloor($calculated, $floor);
            }
            $items[] = [
                'product_id' => $product['product_id'],
                'sku' => $product['sku'],
                'product' => $product['product_name'],
                'price' => $price,
                'price_floor' => $floor,
                'fee_pct' => $product['ml_fee_pct'],
                'fixed_fee' => $product['ml_fixed_fee'],
                'packaging_cost' => $product['packaging_cost'],
                'flex_cost_configured' => $product['flex_cost_configured'],
                'extra_tax_pct' => $product['ml_extra_tax_pct'],
                'effective_fee_pct' => $product['ml_effective_fee_pct'],
                'fee_source' => $product['ml_fee_source'],
                'tax_pct' => $taxPct,
                'unit_cost' => $product['unit_cost'],
                'cost_source' => $product['cost_source'],
                'net_margin_pct_at_price' => Calc::netMarginPct($price, $product['unit_cost'] !== null ? $product['unit_cost'] + $product['packaging_cost'] : null, (float) $product['ml_fee_pct'], $taxPct + $product['ml_extra_tax_pct'], (float) $product['ml_fixed_fee']),
                'calculated_minimum' => $calculated['minimum'] ?? null,
                'minimum' => $range['minimum'] ?? null,
                'maximum' => $range['maximum'] ?? null,
                'marketplace_stock' => $row !== null,
                'auto_manage_price' => $row !== null && (int) $row['auto_manage_price'] === 1,
            ];
        }

        return ['settings' => $settings->toArray(), 'items' => $items];
    }

    /**
     * Units and revenue sold per product: sale orders of the company, real status open or closed (canceled and
     * waiting payment excluded; carts are order_type "cart"), root items only, every channel.
     *
     * @return array<int, array{qty: float, revenue: float, max_price: float}>
     */
    /** @return array<int, array<int, float>> product id => stock (out_inventory) id => units sold */
    private function salesByProductAndStock(int $companyId, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $sales = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT op.product_id, op.out_inventory_id, SUM(op.quantity) AS qty
             FROM order_product op
             INNER JOIN orders o ON o.id = op.order_id
             INNER JOIN status s ON s.id = o.status_id
             WHERE o.provider_id = :company AND o.order_type = :type AND s.real_status IN (:statuses)
               AND op.order_product_id IS NULL AND op.out_inventory_id IS NOT NULL AND o.order_date BETWEEN :start AND :end
             GROUP BY op.product_id, op.out_inventory_id',
            [
                'company' => $companyId,
                'type' => 'sale',
                'statuses' => self::SALE_REAL_STATUSES,
                'start' => $start->format('Y-m-d H:i:s'),
                'end' => $end->format('Y-m-d H:i:s'),
            ],
            ['statuses' => ArrayParameterType::STRING]
        ) as $row) {
            $sales[(int) $row['product_id']][(int) $row['out_inventory_id']] = (float) $row['qty'];
        }

        return $sales;
    }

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
