<?php

namespace ControleOnline\Service\AutoManage;

/**
 * Pure rules of the estimated product cost (api-platform-products#48). No database access.
 *
 * Priority of the cost of a product:
 *   1. supplier cost (product_people.cost_price > 0)            → the product cost is not used (an old estimate is cleared)
 *   2. real cost from the CSV of real costs                       → stored as the product cost, real
 *   3. product cost already stored as real (cost_estimated = 0)   → never touched
 *   4. otherwise: estimate = ratio × current sale price           → stored flagged as estimated
 * Sale price: the price floor snapshot when there is one (so an automatic price raise never feeds back into the
 * estimate), else the lowest active Mercado Livre listing price, else the product price.
 */
final class CostEstimatePlanner
{
    public const SOURCE_ML = 'estimated_ml_listing';
    public const SOURCE_PRICE = 'estimated_product_price';
    public const SOURCE_FLOOR = 'estimated_price_floor';
    public const SOURCE_REAL_CSV = 'real_csv';

    public const ACTION_KEEP = 'keep';
    public const ACTION_SET = 'set';
    public const ACTION_CLEAR = 'clear';

    /** Valid ratio: (0, 1]. Accepts 0.5, "0,5" or a percentage (50). Null when invalid. */
    public static function normalizeRatio(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        $number = (float) str_replace(',', '.', (string) $value);
        if ($number > 1 && $number <= 100) {
            $number /= 100;
        }

        return $number > 0 && $number <= 1 ? round($number, 4) : null;
    }

    /** @return array{0: ?float, 1: ?string} sale price and its source */
    public static function salePrice(?float $mlListingPrice, ?float $productPrice, ?float $priceFloor = null): array
    {
        if ($priceFloor !== null && $priceFloor > 0) {
            return [round($priceFloor, 2), self::SOURCE_FLOOR];
        }
        if ($mlListingPrice !== null && $mlListingPrice > 0) {
            return [round($mlListingPrice, 2), self::SOURCE_ML];
        }
        if ($productPrice !== null && $productPrice > 0) {
            return [round($productPrice, 2), self::SOURCE_PRICE];
        }

        return [null, null];
    }

    /**
     * Decision for one product.
     *
     * @param array{cost_price: ?float, cost_estimated: bool, cost_source: ?string} $current
     * @return array{action: string, reason: string, cost: ?float, estimated: bool, source: ?string, sale_price: ?float}
     */
    public static function plan(
        array $current,
        bool $hasSupplierCost,
        ?float $realCsvCost,
        ?float $mlListingPrice,
        ?float $productPrice,
        float $ratio,
        bool $onlyMissing = false,
        ?float $priceFloor = null,
    ): array {
        $currentCost = $current['cost_price'] !== null ? round((float) $current['cost_price'], 4) : null;
        $currentEstimated = (bool) $current['cost_estimated'];
        $result = static fn (string $action, string $reason, ?float $cost = null, bool $estimated = false, ?string $source = null, ?float $sale = null): array => [
            'action' => $action,
            'reason' => $reason,
            'cost' => $cost,
            'estimated' => $estimated,
            'source' => $source,
            'sale_price' => $sale,
        ];

        if ($hasSupplierCost) {
            return $currentCost !== null && $currentEstimated
                ? $result(self::ACTION_CLEAR, 'supplier_cost')
                : $result(self::ACTION_KEEP, 'supplier_cost', $currentCost, $currentEstimated, $current['cost_source']);
        }

        if ($realCsvCost !== null && $realCsvCost > 0) {
            $cost = round($realCsvCost, 4);
            if ($currentCost === $cost && !$currentEstimated) {
                return $result(self::ACTION_KEEP, 'real_csv', $cost, false, $current['cost_source']);
            }

            return $result(self::ACTION_SET, 'real_csv', $cost, false, self::SOURCE_REAL_CSV);
        }

        if ($currentCost !== null && !$currentEstimated) {
            return $result(self::ACTION_KEEP, 'real_cost', $currentCost, false, $current['cost_source']);
        }

        if ($onlyMissing && $currentCost !== null) {
            return $result(self::ACTION_KEEP, 'already_estimated', $currentCost, true, $current['cost_source']);
        }

        [$sale, $source] = self::salePrice($mlListingPrice, $productPrice, $priceFloor);
        if ($sale === null) {
            return $result(self::ACTION_KEEP, 'no_sale_price', $currentCost, $currentEstimated, $current['cost_source']);
        }

        $cost = round($sale * $ratio, 2);
        if ($currentCost !== null && abs($currentCost - $cost) < 0.005 && $current['cost_source'] === $source) {
            return $result(self::ACTION_KEEP, 'unchanged', $currentCost, true, $source, $sale);
        }

        return $result(self::ACTION_SET, $currentCost === null ? 'missing' : 'price_changed', $cost, true, $source, $sale);
    }
}
