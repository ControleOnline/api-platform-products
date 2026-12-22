<?php

namespace ControleOnline\Service\AutoManage;

/**
 * Decides the target MINIMUM price of one Mercado Livre listing (api-platform-products#72). Pure: no database, no
 * HTTP, so every rule is unit tested. Everything works with the minimum price of the Mercado Livre price automation,
 * never a fixed sale price (the owner's rule of 2026-12-20): Mercado Livre may sell above the minimum.
 *
 * Order of the rules (first that applies wins, the reason is always returned):
 *  1. automatic pricing off for the product                       -> none "disabled"
 *  2. Full burn (listing in Full, age proven, burn on)            -> reference price minus the accumulated band discount,
 *     never below the burn ceiling (total cost - ceiling %, only with a PROVEN cost; otherwise the known minimum)
 *  3. listing outside the catalog                                 -> raise only: minimum + outsideCatalog.abovePct, never lower
 *  4. catalog listing without competition data                    -> none "no_competition_data" (never touches the price)
 *  5. catalog strategy: win (just below the price to win) | match (price to win, default) | profit (price to win + profitAbovePct)
 *  Every target is raised to the floor (cost + minimum margin, or the configured minimum when the cost is unknown);
 *  a target below the floor is never used: the result says "floor_blocked". No floor known = no change.
 * With competition.autoAdjust off the decision is only a suggestion (mode "suggest"), never applied.
 */
final class MercadoLivreAutoPricingPolicy
{
    /** Smallest step below the price to win for the strategy "win". */
    public const WIN_STEP = 0.01;
    /** Changes smaller than this are noise: nothing is sent. */
    public const MIN_CHANGE = 0.01;
    private const MONTH_DAYS = 30;

    /**
     * @param array<string, mixed> $settings effective settings (MercadoLivreAutoPricingSettings::resolve)
     * @param array{
     *   catalog: bool,
     *   current_price: ?float,
     *   current_minimum: ?float,
     *   competition: ?array{status?: ?string, price_to_win?: ?float, best_competitor_price?: ?float},
     *   total_cost: ?float,
     *   cost_proven: bool,
     *   in_full: bool,
     *   full_age_days: ?float,
     * } $facts
     * @return array<string, mixed>
     */
    public static function decide(array $settings, array $facts): array
    {
        $current = self::money($facts['current_minimum'] ?? null);
        $price = self::money($facts['current_price'] ?? null);
        $base = ['action' => 'none', 'mode' => 'apply', 'rule' => null, 'reason' => null, 'target_minimum' => null, 'current_minimum' => $current];

        if (empty($settings['enabled'])) {
            return ['reason' => 'disabled'] + $base;
        }
        $mode = !empty($settings['competition']['autoAdjust']) ? 'apply' : 'suggest';
        $base['mode'] = $mode;

        $floorInfo = self::floor($settings, $facts, $current);
        $base['floor'] = $floorInfo['floor'];
        $base['floor_source'] = $floorInfo['source'];

        $burn = self::burn($settings, $facts, $price, $floorInfo);
        if ($burn !== null) {
            return self::finish($base, 'full_burn', $burn['target'], $burn['floor'], $current) + ['band' => $burn['band'], 'cadence' => $burn['cadence']];
        }

        if (empty($facts['catalog'])) {
            return self::outsideCatalog($settings, $base, $current, $floorInfo['floor']);
        }

        $competition = is_array($facts['competition'] ?? null) ? $facts['competition'] : [];
        $status = (string) ($competition['status'] ?? '');
        $toWin = self::money($competition['price_to_win'] ?? null);
        if (!in_array($status, ['winning', 'competing', 'sharing_first_place'], true) || $toWin === null) {
            return ['reason' => 'no_competition_data'] + $base;
        }
        $base['competition'] = ['status' => $status, 'price_to_win' => $toWin, 'best_competitor_price' => self::money($competition['best_competitor_price'] ?? null)];

        $strategy = (string) ($settings['strategy'] ?? 'match');
        $base['strategy'] = $strategy;
        if ($strategy === 'profit') {
            $target = round($toWin * (1 + max(0.0, (float) ($settings['profitAbovePct'] ?? 0)) / 100), 2);

            return self::finish($base, 'catalog_profit', $target, $floorInfo['floor'], $current);
        }
        if ($status === 'winning' || ($status === 'sharing_first_place' && $strategy === 'match')) {
            return ['reason' => $status === 'winning' ? 'already_winning' : 'already_matching'] + $base;
        }
        $target = $strategy === 'win' ? round($toWin - self::WIN_STEP, 2) : $toWin;

        return self::finish($base, $strategy === 'win' ? 'catalog_win' : 'catalog_match', $target, $floorInfo['floor'], $current);
    }

    /**
     * Age band of a product in Full; without a proven age no band is invented (null).
     *
     * @param array<string, mixed> $fullBurn
     * @return array<string, mixed>|null
     */
    public static function band(array $fullBurn, ?float $ageDays): ?array
    {
        if ($ageDays === null || $ageDays < 0) {
            return null;
        }
        $months = $ageDays / self::MONTH_DAYS;
        $bands = (array) ($fullBurn['bands'] ?? []);
        foreach (['band1', 'band2', 'band3'] as $key) {
            if (isset($bands[$key]) && $months >= (float) $bands[$key]['fromMonths'] && $months < (float) $bands[$key]['toMonths']) {
                return ['key' => $key] + $bands[$key];
            }
        }
        // Past the last band: stays in the last (critical) band.
        $last = $bands['band3'] ?? null;

        return $last !== null && $months >= (float) $last['fromMonths'] ? ['key' => 'band3'] + $last : null;
    }

