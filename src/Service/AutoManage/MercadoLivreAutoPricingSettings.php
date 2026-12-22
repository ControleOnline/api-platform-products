<?php

namespace ControleOnline\Service\AutoManage;

/**
 * Settings of the Mercado Livre automatic pricing (api-platform-products#72), the server side of the screen of
 * ui-products#57. Company defaults live in the company config `mercado-livre-auto-pricing` (JSON); per product
 * overrides in `mercado-livre-auto-pricing-overrides` as {productId: deep partial}. A product field without
 * override inherits the company value, and a company field without value inherits DEFAULTS (the values of the
 * manual emergency of 2026-12-20). Keys unknown to DEFAULTS are dropped, like the screen does.
 */
final class MercadoLivreAutoPricingSettings
{
    public const CONFIG_KEY = 'mercado-livre-auto-pricing';
    public const OVERRIDES_KEY = 'mercado-livre-auto-pricing-overrides';

    public const DEFAULTS = [
        'enabled' => true,
        'strategy' => 'match',
        'profitAbovePct' => 5,
        'outsideCatalog' => ['enabled' => true, 'abovePct' => 10, 'neverLower' => true],
        'minMarginPct' => 0,
        'promotions' => [
            'pilot' => true, 'targetCoveragePct' => 100, 'preferExisting' => true, 'acceptCofunded' => true,
            'manualAsException' => true, 'renewBeforeDays' => 2, 'maxSimultaneous' => 5, 'minDiscountPct' => 5,
            'maxDiscountPct' => 30, 'displayedDiscountPct' => 10, 'raiseListPrice' => true, 'raiseListPriceMaxPct' => 15,
        ],
        'fullBurn' => [
            'enabled' => true,
            'ceilingBelowCostPct' => 5,
            'dailyStepPct' => 1,
            'bands' => [
                'band1' => ['fromMonths' => 0, 'toMonths' => 2, 'discountPct' => 5, 'daily' => false],
                'band2' => ['fromMonths' => 2, 'toMonths' => 4, 'discountPct' => 10, 'daily' => false],
                'band3' => ['fromMonths' => 4, 'toMonths' => 6, 'discountPct' => 15, 'daily' => true],
            ],
        ],
        'ads' => [
            'enabled' => false, 'startBand' => 'band2', 'monthlyCap' => 0,
            'bands' => ['band2' => ['level' => 'medium', 'dailyBudget' => 0], 'band3' => ['level' => 'high', 'dailyBudget' => 0]],
        ],
        'competition' => ['alertEnabled' => true, 'autoAdjust' => true],
    ];

    public const STRATEGIES = ['win', 'match', 'profit'];

    /**
     * Effective settings of one product: DEFAULTS < company < product override.
     *
     * @param mixed $companyValue raw config value (JSON string or array) of CONFIG_KEY
     * @param mixed $overridesValue raw config value (JSON string or array) of OVERRIDES_KEY
     * @return array<string, mixed>
     */
    public static function resolve(mixed $companyValue, mixed $overridesValue, int|string|null $productId): array
    {
        $company = self::merge(self::DEFAULTS, self::decode($companyValue));
        $override = $productId !== null ? (self::decode($overridesValue)[(string) $productId] ?? []) : [];

        $effective = self::merge($company, is_array($override) ? $override : []);
        if (!in_array($effective['strategy'], self::STRATEGIES, true)) {
            $effective['strategy'] = self::DEFAULTS['strategy'];
        }

        return $effective;
    }

    /** True when the field has its own value in the product override (shown as "Personalizado"). */
    public static function isOverridden(mixed $overridesValue, int|string $productId, string $path): bool
    {
        $node = self::decode($overridesValue)[(string) $productId] ?? null;
        foreach (explode('.', $path) as $key) {
            if (!is_array($node) || !array_key_exists($key, $node)) {
                return false;
            }
            $node = $node[$key];
        }

        return $node !== null;
    }

    /** @return array<string, mixed> */
    private static function decode(mixed $value): array
    {
        if (is_string($value) && trim($value) !== '') {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : [];
    }

    /**
     * Deep merge where the patch wins; only keys known by the base are kept, so stale keys never leak in.
     * A patch value null/'' keeps the base, and a value of the wrong kind (array for a scalar and vice versa) too.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $patch): array
    {
        $result = [];
        foreach ($base as $key => $default) {
            $next = $patch[$key] ?? null;
            if (is_array($default)) {
                $result[$key] = self::merge($default, is_array($next) ? $next : []);
                continue;
            }
            $result[$key] = $next === null || $next === '' || is_array($next) ? $default : self::coerce($default, $next);
        }

        return $result;
    }

    private static function coerce(mixed $default, mixed $value): mixed
    {
        if (is_bool($default)) {
            if (is_bool($value)) {
                return $value;
            }

            return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on', 'sim'], true);
        }
        if (is_int($default) || is_float($default)) {
            $number = is_numeric($value) ? (float) $value : (is_numeric(str_replace(',', '.', (string) $value)) ? (float) str_replace(',', '.', (string) $value) : null);

            return $number === null ? $default : (floor($number) === $number && is_int($default) ? (int) $number : $number);
        }

        return is_string($value) ? $value : $default;
    }
}
