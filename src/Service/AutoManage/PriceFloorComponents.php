<?php

namespace ControleOnline\Service\AutoManage;

/**
 * Price floor of one stock/channel from audited components (api-platform-products#26, owner order 2027-01-01).
 * Pure: no database, so every rule is unit tested.
 *
 *   floor (minimum price) = (real cost + packaging) × (1 + profit margin %) + freight/fixed fees
 *                           ─────────────────────────────────────────────────────────────────
 *                                          1 − (channel fee % + tax %)
 *
 * Rules of the owner:
 *  - only the REAL cost counts (confirmed purchase invoice/order, supplier cost, real cost CSV). No estimated cost:
 *    without a real cost there is no floor and the product is flagged "needs_real_cost";
 *  - every percentage comes from an explicit configuration (company/product/channel). A missing one is never
 *    replaced by a number written in the code: the product is flagged "missing_config" with the keys to create;
 *  - every component is returned, so the stored range can be audited.
 */
final class PriceFloorComponents
{
    public const STATUS_OK = 'ok';
    public const STATUS_NEEDS_REAL_COST = 'needs_real_cost';
    public const STATUS_MISSING_CONFIG = 'missing_config';

    public const FORMULA = '((custo real + embalagem) × (1 + margem%) + frete/tarifa fixa) / (1 − (tarifa canal% + imposto%))';

    /**
     * @param array{
     *   cost: ?float, cost_source: ?string, packaging: float,
     *   fixed_fee: float, fee_pct: ?float, fee_source: ?string, tax_pct: ?float, extra_tax_pct?: float,
     *   min_margin_pct: ?float, target_margin_pct: ?float,
     *   highest_sold_price?: float, current_price?: float,
     * } $input null percentage = not configured
     * @param list<string> $missingConfig config keys that are missing for this stock/channel
     * @return array{status: string, minimum: ?float, maximum: ?float, missing_config: list<string>, components: array<string, mixed>}
     */
    public static function resolve(array $input, array $missingConfig = []): array
    {
        $cost = self::positive($input['cost'] ?? null);
        $costSource = self::realCostSource($input['cost_source'] ?? null) ? (string) $input['cost_source'] : null;
        $components = [
            'formula' => self::FORMULA,
            'cost' => $cost !== null ? round($cost, 4) : null,
            'cost_source' => $input['cost_source'] ?? null,
            'packaging' => round(max(0.0, (float) ($input['packaging'] ?? 0)), 2),
            'fixed_fee' => round(max(0.0, (float) ($input['fixed_fee'] ?? 0)), 2),
            'fee_pct' => self::pct($input['fee_pct'] ?? null),
            'fee_source' => $input['fee_source'] ?? null,
            'tax_pct' => self::pct($input['tax_pct'] ?? null),
            'extra_tax_pct' => round(max(0.0, (float) ($input['extra_tax_pct'] ?? 0)), 2),
            'min_margin_pct' => self::pct($input['min_margin_pct'] ?? null),
            'target_margin_pct' => self::pct($input['target_margin_pct'] ?? null),
        ];
        $result = ['status' => self::STATUS_OK, 'minimum' => null, 'maximum' => null, 'missing_config' => array_values(array_unique($missingConfig)), 'components' => $components];

        if ($cost === null || $costSource === null) {
            return ['status' => self::STATUS_NEEDS_REAL_COST] + $result;
        }
        // The caller names the missing config keys; without that list the missing component names are reported.
        if ($result['missing_config'] === []) {
            foreach (['fee_pct', 'tax_pct', 'min_margin_pct'] as $required) {
                if ($components[$required] === null) {
                    $result['missing_config'][] = $required;
                }
            }
        }
        if ($result['missing_config'] !== []) {
            $result['missing_config'] = array_values(array_unique($result['missing_config']));

            return ['status' => self::STATUS_MISSING_CONFIG] + $result;
        }

        $unitCost = $cost + $components['packaging'];
        $taxPct = $components['tax_pct'] + $components['extra_tax_pct'];
        // Without a target margin configured the maximum uses the minimum margin: no margin is invented.
        $targetMargin = $components['target_margin_pct'] ?? $components['min_margin_pct'];
        $range = AutoManageCalculator::priceRange(
            $unitCost,
            $components['min_margin_pct'],
            $targetMargin,
            $components['fee_pct'],
            $taxPct,
            (float) ($input['highest_sold_price'] ?? 0),
            (float) ($input['current_price'] ?? 0),
            $components['fixed_fee']
        );
        if ($range['minimum'] === null) {
            // Fees + taxes take (almost) the whole price: no floor can protect the margin.
            return ['status' => self::STATUS_MISSING_CONFIG, 'missing_config' => ['fee_pct+tax_pct < 95%']] + $result;
        }

        $share = 1 - ($components['fee_pct'] + $taxPct) / 100;
        $floor = (float) $range['minimum'];
        $result['components'] += [
            'unit_cost' => round($unitCost, 4),
            'margin_value' => round($unitCost * $components['min_margin_pct'] / 100, 2),
            'fee_value' => round($floor * $components['fee_pct'] / 100, 2),
            'tax_value' => round($floor * $taxPct / 100, 2),
            'net_share' => round($share, 4),
            'net_received' => round($floor * $share - $components['fixed_fee'], 2),
        ];

        return ['minimum' => $floor, 'maximum' => $range['maximum']] + $result;
    }

    /** Real cost = a known source that is not an estimate (the estimate no longer exists, owner 2027-01-01). */
    public static function realCostSource(?string $source): bool
    {
        $source = strtolower(trim((string) $source));

        return $source !== '' && !str_starts_with($source, 'estimated');
    }

    private static function positive(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }

    private static function pct(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value >= 0 ? round((float) $value, 4) : null;
    }
}