    /**
     * Lowest minimum allowed: total cost raised by the minimum margin (proven or estimated cost alike, it is the
     * normal floor); without a cost, the minimum already configured.
     *
     * @return array{floor: ?float, source: string}
     */
    private static function floor(array $settings, array $facts, ?float $currentMinimum): array
    {
        $cost = self::money($facts['total_cost'] ?? null);
        if ($cost !== null) {
            return ['floor' => round($cost * (1 + max(0.0, (float) ($settings['minMarginPct'] ?? 0)) / 100), 2), 'source' => 'cost_margin'];
        }

        return $currentMinimum !== null ? ['floor' => $currentMinimum, 'source' => 'current_minimum'] : ['floor' => null, 'source' => 'unknown'];
    }

    /**
     * @param array{floor: ?float, source: string} $floorInfo
     * @return array{target: float, floor: ?float, band: string, cadence: string}|null
     */
    private static function burn(array $settings, array $facts, ?float $price, array $floorInfo): ?array
    {
        $burn = (array) ($settings['fullBurn'] ?? []);
        if (empty($burn['enabled']) || empty($facts['in_full']) || $price === null) {
            return null;
        }
        $age = is_numeric($facts['full_age_days'] ?? null) ? (float) $facts['full_age_days'] : null;
        $band = self::band($burn, $age);
        if ($band === null) {
            return null; // age not proven: no step is invented, the normal rules apply
        }

        $cost = self::money($facts['total_cost'] ?? null);
        // The burn may go below the margin floor, down to total cost - ceiling %, but only with a PROVEN total cost.
        $burnFloor = !empty($facts['cost_proven']) && $cost !== null
            ? round($cost * (1 - max(0.0, (float) ($burn['ceilingBelowCostPct'] ?? 0)) / 100), 2)
            : $floorInfo['floor'];
        $target = round($price * (1 - max(0.0, (float) $band['discountPct']) / 100), 2);

        return ['target' => $target, 'floor' => $burnFloor, 'band' => $band['key'], 'cadence' => !empty($band['daily']) ? 'daily' : 'band'];
    }

    /** @param array<string, mixed> $base */
    private static function outsideCatalog(array $settings, array $base, ?float $current, ?float $floor): array
    {
        $outside = (array) ($settings['outsideCatalog'] ?? []);
        if (empty($outside['enabled'])) {
            return ['reason' => 'outside_catalog_disabled'] + $base;
        }
        if ($current === null) {
            return ['reason' => 'no_minimum_reference'] + $base;
        }
        $target = round($current * (1 + max(0.0, (float) ($outside['abovePct'] ?? 0)) / 100), 2);
        // Never lowers: the target is at least the minimum that is already there (neverLower is the rule; the flag only documents it).
        $target = max($target, $current);

        return self::finish($base, 'outside_catalog', $target, $floor, $current, true);
    }

    /**
     * Applies the floor and decides whether anything changes.
     *
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private static function finish(array $base, string $rule, float $target, ?float $floor, ?float $current, bool $raiseOnly = false): array
    {
        $result = ['rule' => $rule] + $base;
        if ($floor === null) {
            return ['reason' => 'floor_unknown', 'action' => 'none'] + $result;
        }
        $result['floor'] = $floor;
        if ($target < $floor) {
            $target = $floor;
            $result['floor_blocked'] = true;
        }
        $target = round($target, 2);
        $result['target_minimum'] = $target;

        if ($raiseOnly && $current !== null && $target < $current) {
            return ['reason' => 'would_lower', 'action' => 'none', 'target_minimum' => $current] + $result;
        }
        if ($current !== null && abs($target - $current) < self::MIN_CHANGE) {
            return ['reason' => !empty($result['floor_blocked']) ? 'floor_blocked' : 'unchanged', 'action' => 'none'] + $result;
        }

        return ['action' => 'set_minimum', 'reason' => !empty($result['floor_blocked']) ? 'floor_blocked' : $rule] + $result;
    }

    /**
     * Registry line of an applied or suggested change: why, against whom, previous and new minimum.
     *
     * @param array<string, mixed> $decision
     * @return array<string, mixed>
     */
    public static function record(array $decision, string $itemId, \DateTimeInterface $at): array
    {
        return [
            'item_id' => $itemId,
            'at' => $at->format('c'),
            'mode' => $decision['mode'] ?? 'apply',
            'action' => $decision['action'] ?? 'none',
            'rule' => $decision['rule'] ?? null,
            'reason' => $decision['reason'] ?? null,
            'strategy' => $decision['strategy'] ?? null,
            'band' => $decision['band'] ?? null,
            'competition' => $decision['competition'] ?? null,
            'previous_minimum' => $decision['current_minimum'] ?? null,
            'new_minimum' => $decision['target_minimum'] ?? null,
            'floor' => $decision['floor'] ?? null,
            'floor_blocked' => !empty($decision['floor_blocked']),
        ];
    }

    private static function money(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value > 0 ? round((float) $value, 2) : null;
    }
}
