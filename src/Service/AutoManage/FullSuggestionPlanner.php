<?php

namespace ControleOnline\Service\AutoManage;

use ControleOnline\Service\AutoManage\AutoManageCalculator as Calc;

/**
 * Pure rules of the Full (marketplace warehouse) of the auto management (api-platform-products#84). No database
 * access, so every rule is unit tested.
 *
 * - fullRange(): minimum/maximum of a Full stock, same formula as the own stock but over the sales shipped from that
 *   Full warehouse (out_inventory); the per-product cap (restock_max_quantity) still limits it.
 * - build(): screen "Sugestão do Full". Per product with a Full stock: the Mercado Livre replenishment suggestion,
 *   the share the company allows (restock_limit_pct, default fullRestockPct, and the per-product cap), the Full stock
 *   and minimum/maximum and the own stock that can supply it. The own available stock is consumed across the Full
 *   stocks of the same product (largest commitment first), so the sum of "to_send" never goes beyond it.
 */
final class FullSuggestionPlanner
{
    /** @return array{units_sold: float, daily_demand: float, range: array{minimum: int, maximum: int}} */
    public static function fullRange(float $unitsSold, int $referenceDays, float $leadTimeDays, float $safetyDays, float $cycleDays, ?int $cap): array
    {
        $daily = Calc::dailyDemand($unitsSold, $referenceDays);
        $range = Calc::stockRange($daily, $leadTimeDays, $safetyDays, $cycleDays);
        if ($cap !== null && $cap > 0) {
            $range = ['minimum' => min($range['minimum'], $cap), 'maximum' => min($range['maximum'], $cap)];
        }

        return ['units_sold' => $unitsSold, 'daily_demand' => $daily, 'range' => $range];
    }

    /** Own available stock that can supply the Full: every non-Full, non-damaged stock row of the product. */
    public static function ownAvailable(array $rows): float
    {
        $own = 0.0;
        foreach ($rows as $row) {
            if (empty($row['is_fulfillment']) && ($row['inventory_type'] ?? '') !== 'damaged') {
                $own += (float) ($row['available'] ?? 0);
            }
        }

        return max(0.0, $own);
    }

    /**
     * @param list<array<string, mixed>> $analysis products as built by ProductAutoManageService::analyze()
     * @return array{items: list<array<string, mixed>>, totals: array<string, mixed>, settings: array<string, mixed>}
     */
    public static function build(array $analysis, float $defaultLimitPct, int $referenceDays, bool $onlyToSend = true): array
    {
        $items = [];
        foreach ($analysis as $product) {
            $ownAvailable = self::ownAvailable($product['rows']);
            $remaining = floor($ownAvailable);
            $fullRows = [];
            foreach ($product['rows'] as $row) {
                if (empty($row['is_fulfillment'])) {
                    continue;
                }
                $limit = $row['restock_limit_pct'] !== null ? (float) $row['restock_limit_pct'] : $defaultLimitPct;
                $cap = $row['restock_max_quantity'] !== null ? (int) $row['restock_max_quantity'] : null;
                $suggestion = $row['restock_suggestion'] !== null ? (float) $row['restock_suggestion'] : null;
                $fullRows[] = [$row, $limit, $cap, $suggestion, Calc::fullCommitment($suggestion, $limit, $cap !== null ? (float) $cap : null)];
            }
            // Largest commitment takes the own stock first; stable for ties.
            usort($fullRows, static fn(array $a, array $b): int => $b[4] <=> $a[4]);

            foreach ($fullRows as [$row, $limit, $cap, $suggestion, $commitment]) {
                $toSend = (int) max(0, min($commitment, $remaining));
                $remaining -= $toSend;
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
            'settings' => ['full_restock_pct' => $defaultLimitPct, 'reference_days' => $referenceDays],
        ];
    }

    /**
     * Columns to write on a Full stock row when its auto managed range differs (routine/recalculate).
     *
     * @return array{set: list<string>, params: array<string, int>, changed: bool}|null null = not a managed Full row
     */
    public static function rangeWrite(array $row, bool $isOwnPrimary): ?array
    {
        if ($isOwnPrimary || empty($row['is_fulfillment']) || !isset($row['full_range']) || (int) ($row['auto_manage_stock'] ?? 0) !== 1) {
            return null;
        }

        return [
            'set' => ['minimum = :minimum', 'maximum = :maximum'],
            'params' => ['minimum' => $row['full_range']['minimum'], 'maximum' => $row['full_range']['maximum']],
            'changed' => (int) $row['minimum'] !== $row['full_range']['minimum'] || (int) $row['maximum'] !== $row['full_range']['maximum'],
        ];
    }
}
