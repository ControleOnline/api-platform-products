<?php

namespace ControleOnline\Service\AutoManage;

/**
 * Pure formulas of the stock/price auto management (api-platform-products#27). No database access, so
 * every rule is unit tested. Quantities are whole units.
 *
 * Stock (own warehouse):
 *   daily demand   = units sold in the reference window / window days (all channels, canceled excluded)
 *   minimum        = ceil(daily × (supplier lead time + safety days))
 *   maximum        = minimum + ceil(daily × purchase cycle days)
 * Full (marketplace warehouse, e.g. Mercado Livre): never counted as own stock. The next shipment to the
 * Full leaves the own warehouse, so it is added to the purchase need:
 *   full commitment = min(floor(channel suggestion × limit%), product cap)   (rule of api-platform-integration#144)
 * Purchase need, (s,S) policy:
 *   position = available + transit − reserved + max(purchases counter, open purchase orders)
 *   if position − full commitment < minimum → buy (maximum + full commitment − position), else 0
 * Price, per stock/channel (fees and taxes are a share of the sale price):
 *   minimum price  = cost × (1 + min markup) / (1 − fee − tax)
 *   maximum price  = max(cost × (1 + target markup) / (1 − fee − tax), highest unit price sold, current price)
 */
final class AutoManageCalculator
{
    public static function dailyDemand(float $unitsSold, int $windowDays): float
    {
        if ($windowDays <= 0 || $unitsSold <= 0) {
            return 0.0;
        }

        return $unitsSold / $windowDays;
    }

    /** @return array{minimum: int, maximum: int} */
    public static function stockRange(float $dailyDemand, float $leadTimeDays, float $safetyDays, float $cycleDays): array
    {
        if ($dailyDemand <= 0) {
            return ['minimum' => 0, 'maximum' => 0];
        }

        $minimum = (int) ceil(round($dailyDemand * max(0, $leadTimeDays + $safetyDays), 6));
        $maximum = $minimum + (int) ceil(round($dailyDemand * max(0, $cycleDays), 6));

        return ['minimum' => $minimum, 'maximum' => max($minimum, $maximum)];
    }

    public static function fullCommitment(?float $suggestion, float $limitPct, ?float $cap): int
    {
        if ($suggestion === null || $suggestion <= 0 || $limitPct <= 0) {
            return 0;
        }

        $quantity = (int) floor(round($suggestion * min(100, $limitPct) / 100, 6));
        if ($cap !== null && $cap >= 0) {
            $quantity = min($quantity, (int) floor($cap));
        }

        return max(0, $quantity);
    }

    public static function stockPosition(float $available, float $transit, float $reserved, float $purchasesCounter, float $openPurchases): float
    {
        return $available + $transit - $reserved + max($purchasesCounter, $openPurchases);
    }

    public static function purchaseNeed(float $position, int $minimum, int $maximum, int $fullCommitment): int
    {
        if ($minimum <= 0 && $fullCommitment <= 0) {
            return 0;
        }

        if ($position - $fullCommitment >= $minimum) {
            return 0;
        }

        $target = max($maximum, $minimum) + $fullCommitment;

        return max(0, (int) ceil(round($target - $position, 6)));
    }

    /** @return array{minimum: ?float, maximum: ?float} */
    public static function priceRange(?float $cost, float $minMarkupPct, float $targetMarkupPct, float $feePct, float $taxPct, float $highestSoldPrice = 0, float $currentPrice = 0, float $fixedFee = 0): array
    {
        $share = 1 - (max(0, $feePct) + max(0, $taxPct)) / 100;
        if ($cost === null || $cost <= 0 || $share <= 0.05) {
            return ['minimum' => null, 'maximum' => null];
        }
        // $fixedFee: per-unit fees that do not grow with the price (fixed fee, shipping paid by the seller), #48.
        $fixedFee = max(0, $fixedFee);

        $minimum = round(($cost * (1 + max(0, $minMarkupPct) / 100) + $fixedFee) / $share, 2);
        $maximum = round(($cost * (1 + max($minMarkupPct, $targetMarkupPct) / 100) + $fixedFee) / $share, 2);
        $maximum = max($maximum, round($highestSoldPrice, 2), round($currentPrice, 2), $minimum);

        return ['minimum' => $minimum, 'maximum' => $maximum];
    }

