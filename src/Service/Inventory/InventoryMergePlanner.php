<?php

namespace ControleOnline\Service\Inventory;

/**
 * Pure rules of the warehouse merge (api-platform-products#65): what happens to each product_inventory row of the
 * source warehouse and to the JSON configs that point to it. No database access, so it is unit tested.
 */
final class InventoryMergePlanner
{
    public const QUANTITIES_SUM = 'sum';
    public const QUANTITIES_KEEP = 'keep';
    public const MINMAX_FROM = 'from';
    public const MINMAX_INTO = 'into';

    /** Stock counters: summed with --quantities=sum, untouched with keep (the source is a copy of the same physical stock). */
    public const COUNTERS = ['available', 'sales', 'purchases', 'transit'];

    /** Filled from the source only when empty (null) in the target. */
    public const FILL_WHEN_EMPTY = [
        'minimum_price', 'maximum_price', 'restock_limit_pct', 'restock_max_quantity', 'restock_suggestion',
        'restock_suggestion_source', 'restock_suggestion_at', 'external_stock',
    ];

    /**
     * Row present in both warehouses: the changes to apply to the target row.
     *
     * @param array<string, mixed> $from source row
     * @param array<string, mixed> $into target row
     * @return array{delta: array<string, float>, set: array<string, mixed>}
     */
    public static function mergeRow(array $from, array $into, string $quantities, string $minMax): array
    {
        $delta = [];
        if ($quantities === self::QUANTITIES_SUM) {
            foreach (self::COUNTERS as $field) {
                $value = (float) ($from[$field] ?? 0);
                if (abs($value) > 0.0000001) {
                    $delta[$field] = $value;
                }
            }
        }

        $set = [];
        $fromHasRange = (float) ($from['minimum'] ?? 0) > 0 || (float) ($from['maximum'] ?? 0) > 0;
        $intoHasRange = (float) ($into['minimum'] ?? 0) > 0 || (float) ($into['maximum'] ?? 0) > 0;
        $takeFromRange = $fromHasRange && ($minMax === self::MINMAX_FROM || !$intoHasRange);
        if ($takeFromRange) {
            foreach (['minimum', 'maximum', 'auto_managed_at', 'auto_manage_log'] as $field) {
                if (($from[$field] ?? null) != ($into[$field] ?? null)) {
                    $set[$field] = $from[$field] ?? null;
                }
            }
        }
        foreach (self::FILL_WHEN_EMPTY as $field) {
            if (($into[$field] ?? null) === null && ($from[$field] ?? null) !== null) {
                $set[$field] = $from[$field];
            }
        }

        return ['delta' => $delta, 'set' => $set];
    }

    /**
     * Replaces, at any depth of a decoded JSON config, the integer values equal to $from by $into.
     * Numeric strings are replaced too ("19" → "20"). Returns the new value and how many values changed.
     *
     * @return array{0: mixed, 1: int}
     */
    public static function replaceInventoryId(mixed $value, int $from, int $into): array
    {
        if (is_array($value)) {
            $count = 0;
            foreach ($value as $key => $item) {
                [$value[$key], $changed] = self::replaceInventoryId($item, $from, $into);
                $count += $changed;
            }
            return [$value, $count];
        }
        if (is_int($value) && $value === $from) {
            return [$into, 1];
        }
        if (is_string($value) && $value === (string) $from) {
            return [(string) $into, 1];
        }

        return [$value, 0];
    }

    /** Value to put back on restore: the backup value, unless the field changed again after the merge. */
    public static function restoreValue(mixed $current, mixed $mergedValue, mixed $before): array
    {
        if ($current == $mergedValue) {
            return ['restore' => true, 'value' => $before];
        }

        return ['restore' => false, 'value' => $current];
    }
}
