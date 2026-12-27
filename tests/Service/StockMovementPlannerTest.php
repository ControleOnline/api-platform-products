<?php

namespace ControleOnline\Products\Tests\Service;

use ControleOnline\Service\Inventory\StockMovementPlanner;
use PHPUnit\Framework\TestCase;

/** api-platform-products#87: which order items move the stock balance, and how. */
class StockMovementPlannerTest extends TestCase
{
    public function testClosedPurchaseMovesOnceAndCancellationRevertsOnce(): void
    {
        $item = self::item('purchase', 'closed');
        self::assertSame(StockMovementPlanner::MOVE, StockMovementPlanner::decide($item, null, false, false));
        self::assertNull(StockMovementPlanner::decide($item, ['moves' => []], false, false), 'already moved');

        $canceled = self::item('purchase', 'canceled');
        self::assertSame(StockMovementPlanner::REVERT, StockMovementPlanner::decide($canceled, ['moves' => []], false, false));
        self::assertNull(StockMovementPlanner::decide($canceled, ['moves' => []], true, false), 'already reverted');
        self::assertNull(StockMovementPlanner::decide($canceled, null, false, false), 'never moved: nothing to revert');
    }

    public function testOpenOrPendingOrdersDoNotMove(): void
    {
        foreach (['open', 'pending'] as $status) {
            self::assertNull(StockMovementPlanner::decide(self::item('sale', $status), null, false, false));
        }
    }

    public function testMercadoLivreSalesAreNeverMovedTwice(): void
    {
        self::assertNull(StockMovementPlanner::decide(self::item('sale', 'closed', ['app' => 'MercadoLivre']), null, false, false));
        self::assertNull(StockMovementPlanner::decide(self::item('sale', 'closed', ['app' => 'Manual']), null, false, true), 'item marked by the ML integration');
    }

    public function testOutOfScopeItems(): void
    {
        self::assertNull(StockMovementPlanner::decide(self::item('purchase', 'closed', ['app' => 'EstimatedPurchase']), null, false, false));
        self::assertNull(StockMovementPlanner::decide(self::item('sale', 'closed', ['order_product_id' => 9]), null, false, false));
        self::assertNull(StockMovementPlanner::decide(self::item('sale', 'closed', ['product_type' => 'service']), null, false, false));
        self::assertNull(StockMovementPlanner::decide(self::item('cart', 'closed'), null, false, false));
    }

    public function testDeltasByOrderType(): void
    {
        self::assertSame([['inventory' => 18, 'delta' => 3.0]], StockMovementPlanner::deltas(self::item('purchase', 'closed')));
        self::assertSame([['inventory' => 20, 'delta' => -3.0]], StockMovementPlanner::deltas(self::item('sale', 'closed')));
        self::assertSame([['inventory' => 20, 'delta' => -3.0]], StockMovementPlanner::deltas(self::item('loss', 'closed')));
        self::assertSame(
            [['inventory' => 20, 'delta' => -3.0], ['inventory' => 18, 'delta' => 3.0]],
            StockMovementPlanner::deltas(self::item('transfer', 'closed'))
        );
        self::assertSame([], StockMovementPlanner::deltas(self::item('purchase', 'closed', ['in_inventory_id' => null])), 'no stock on the item');
        self::assertSame([], StockMovementPlanner::deltas(self::item('sale', 'closed', ['quantity' => '0'])));
    }

    public function testRevertUndoesWhatWasRecorded(): void
    {
        $moved = StockMovementPlanner::parseMarker('{"moves":[{"inventory":20,"delta":-3},{"inventory":18,"delta":3}],"at":"2026-12-27T10:00:00+00:00"}');
        self::assertSame([['inventory' => 20, 'delta' => 3.0], ['inventory' => 18, 'delta' => -3.0]], StockMovementPlanner::revertDeltas((array) $moved));
        self::assertSame(['moves' => []], StockMovementPlanner::parseMarker('legacy'), 'non JSON marker still blocks a second move');
        self::assertNull(StockMovementPlanner::parseMarker(null));
    }

    /** @param array<string, mixed> $extra @return array<string, mixed> */
    private static function item(string $type, string $realStatus, array $extra = []): array
    {
        return $extra + [
            'order_type' => $type,
            'app' => null,
            'real_status' => $realStatus,
            'product_type' => 'product',
            'order_product_id' => null,
            'quantity' => '3',
            'in_inventory_id' => 18,
            'out_inventory_id' => 20,
        ];
    }
}