    /**
     * Price floor (#48): while the cost is only an estimate, the minimum never goes below the price of the floor
     * snapshot (the price of the day the automation was turned on); the maximum stays >= the minimum.
     *
     * @param array{minimum: ?float, maximum: ?float} $range
     * @return array{minimum: ?float, maximum: ?float}
     */
    public static function applyPriceFloor(array $range, ?float $floor): array
    {
        if ($floor === null || $floor <= 0 || $range['minimum'] === null) {
            return $range;
        }
        $minimum = max((float) $range['minimum'], round($floor, 2));

        return ['minimum' => $minimum, 'maximum' => max((float) ($range['maximum'] ?? 0), $minimum)];
    }

    /**
     * Effective fee rate (% of the sale price) from the imported finance: fees of each order are split among its
     * items by revenue share. Null without revenue.
     */
    public static function effectiveFeePct(float $fees, float $revenue): ?float
    {
        if ($revenue <= 0) {
            return null;
        }

        return round(max(0, $fees) / $revenue * 100, 2);
    }

    /** Net margin on the price after fees and taxes: (price × (1 − fee − tax) − cost) / price × 100. */
    public static function netMarginPct(?float $price, ?float $cost, float $feePct, float $taxPct, float $fixedFee = 0): ?float
    {
        if ($price === null || $price <= 0 || $cost === null || $cost <= 0) {
            return null;
        }

        return round(($price * (1 - (max(0, $feePct) + max(0, $taxPct)) / 100) - max(0, $fixedFee) - $cost) / $price * 100, 1);
    }

    /**
     * Splits the fees paid per unit into a share of the price (the commission, $commissionPct) and a fixed amount
     * per unit (fixed fee, shipping paid by the seller), so a higher price does not inflate the fixed part (#48).
     *
     * @return array{pct: float, fixed: float}
     */
    public static function splitFees(float $feesPerUnit, float $averagePrice, float $commissionPct): array
    {
        if ($averagePrice <= 0 || $feesPerUnit <= 0) {
            return ['pct' => 0.0, 'fixed' => 0.0];
        }
        $commission = $averagePrice * max(0, $commissionPct) / 100;
        if ($feesPerUnit <= $commission) {
            return ['pct' => round($feesPerUnit / $averagePrice * 100, 2), 'fixed' => 0.0];
        }

        return ['pct' => round(max(0, $commissionPct), 2), 'fixed' => round($feesPerUnit - $commission, 2)];
    }

    /**
     * Fees of a product from the listing fees downloaded from Mercado Livre (integration#251): for each listing,
     * pct = percentage_fee and fixed = fixed_fee + seller shipping (own Flex delivery cost only for Flex listings,
     * empty = 0; Full/drop-off with Flex as a second channel uses the listing shipping_cost, #71). With several listings the most expensive one (fees at its own price) wins, so the price never
     * undercharges. Null without listings.
     *
     * @param list<array<string, mixed>>|null $listings
     * @return array{pct: float, fixed: float}|null
     */
    public static function listingFees(?array $listings, ?float $flexPerDelivery): ?array
    {
        $best = null;
        foreach ($listings ?? [] as $listing) {
            if (!is_array($listing) || !is_numeric($listing['percentage_fee'] ?? null)) {
                continue;
            }
            $pct = max(0, (float) $listing['percentage_fee']);
            // Own Flex delivery cost only for a Flex listing (self_service, or Flex without logistic type). A Full or
            // drop-off listing with Flex as a second channel (self_service_in) keeps the shipping observed on the
            // listing, like the fees screen (MercadoLivreFeesService) does (#71).
            $logistic = (string) ($listing['logistic_type'] ?? '');
            $isFlex = $logistic === 'self_service' || ($logistic === '' && (bool) ($listing['flex'] ?? false));
            $shipping = $isFlex ? (float) ($flexPerDelivery ?? 0) : max(0, (float) ($listing['shipping_cost'] ?? 0));
            $fixed = max(0, (float) ($listing['fixed_fee'] ?? 0)) + $shipping;
            $price = max(0, (float) ($listing['price'] ?? 0));
            $total = $price * $pct / 100 + $fixed;
            if ($best === null || $total > $best['total']) {
                $best = ['pct' => round($pct, 2), 'fixed' => round($fixed, 2), 'total' => $total];
            }
        }

        return $best === null ? null : ['pct' => $best['pct'], 'fixed' => $best['fixed']];
    }

