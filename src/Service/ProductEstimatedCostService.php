<?php

namespace ControleOnline\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Real product costs sent in bulk (CSV sku;custo) and the cleanup of the legacy "estimated purchases"
 * (ControleOnline/api-platform-products#32).
 *
 * The monthly estimated purchases (orders app EstimatedPurchase and their "estimated" invoices) are no longer
 * created. purge() removes the ones generated before; while they exist, the stock and cost rules keep ignoring them.
 */
class ProductEstimatedCostService
{
    /** orders.app of the legacy estimated purchases. */
    public const APP = 'EstimatedPurchase';
    public const DEFAULT_PCT = 50.0;
    public const CONFIG_KEY = 'estimated-purchase';

    private const SALE_REAL_STATUSES = ['open', 'closed'];

    public function __construct(private readonly EntityManagerInterface $manager)
    {
    }

    /**
     * Applies real unit costs. $rows: list of [identifier, cost] where identifier is the product SKU, the product id,
     * the Mercado Livre listing id (MLB...) or the seller SKU of the listing.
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
        return [
            'matched' => count($matched),
            'unmatched' => $unmatched,
            'invalid' => $invalid,
            'products' => $matched,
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

    /** Removes every legacy estimated purchase and its invoice. */
    public function purge(int $companyId): int
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $orders = $connection->fetchFirstColumn(
                "SELECT id FROM orders WHERE client_id = ? AND order_type = 'purchase' AND app = ?",
                [$companyId, self::APP]
            );
            foreach ($orders as $orderId) {
                $this->deleteOrder((int) $orderId);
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
