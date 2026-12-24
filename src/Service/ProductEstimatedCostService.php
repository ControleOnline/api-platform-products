<?php

namespace ControleOnline\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Estimated cost of goods sold while the real purchase prices are unknown (ControleOnline/api-platform-products#32).
 *
 * One "estimated purchase" per month (orders: order_type purchase, app EstimatedPurchase, status estimated/closed),
 * one line per product sold that month: quantity = units sold, unit cost = the real cost when known (preferred
 * supplier cost or a cost applied from a CSV), else X% (default 50%) of the month's average sale price. The product
 * cost used by the margin and the purchase suggestion then comes from the "last purchase" rule that already exists.
 *
 * - Stock: lines have no in_inventory, so nothing enters the physical stock (sales already left it).
 * - Finance: one invoice per month, status estimated (closed, no wallet), category "Custo das mercadorias vendidas":
 *   it shows up in the income statement (DRE) but never in the cash, the wallets or the open payables.
 * - Everything is written with plain SQL on purpose: creating these orders through the ORM would fire the order
 *   listeners (order.created push to the devices, queues), which make no sense for a bookkeeping estimate.
 * - Marked with other_informations.estimated_purchase (orders) and EstimatedPurchase (invoices): regenerate,
 *   replace with real costs or purge in one go.
 */
class ProductEstimatedCostService
{
    public const APP = 'EstimatedPurchase';
    public const KEY = 'estimated_purchase';
    public const STATUS_LABEL = 'estimated';
    public const SUPPLIER_NAME = 'Fornecedor estimado (custo fictício)';
    public const PAYMENT_TYPE_NAME = 'Custo estimado';
    public const CATEGORY_PARENT = 'Compras';
    public const CATEGORY_NAME = 'Custo das mercadorias vendidas';
    public const DEFAULT_PCT = 50.0;
    public const CONFIG_KEY = 'estimated-purchase';

    private const SALE_REAL_STATUSES = ['open', 'closed'];

    public function __construct(private readonly EntityManagerInterface $manager)
    {
    }

    /**
     * Builds (or rebuilds) the estimated purchases of every month with sales.
     *
     * @return array{company: int, pct: float, months: array, products: int, total_cost: float, total_revenue: float, removed_months: list<string>, dry_run: bool}
     */
    public function generate(int $companyId, ?float $pct = null, ?string $saleApp = null, bool $dryRun = false): array
    {
        $settings = $this->settings($companyId);
        $pct ??= (float) ($settings['pct'] ?? self::DEFAULT_PCT);
        $saleApp ??= $settings['sale_app'] ?? null;
        $realCosts = $this->realCosts($companyId, $settings);

        $months = [];
        foreach ($this->sales($companyId, $saleApp) as $row) {
            $productId = (int) $row['product_id'];
            $qty = (float) $row['qty'];
            if ($qty <= 0) {
                continue;
            }
            $avgPrice = (float) $row['revenue'] / $qty;
            [$unitCost, $source] = isset($realCosts[$productId])
                ? [$realCosts[$productId]['cost'], $realCosts[$productId]['source']]
                : [round($avgPrice * $pct / 100, 2), 'estimated'];
            $months[$row['month']][] = [
                'product_id' => $productId,
                'quantity' => $qty,
                'avg_sale_price' => round($avgPrice, 2),
                'revenue' => round((float) $row['revenue'], 2),
                'unit_cost' => $unitCost,
                'total' => round($unitCost * $qty, 2),
                'cost_source' => $source,
            ];
        }
        ksort($months);

        $summary = ['company' => $companyId, 'pct' => $pct, 'sale_app' => $saleApp, 'months' => [], 'products' => 0, 'total_cost' => 0.0, 'total_revenue' => 0.0, 'removed_months' => [], 'dry_run' => $dryRun];
        $products = [];
        foreach ($months as $month => $lines) {
            $total = round(array_sum(array_column($lines, 'total')), 2);
            $revenue = round(array_sum(array_column($lines, 'revenue')), 2);
            $summary['months'][$month] = [
                'lines' => count($lines),
                'units' => array_sum(array_column($lines, 'quantity')),
                'revenue' => $revenue,
                'cost' => $total,
                'real_cost_lines' => count(array_filter($lines, static fn (array $l): bool => $l['cost_source'] !== 'estimated')),
            ];
            $summary['total_cost'] += $total;
            $summary['total_revenue'] += $revenue;
            foreach ($lines as $line) {
                $products[$line['product_id']] = true;
            }
        }
        $summary['products'] = count($products);
        $summary['total_cost'] = round($summary['total_cost'], 2);
        $summary['total_revenue'] = round($summary['total_revenue'], 2);

        if ($dryRun) {
            return $summary;
        }

        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $refs = $this->references($companyId);
            $existing = $this->existingOrders($companyId);
            foreach ($months as $month => $lines) {
                $orderId = $existing[$month] ?? null;
                unset($existing[$month]);
                $summary['months'][$month]['order_id'] = $this->writeMonth($companyId, $refs, $month, $lines, $pct, $saleApp, $orderId);
            }
            foreach ($existing as $month => $orderId) {
                $this->deleteOrder($orderId);
                $summary['removed_months'][] = $month;
            }
            $this->storeSettings($companyId, array_merge($settings, ['pct' => $pct, 'sale_app' => $saleApp, 'generated_at' => date('c')]));
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        return $summary;
    }

    /**
     * Daily rebuild of the estimated purchases (#84), only for companies that already generated them once
     * (config "estimated-purchase" with generated_at): same percentage and sales channel as last time. The current
     * month order follows the new sales; months stay the same orders.
     *
     * @return array{months: int, total_cost: float, products: int}|null null when never generated
     */
    public function refreshIfGenerated(int $companyId): ?array
    {
        $settings = $this->settings($companyId);
        if (empty($settings['generated_at'])) {
            return null;
        }
        $summary = $this->generate($companyId);

        return ['months' => count($summary['months']), 'total_cost' => $summary['total_cost'], 'products' => $summary['products']];
    }

    /**
     * Applies real unit costs. $rows: list of [identifier, cost] where identifier is the product SKU, the product id,
     * the Mercado Livre listing id (MLB...) or the seller SKU of the listing. Rebuilds the estimated purchases with
     * the real cost of the matched products.
     *
     * @param list<array{0: string, 1: string|float}> $rows
     */
    public function applyRealCosts(int $companyId, array $rows, bool $dryRun = false): array
    {
        $settings = $this->settings($companyId);
        $costs = is_array($settings['real_costs'] ?? null) ? $settings['real_costs'] : [];
        $matched = [];
        $unmatched = [];
        $invalid = [];
        foreach ($rows as $index => $row) {
            $identifier = trim((string) ($row[0] ?? ''));
            $cost = self::parseMoney($row[1] ?? null);
            if ($identifier === '') {
                continue;
            }
            if ($cost === null || $cost < 0) {
                $invalid[] = ['line' => $index + 1, 'sku' => $identifier, 'cost' => $row[1] ?? null];
                continue;
            }
            $productIds = $this->resolveProducts($companyId, $identifier);
            if ($productIds === []) {
                $unmatched[] = ['line' => $index + 1, 'sku' => $identifier];
                continue;
            }
            foreach ($productIds as $productId) {
                $costs[(string) $productId] = ['cost' => round($cost, 4), 'sku' => $identifier, 'applied_at' => date('c')];
                $matched[] = ['line' => $index + 1, 'sku' => $identifier, 'product_id' => $productId, 'cost' => round($cost, 4)];
            }
        }

        if (!$dryRun) {
            $this->storeSettings($companyId, array_merge($settings, ['real_costs' => $costs]));
            $this->storeRealProductCosts($matched);
        }
        $generated = $dryRun ? null : $this->generate($companyId);

        return [
            'matched' => count($matched),
            'unmatched' => $unmatched,
            'invalid' => $invalid,
            'products' => $matched,
            'regenerated' => $generated,
            'dry_run' => $dryRun,
        ];
    }

    /**
     * The real cost also becomes the product cost (api-platform-products#48), replacing the estimate: the margin of
     * the product list and the purchase drafts use it from now on.
     *
     * @param list<array{product_id: int, cost: float}> $matched
     */
    private function storeRealProductCosts(array $matched): void
    {
        $now = date('Y-m-d H:i:s');
        foreach ($matched as $row) {
            if ((float) $row['cost'] <= 0) {
                continue;
            }
            try {
                $this->connection()->executeStatement(
                    'UPDATE product SET cost_price = ?, cost_estimated = 0, cost_source = ?, cost_updated_at = ? WHERE id = ?',
                    [number_format((float) $row['cost'], 4, '.', ''), 'real_csv', $now, (int) $row['product_id']]
                );
            } catch (\Throwable) {
                return; // schema without the product cost columns yet
            }
        }
    }

    /** Parses "sku;custo" (or comma/tab separated) CSV text; a header line is skipped. */
    public static function parseCsv(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $delimiter = str_contains($line, ';') ? ';' : (str_contains($line, "\t") ? "\t" : ',');
            $cells = array_map('trim', str_getcsv($line, $delimiter, '"', '\\'));
            if (count($cells) < 2) {
                continue;
            }
            if ($rows === [] && self::parseMoney($cells[1]) === null) {
                continue; // header
            }
            $rows[] = [$cells[0], $cells[1]];
        }

        return $rows;
    }

    public static function parseMoney(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $text = preg_replace('/[^\d,.\-]/', '', (string) $value) ?? '';
        if ($text === '' || $text === '-') {
            return null;
        }
        if (str_contains($text, ',') && str_contains($text, '.')) {
            // 1.234,56 (Brazil) or 1,234.56
            $text = strrpos($text, ',') > strrpos($text, '.') ? str_replace(['.', ','], ['', '.'], $text) : str_replace(',', '', $text);
        } elseif (str_contains($text, ',')) {
            $text = str_replace(',', '.', $text);
        }

        return is_numeric($text) ? (float) $text : null;
    }

    /** CSV template for the owner: one line per product sold, with the cost in use today. */
    public function exportTemplate(int $companyId): string
    {
        $settings = $this->settings($companyId);
        $real = $this->realCosts($companyId, $settings);
        $pct = (float) ($settings['pct'] ?? self::DEFAULT_PCT);
        $lines = ["sku;custo;produto;anuncio_ml;sku_vendedor;preco_medio_venda;unidades_vendidas;custo_atual;origem_custo"];
        foreach ($this->productSalesTotals($companyId, $settings['sale_app'] ?? null) as $row) {
            $productId = (int) $row['product_id'];
            $avg = (float) $row['qty'] > 0 ? (float) $row['revenue'] / (float) $row['qty'] : 0.0;
            $cost = $real[$productId]['cost'] ?? round($avg * $pct / 100, 2);
            $lines[] = implode(';', [
                $row['sku'],
                isset($real[$productId]) ? self::formatMoney($cost) : '',
                str_replace([';', "\n", "\r"], ' ', (string) $row['product']),
                (string) ($row['ml_item'] ?? ''),
                (string) ($row['seller_sku'] ?? ''),
                self::formatMoney($avg),
                rtrim(rtrim(number_format((float) $row['qty'], 3, '.', ''), '0'), '.'),
                self::formatMoney($cost),
                $real[$productId]['source'] ?? sprintf('estimado %s%%', rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.')),
            ]);
        }

        return implode("\n", $lines) . "\n";
    }

    /** Removes every estimated purchase and its invoice (undo). */
    public function purge(int $companyId): int
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $orders = $this->existingOrders($companyId);
            foreach ($orders as $orderId) {
                $this->deleteOrder($orderId);
            }
            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        return count($orders);
    }

    /** @return list<array{month: string, product_id: int, qty: string, revenue: string}> */
    private function sales(int $companyId, ?string $saleApp): array
    {
        $sql = "SELECT DATE_FORMAT(o.order_date, '%Y-%m') AS month, op.product_id, SUM(op.quantity) AS qty, SUM(op.total) AS revenue
                  FROM order_product op
                  INNER JOIN orders o ON o.id = op.order_id
                  INNER JOIN status s ON s.id = o.status_id
                 WHERE o.provider_id = :company AND o.order_type = 'sale' AND s.real_status IN (:statuses)
                   AND op.order_product_id IS NULL AND op.quantity > 0";
        $params = ['company' => $companyId, 'statuses' => self::SALE_REAL_STATUSES];
        if ($saleApp !== null && $saleApp !== '') {
            $sql .= ' AND o.app = :app';
            $params['app'] = $saleApp;
        }
        $sql .= ' GROUP BY month, op.product_id ORDER BY month, op.product_id';

        return $this->connection()->fetchAllAssociative($sql, $params, ['statuses' => ArrayParameterType::STRING]);
    }

    private function productSalesTotals(int $companyId, ?string $saleApp): array
    {
        $sql = "SELECT p.id AS product_id, p.sku, p.product, SUM(op.quantity) AS qty, SUM(op.total) AS revenue,
                       (SELECT psi.external_code FROM product_showcase_item psi WHERE psi.product_id = p.id AND psi.external_code LIKE 'MLB%' LIMIT 1) AS ml_item,
                       (SELECT JSON_UNQUOTE(JSON_EXTRACT(psi.settings, '$.seller_custom_field')) FROM product_showcase_item psi
                         WHERE psi.product_id = p.id AND JSON_VALID(psi.settings) AND JSON_EXTRACT(psi.settings, '$.seller_custom_field') IS NOT NULL LIMIT 1) AS seller_sku
                  FROM order_product op
                  INNER JOIN orders o ON o.id = op.order_id
                  INNER JOIN status s ON s.id = o.status_id
                  INNER JOIN product p ON p.id = op.product_id
                 WHERE o.provider_id = :company AND o.order_type = 'sale' AND s.real_status IN (:statuses) AND op.order_product_id IS NULL";
        $params = ['company' => $companyId, 'statuses' => self::SALE_REAL_STATUSES];
        if ($saleApp !== null && $saleApp !== '') {
            $sql .= ' AND o.app = :app';
            $params['app'] = $saleApp;
        }
        $sql .= ' GROUP BY p.id, p.sku, p.product ORDER BY revenue DESC';

        try {
            return $this->connection()->fetchAllAssociative($sql, $params, ['statuses' => ArrayParameterType::STRING]);
        } catch (\Throwable) {
            // Without the showcase columns (other schemas): plain list.
            $sql = preg_replace('/,\s*\(SELECT psi\.external_code.*?AS seller_sku/s', '', $sql) ?? $sql;

            return $this->connection()->fetchAllAssociative($sql, $params, ['statuses' => ArrayParameterType::STRING]);
        }
    }

    /**
     * Real costs by product: the preferred supplier cost (product_people, lowest priority with a cost) wins, then the
     * costs applied from a CSV.
     *
     * @return array<int, array{cost: float, source: string}>
     */
    private function realCosts(int $companyId, array $settings): array
    {
        $costs = [];
        foreach ((array) ($settings['real_costs'] ?? []) as $productId => $row) {
            $cost = is_array($row) ? ($row['cost'] ?? null) : $row;
            if (is_numeric($cost)) {
                $costs[(int) $productId] = ['cost' => round((float) $cost, 4), 'source' => 'real_csv'];
            }
        }
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT pp.product_id, pp.cost_price FROM product_people pp INNER JOIN product p ON p.id = pp.product_id
              WHERE p.company_id = ? AND pp.cost_price > 0 ORDER BY pp.product_id, pp.priority ASC, pp.cost_price ASC',
            [$companyId]
        ) as $row) {
            $productId = (int) $row['product_id'];
            if (($costs[$productId]['source'] ?? '') !== 'supplier') {
                $costs[$productId] = ['cost' => round((float) $row['cost_price'], 4), 'source' => 'supplier'];
            }
        }

        return $costs;
    }

    /** @return list<int> */
    private function resolveProducts(int $companyId, string $identifier): array
    {
        $connection = $this->connection();
        $ids = $connection->fetchFirstColumn(
            'SELECT id FROM product WHERE company_id = :company AND (sku = :value OR sku = :ml OR (:numeric = 1 AND id = :id))',
            [
                'company' => $companyId,
                'value' => $identifier,
                'ml' => 'ML' . preg_replace('/[^A-Za-z0-9]/', '', $identifier),
                'numeric' => ctype_digit($identifier) && strlen($identifier) < 10 ? 1 : 0,
                'id' => ctype_digit($identifier) ? (int) $identifier : 0,
            ]
        );
        if ($ids === []) {
            try {
                $ids = $connection->fetchFirstColumn(
                    "SELECT DISTINCT psi.product_id FROM product_showcase_item psi INNER JOIN product p ON p.id = psi.product_id
                      WHERE p.company_id = :company AND (psi.external_code = :value
                         OR (JSON_VALID(psi.settings) AND JSON_UNQUOTE(JSON_EXTRACT(psi.settings, '$.seller_custom_field')) = :value))",
                    ['company' => $companyId, 'value' => $identifier]
                );
            } catch (\Throwable) {
                $ids = [];
            }
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** @param array<string, int> $refs */
    private function writeMonth(int $companyId, array $refs, string $month, array $lines, float $pct, ?string $saleApp, ?int $orderId): int
    {
        $connection = $this->connection();
        $lastDay = (new \DateTimeImmutable($month . '-01'))->modify('last day of this month')->setTime(23, 59, 59);
        $date = min($lastDay, new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $total = round(array_sum(array_column($lines, 'total')), 2);
        $estimatedLines = count(array_filter($lines, static fn (array $l): bool => $l['cost_source'] === 'estimated'));
        $info = [self::KEY => [
            'generated_by' => self::KEY,
            'month' => $month,
            'pct' => $pct,
            'sale_app' => $saleApp,
            'lines' => count($lines),
            'estimated_lines' => $estimatedLines,
            'real_lines' => count($lines) - $estimatedLines,
            'generated_at' => date('c'),
        ]];
        $comments = sprintf(
            'Compra ESTIMADA de %s: custo = %s%% do preço médio de venda até chegarem os preços reais (%d de %d itens já com custo real).',
            $month,
            rtrim(rtrim(number_format($pct, 2, ',', ''), '0'), ','),
            count($lines) - $estimatedLines,
            count($lines)
        );

        if ($orderId === null) {
            $connection->insert('orders', [
                'order_type' => 'purchase',
                'app' => self::APP,
                'status_id' => $refs['order_status'],
                'client_id' => $companyId,
                'payer_people_id' => $companyId,
                'provider_id' => $refs['supplier'],
                'order_date' => $date,
                'alter_date' => date('Y-m-d H:i:s'),
                'price' => $total,
                'comments' => $comments,
                'other_informations' => json_encode($info, JSON_UNESCAPED_UNICODE),
                'user_id' => $refs['user'],
                'notified' => 1,
            ]);
            $orderId = (int) $connection->lastInsertId();
        } else {
            $connection->update('orders', [
                'status_id' => $refs['order_status'],
                'order_date' => $date,
                'price' => $total,
                'comments' => $comments,
                'other_informations' => json_encode($info, JSON_UNESCAPED_UNICODE),
            ], ['id' => $orderId]);
            $connection->executeStatement('DELETE FROM order_product WHERE order_id = ?', [$orderId]);
        }

        foreach ($lines as $line) {
            $connection->insert('order_product', [
                'order_id' => $orderId,
                'product_id' => $line['product_id'],
                'quantity' => $line['quantity'],
                'price' => $line['unit_cost'],
                'total' => $line['total'],
                'status_id' => $refs['order_product_status'],
                'comment' => sprintf('%s: preço médio de venda %s', $line['cost_source'] === 'estimated' ? 'estimado' : 'custo real', number_format($line['avg_sale_price'], 2, ',', '.')),
            ]);
        }

        $this->writeInvoice($companyId, $refs, $orderId, $month, $lastDay->format('Y-m-d'), $total, $info[self::KEY]);

        return $orderId;
    }

    private function writeInvoice(int $companyId, array $refs, int $orderId, string $month, string $dueDate, float $total, array $meta): void
    {
        $connection = $this->connection();
        $invoiceId = $connection->fetchOne('SELECT invoice_id FROM order_invoice WHERE order_id = ? ORDER BY id LIMIT 1', [$orderId]);
        // invoice.other_informations is a Doctrine "json" column filled with a JSON string: keep the same encoding.
        $other = json_encode(json_encode([self::APP => $meta + ['order_id' => $orderId]], JSON_UNESCAPED_UNICODE));
        $description = sprintf('Custo ESTIMADO das mercadorias vendidas em %s (compra #%d)', $month, $orderId);
        $data = [
            'payer_id' => $companyId,
            'receiver_id' => $refs['supplier'],
            'status_id' => $refs['invoice_status'],
            'due_date' => $dueDate,
            'price' => $total,
            'category_id' => $refs['category'],
            'other_informations' => $other,
            'payment_type_id' => $refs['payment_type'],
            'description' => $description,
            'invoice_type' => 'invoice',
            'source_wallet_id' => null,
            'destination_wallet_id' => null,
        ];
        if ($invoiceId === false || $invoiceId === null) {
            $connection->insert('invoice', $data + [
                'portion_number' => 1,
                'installments' => 1,
                'invoice_date' => date('Y-m-d H:i:s'),
                'alter_date' => date('Y-m-d H:i:s'),
                'notified' => 1,
                'user_id' => $refs['user'],
            ]);
            $connection->insert('order_invoice', ['order_id' => $orderId, 'invoice_id' => (int) $connection->lastInsertId(), 'real_price' => $total]);

            return;
        }
        $connection->update('invoice', $data, ['id' => (int) $invoiceId]);
        $connection->update('order_invoice', ['real_price' => $total], ['order_id' => $orderId, 'invoice_id' => (int) $invoiceId]);
    }

    private function deleteOrder(int $orderId): void
    {
        $connection = $this->connection();
        $invoiceIds = $connection->fetchFirstColumn('SELECT invoice_id FROM order_invoice WHERE order_id = ?', [$orderId]);
        $connection->executeStatement('DELETE FROM order_invoice WHERE order_id = ?', [$orderId]);
        foreach ($invoiceIds as $invoiceId) {
            if ((int) $connection->fetchOne('SELECT COUNT(*) FROM order_invoice WHERE invoice_id = ?', [$invoiceId]) === 0) {
                $connection->executeStatement('DELETE FROM invoice WHERE id = ?', [$invoiceId]);
            }
        }
        $connection->executeStatement('DELETE FROM order_product WHERE order_id = ?', [$orderId]);
        $connection->executeStatement('DELETE FROM orders WHERE id = ?', [$orderId]);
    }

    /** @return array<string, int> month => order id */
    private function existingOrders(int $companyId): array
    {
        $orders = [];
        foreach ($this->connection()->fetchAllAssociative(
            "SELECT id, other_informations FROM orders WHERE client_id = ? AND order_type = 'purchase' AND app = ?",
            [$companyId, self::APP]
        ) as $row) {
            $info = json_decode((string) $row['other_informations'], true);
            $month = is_array($info) ? (string) ($info[self::KEY]['month'] ?? '') : '';
            if ($month === '' || isset($orders[$month])) {
                $this->deleteOrder((int) $row['id']);
                continue;
            }
            $orders[$month] = (int) $row['id'];
        }

        return $orders;
    }

    /** Ids of the supplier, statuses, category, payment type and user the estimated purchases use. */
    private function references(int $companyId): array
    {
        $connection = $this->connection();

        $supplier = $connection->fetchOne("SELECT id FROM people WHERE name = ? AND people_type = 'J' ORDER BY id LIMIT 1", [self::SUPPLIER_NAME]);
        if ($supplier === false) {
            $language = $connection->fetchOne("SELECT id FROM language WHERE language = 'pt-br' LIMIT 1");
            $connection->insert('people', ['name' => self::SUPPLIER_NAME, 'alias' => 'Custo estimado', 'people_type' => 'J', 'language_id' => $language ?: null, 'enable' => 1]);
            $supplier = $connection->lastInsertId();
        }

        $user = $connection->fetchOne(
            "SELECT u.id FROM users u INNER JOIN people_link pl ON pl.people_id = u.people_id
              WHERE pl.company_id = ? AND pl.link_type IN ('owner', 'manager') ORDER BY pl.link_type = 'owner' DESC, u.id LIMIT 1",
            [$companyId]
        ) ?: $connection->fetchOne('SELECT MIN(user_id) FROM orders WHERE provider_id = ?', [$companyId]);
        if (!$user) {
            throw new \RuntimeException('Nenhum usuário da empresa para registrar as compras estimadas.');
        }

        $paymentType = $connection->fetchOne('SELECT id FROM payment_type WHERE people_id = ? AND payment_type = ?', [$companyId, self::PAYMENT_TYPE_NAME]);
        if ($paymentType === false) {
            $connection->insert('payment_type', ['people_id' => $companyId, 'payment_type' => self::PAYMENT_TYPE_NAME, 'frequency' => 'single', 'installments' => 'single']);
            $paymentType = $connection->lastInsertId();
        }

        return [
            'supplier' => (int) $supplier,
            'user' => (int) $user,
            'payment_type' => (int) $paymentType,
            'order_status' => $this->status('order', '#9C27B0'),
            'invoice_status' => $this->status('invoice', '#9C27B0'),
            'order_product_status' => $this->orderProductStatus(),
            'category' => $this->category($companyId),
        ];
    }

    private function status(string $context, string $color): int
    {
        $connection = $this->connection();
        $id = $connection->fetchOne('SELECT id FROM status WHERE status = ? AND real_status = ? AND context = ?', [self::STATUS_LABEL, 'closed', $context]);
        if ($id !== false) {
            return (int) $id;
        }
        $connection->insert('status', ['status' => self::STATUS_LABEL, 'real_status' => 'closed', 'context' => $context, 'color' => $color, 'visibility' => 'public', 'notify' => 0, 'system' => 1]);

        return (int) $connection->lastInsertId();
    }

    private function orderProductStatus(): int
    {
        $connection = $this->connection();
        $id = $connection->fetchOne("SELECT id FROM status WHERE context = 'order_product' AND real_status = 'closed' ORDER BY id LIMIT 1")
            ?: $connection->fetchOne("SELECT id FROM status WHERE context = 'order_product' ORDER BY id LIMIT 1");
        if ($id !== false && $id !== null) {
            return (int) $id;
        }
        $connection->insert('status', ['status' => 'open', 'real_status' => 'open', 'context' => 'order_product', 'color' => '#2196F3', 'visibility' => 'public', 'notify' => 0, 'system' => 1]);

        return (int) $connection->lastInsertId();
    }

    private function category(int $companyId): int
    {
        $connection = $this->connection();
        $parent = $connection->fetchOne("SELECT id FROM category WHERE company_id = ? AND context = 'payer' AND name = ? AND parent_id IS NULL", [$companyId, self::CATEGORY_PARENT]);
        if ($parent === false) {
            $connection->insert('category', ['company_id' => $companyId, 'context' => 'payer', 'name' => self::CATEGORY_PARENT, 'color' => '#7C3AED', 'icon' => 'package-variant']);
            $parent = $connection->lastInsertId();
        }
        $id = $connection->fetchOne("SELECT id FROM category WHERE company_id = ? AND context = 'payer' AND name = ?", [$companyId, self::CATEGORY_NAME]);
        if ($id === false) {
            $connection->insert('category', ['company_id' => $companyId, 'context' => 'payer', 'name' => self::CATEGORY_NAME, 'parent_id' => (int) $parent, 'color' => '#7C3AED', 'icon' => 'package-variant']);
            $id = $connection->lastInsertId();
        }

        return (int) $id;
    }

    /**
     * Settings and the applied real costs live in the company config "estimated-purchase" (its own row, so no other
     * writer of people.other_informations can overwrite them).
     */
    private function settings(int $companyId): array
    {
        $raw = $this->connection()->fetchOne('SELECT config_value FROM config WHERE people_id = ? AND config_key = ?', [$companyId, self::CONFIG_KEY]);
        $settings = self::decode($raw);

        return is_array($settings) ? $settings : [];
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

    private static function decode(mixed $raw): array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }

        return is_array($decoded) ? $decoded : [];
    }

    private static function formatMoney(float $value): string
    {
        return number_format($value, 2, ',', '');
    }

    private function connection(): Connection
    {
        return $this->manager->getConnection();
    }
}
