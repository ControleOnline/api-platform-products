<?php

namespace ControleOnline\Service\AutoManage;

/**
 * Company-level parameters of the stock/price auto management (api-platform-products#27).
 * Every value has a default, so a company works without configuring anything; each one can be
 * overridden by a Config row of the company with the key in KEYS.
 */
final class AutoManageSettings
{
    public const KEYS = [
        'referenceDays' => 'auto-manage-stock-reference-days',
        'defaultLeadTimeDays' => 'auto-manage-stock-default-lead-time-days',
        'safetyDays' => 'auto-manage-stock-safety-days',
        'cycleDays' => 'auto-manage-stock-cycle-days',
        'fullRestockPct' => 'auto-manage-full-restock-pct',
        'minMarkupPct' => 'auto-manage-price-min-markup-pct',
        'targetMarkupPct' => 'auto-manage-price-target-markup-pct',
        'feePct' => 'auto-manage-price-fee-pct',
        'mercadoLivreFeePct' => 'auto-manage-price-fee-pct-mercadolivre',
        'taxPct' => 'auto-manage-price-tax-pct',
        'purchaseFrequency' => 'auto-purchase-frequency',
        'purchaseCustomDays' => 'auto-purchase-custom-days',
        // 0 = only stock and purchases: price ranges are not stored nor sent to the marketplaces (#41).
        'priceEnabled' => 'auto-manage-price-enabled',
        // 1 = while a product has no real cost, its minimum price never goes below the price floor snapshot (#48).
        'priceFloorEnabled' => 'auto-manage-price-floor-enabled',
        // Window of the imported marketplace finance used for the effective fee rate of each product (#48).
        'feeHistoryDays' => 'auto-manage-fee-history-days',
    ];

    public const DEFAULTS = [
        'referenceDays' => 60,
        'defaultLeadTimeDays' => 7,
        'safetyDays' => 7,
        'cycleDays' => 30,
        'fullRestockPct' => 40,
        'minMarkupPct' => 20,
        'targetMarkupPct' => 60,
        'feePct' => 0,
        'mercadoLivreFeePct' => 16,
        'taxPct' => 0,
        'purchaseFrequency' => 'weekly',
        'purchaseCustomDays' => 7,
        'priceEnabled' => 1,
        'priceFloorEnabled' => 0,
        'feeHistoryDays' => 90,
    ];

    public const LAST_PURCHASE_RUN_KEY = 'auto-purchase-last-run';

    private array $values;

    public function __construct(array $values = [])
    {
        $resolved = self::DEFAULTS;
        foreach (self::DEFAULTS as $name => $default) {
            if (!array_key_exists($name, $values) || $values[$name] === null || $values[$name] === '') {
                continue;
            }
            $raw = $values[$name];
            if (is_bool($raw) || in_array(strtolower(trim((string) $raw)), ['true', 'false', 'yes', 'no', 'on', 'off'], true)) {
                $raw = in_array(is_bool($raw) ? $raw : strtolower(trim((string) $raw)), [true, 'true', 'yes', 'on'], true) ? 1 : 0;
            }
            if (is_string($default)) {
                $resolved[$name] = strtolower(trim((string) $raw));
                continue;
            }
            $number = is_numeric($raw) ? (float) $raw : (is_numeric(str_replace(',', '.', (string) $raw)) ? (float) str_replace(',', '.', (string) $raw) : null);
            if ($number !== null && $number >= 0) {
                $resolved[$name] = $number;
            }
        }

        $resolved['referenceDays'] = max(1, (int) $resolved['referenceDays']);
        $resolved['purchaseCustomDays'] = max(1, (int) $resolved['purchaseCustomDays']);
        $resolved['feeHistoryDays'] = max(7, (int) $resolved['feeHistoryDays']);
        if (!in_array($resolved['purchaseFrequency'], ['daily', 'weekly', 'monthly', 'custom'], true)) {
            $resolved['purchaseFrequency'] = self::DEFAULTS['purchaseFrequency'];
        }

        $this->values = $resolved;
    }

    public function get(string $name): int|float|string
    {
        return $this->values[$name] ?? self::DEFAULTS[$name];
    }

    public function priceEnabled(): bool
    {
        return (float) $this->values['priceEnabled'] > 0;
    }

    public function priceFloorEnabled(): bool
    {
        return (float) $this->values['priceFloorEnabled'] > 0;
    }

    public function referenceDays(): int
    {
        return (int) $this->values['referenceDays'];
    }

    public function purchaseIntervalDays(): int
    {
        return match ($this->values['purchaseFrequency']) {
            'daily' => 1,
            'monthly' => 30,
            'custom' => (int) $this->values['purchaseCustomDays'],
            default => 7,
        };
    }

    public function toArray(): array
    {
        return $this->values;
    }
}
