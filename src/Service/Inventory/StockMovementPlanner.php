<?php

namespace ControleOnline\Service\Inventory;

use ControleOnline\Service\ProductEstimatedCostService;

/**
 * Pure rules of the stock balance movement by order status (api-platform-products#87): which order items move
 * product_inventory.available, in which direction and by how much. No database access; see StockMovementService.
 *
 * - purchase: enters the item in_inventory when the order closes (received);
 * - sale (not Mercado Livre): leaves the item out_inventory when the order closes (paid / delivered);
 * - loss: leaves the item out_inventory when the order closes;
 * - transfer: leaves the origin (out_inventory) and enters the destination (in_inventory) when it closes; while it
 *   is open the units are already counted in sales/transit by InventoryCountersService (#84).
 * - a moved item is reverted once, with the deltas it really moved, when its order is canceled.
 *
 * Out of scope on purpose: Mercado Livre orders (MercadoLivreStockService already moves them, and any item it marked),
 * estimated bookkeeping purchases (not goods received), child items (components of a root item, like the counters)
 * and services (no stock).
 */
final class StockMovementPlanner
{
    public const MOVE = 'move';
    public const REVERT = 'revert';

    public const MARKETPLACE_APP = 'MercadoLivre';
    public const ORDER_TYPES = ['purchase', 'sale', 'loss', 'transfer'];
    public const REAL_STATUSES = ['closed', 'canceled'];

    /**
     * @param array<string, mixed> $item order item row: order_type, app, real_status, product_type, order_product_id
     * @param array<string, mixed>|null $moved marker of the move already done (null = not moved yet)
     */
    public static function decide(array $item, ?array $moved, bool $reverted, bool $marketplaceMoved): ?string
    {
        if (!self::eligible($item) || $marketplaceMoved) {
            return null;
        }

        $realStatus = strtolower(trim((string) ($item['real_status'] ?? '')));
        if ($moved === null) {
            return $realStatus === 'closed' ? self::MOVE : null;
        }

        return $realStatus === 'canceled' && !$reverted ? self::REVERT : null;
    }

    /** @param array<string, mixed> $item */
    public static function eligible(array $item): bool
    {
        $type = strtolower(trim((string) ($item['order_type'] ?? '')));
        $app = trim((string) ($item['app'] ?? ''));

        return in_array($type, self::ORDER_TYPES, true)
            && empty($item['order_product_id'])
            && strtolower(trim((string) ($item['product_type'] ?? 'product'))) !== 'service'
            && $app !== self::MARKETPLACE_APP
            && !($type === 'purchase' && $app === ProductEstimatedCostService::APP);
    }

    /**
     * Balance deltas of moving one item now (sides without a stock are left out).
     *
     * @param array<string, mixed> $item order_type, quantity, in_inventory_id, out_inventory_id
     * @return list<array{inventory: int, delta: float}>
     */
    public static function deltas(array $item): array
    {
        $quantity = round((float) ($item['quantity'] ?? 0), 3);
        if ($quantity <= 0) {
            return [];
        }
        $in = (int) ($item['in_inventory_id'] ?? 0);
        $out = (int) ($item['out_inventory_id'] ?? 0);

        $moves = match (strtolower(trim((string) ($item['order_type'] ?? '')))) {
            'purchase' => [[$in, $quantity]],
            'sale', 'loss' => [[$out, -$quantity]],
            'transfer' => [[$out, -$quantity], [$in, $quantity]],
            default => [],
        };

        $deltas = [];
        foreach ($moves as [$inventory, $delta]) {
            if ($inventory > 0) {
                $deltas[] = ['inventory' => $inventory, 'delta' => $delta];
            }
        }

        return $deltas;
    }

    /**
     * Deltas that undo a recorded move (the stocks and quantities really moved, even if the item changed since).
     *
     * @param array<string, mixed> $moved marker {"moves": [{"inventory": int, "delta": float}], "at": string}
     * @return list<array{inventory: int, delta: float}>
     */
    public static function revertDeltas(array $moved): array
    {
        $deltas = [];
        foreach ((array) ($moved['moves'] ?? []) as $move) {
            $inventory = (int) ($move['inventory'] ?? 0);
            $delta = round((float) ($move['delta'] ?? 0), 3);
            if ($inventory > 0 && $delta != 0.0) {
                $deltas[] = ['inventory' => $inventory, 'delta' => -$delta];
            }
        }

        return $deltas;
    }

    /** @return array<string, mixed>|null */
    public static function parseMarker(?string $value): ?array
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $decoded = json_decode($value, true);

        // A marker that is not JSON still means "already moved": never move twice.
        return is_array($decoded) ? $decoded : ['moves' => []];
    }
}