    public static function marginPct(?float $price, ?float $cost): ?float
    {
        if ($price === null || $price <= 0 || $cost === null || $cost <= 0) {
            return null;
        }

        return round(($price - $cost) / $price * 100, 1);
    }

    /**
     * Profit ranking of the purchase suggestion: real revenue of the period minus the cost of what was sold.
     */
    public static function periodProfit(float $revenue, float $unitsSold, ?float $unitCost): float
    {
        if ($unitCost === null || $unitCost <= 0) {
            return round($revenue, 2);
        }

        return round($revenue - $unitsSold * $unitCost, 2);
    }

    /**
     * Sorts suggestion rows by total profit (desc), then units sold, and groups them by supplier; groups are
     * ordered by their summed profit. Rows without supplier fall in a "no supplier" group.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{supplier_id: ?int, supplier_name: string, total_profit: float, rows: list<array<string, mixed>>}>
     */
    public static function groupBySupplier(array $rows): array
    {
        usort($rows, static function (array $a, array $b): int {
            return [(float) ($b['total_profit'] ?? 0), (float) ($b['sold_quantity'] ?? 0), (string) ($a['product_name'] ?? '')]
                <=> [(float) ($a['total_profit'] ?? 0), (float) ($a['sold_quantity'] ?? 0), (string) ($b['product_name'] ?? '')];
        });

        $groups = [];
        foreach ($rows as $row) {
            $key = isset($row['supplier_id']) && $row['supplier_id'] ? (string) $row['supplier_id'] : '0';
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'supplier_id' => $key === '0' ? null : (int) $key,
                    'supplier_name' => $key === '0' ? 'Sem fornecedor' : (string) ($row['supplier_name'] ?? ''),
                    'total_profit' => 0.0,
                    'rows' => [],
                ];
            }
            $groups[$key]['total_profit'] = round($groups[$key]['total_profit'] + (float) ($row['total_profit'] ?? 0), 2);
            $groups[$key]['rows'][] = $row;
        }

        $groups = array_values($groups);
        usort($groups, static fn(array $a, array $b): int => $b['total_profit'] <=> $a['total_profit']);

        return $groups;
    }

    /**
     * Period of the purchase suggestion: week = last 7 days, month = last 30 days, custom = [from, to].
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: string}
     */
    public static function resolvePeriod(?string $period, ?string $from, ?string $to, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $end = $now->setTime(23, 59, 59);
        $period = strtolower(trim((string) $period));

        if ($period === 'custom') {
            $start = self::parseDate($from);
            $finish = self::parseDate($to);
            if ($start && $finish) {
                if ($start > $finish) {
                    [$start, $finish] = [$finish, $start];
                }

                return [$start->setTime(0, 0, 0), $finish->setTime(23, 59, 59), 'custom'];
            }
            $period = 'month';
        }

        if ($period === 'week') {
            return [$end->modify('-6 days')->setTime(0, 0, 0), $end, 'week'];
        }

        return [$end->modify('-29 days')->setTime(0, 0, 0), $end, 'month'];
    }

    private static function parseDate(?string $value): ?\DateTimeImmutable
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));

        return $date ?: null;
    }

    /** Supplier stock (dropshipping): neither own stock nor Full (api-platform-integration#533). */
    public static function isDropshippingInventory(?string $type): bool
    {
        return strtolower(trim((string) $type)) === 'dropshipping';
    }

    public static function isFulfillmentInventory(?string $type, ?string $name): bool
    {
        if (strtolower(trim((string) $type)) === 'fulfillment') {
            return true;
        }

        return preg_match('/(^|[^a-z])full([^a-z]|$)/i', (string) $name) === 1;
    }
}
