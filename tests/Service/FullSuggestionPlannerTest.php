<?php

namespace ControleOnline\Products\Tests\Service;

use ControleOnline\Service\AutoManage\FullSuggestionPlanner;
use PHPUnit\Framework\TestCase;

/** api-platform-products#84: Full minimum/maximum and the "Sugestão do Full" screen. */
class FullSuggestionPlannerTest extends TestCase
{
    public function testFullRangeUsesFullSalesAndCap(): void
    {
        // 60 units in 30 days = 2/day; lead 10 + safety 5 = 30 minimum; cycle 15 = +30 maximum.
        $full = FullSuggestionPlanner::fullRange(60, 30, 10, 5, 15, null);
        self::assertSame(['minimum' => 30, 'maximum' => 60], $full['range']);
        self::assertSame(2.0, $full['daily_demand']);

        self::assertSame(['minimum' => 30, 'maximum' => 40], FullSuggestionPlanner::fullRange(60, 30, 10, 5, 15, 40)['range']);
        self::assertSame(['minimum' => 0, 'maximum' => 0], FullSuggestionPlanner::fullRange(0, 30, 10, 5, 15, null)['range']);
    }

    public function testOwnStockIsConsumedAcrossFullStocks(): void
    {
        // Own stock 10 (damaged 99 ignored); two Full stocks asking 8 and 6 -> 8 + 2, never more than 10.
        $result = FullSuggestionPlanner::build([$this->product([
            $this->ownRow(10),
            $this->ownRow(99, 'damaged'),
            $this->fullRow(1, 6),
            $this->fullRow(2, 8),
        ])], 100, 30);

        self::assertSame(10, $result['totals']['to_send']);
        self::assertSame(4, $result['totals']['missing']);
        self::assertSame([2, 1], array_column($result['items'], 'full_inventory_id'));
        self::assertSame([8, 2], array_column($result['items'], 'to_send'));
        self::assertSame(10.0, $result['items'][0]['own_available']);
    }

    public function testLimitPctAndOnlyToSendFilter(): void
    {
        $product = $this->product([$this->ownRow(50), $this->fullRow(1, 10, 50), $this->fullRow(2, null)]);

        $only = FullSuggestionPlanner::build([$product], 100, 30);
        self::assertCount(1, $only['items']);
        self::assertSame(5, $only['items'][0]['commitment']);

        self::assertCount(2, FullSuggestionPlanner::build([$product], 100, 30, false)['items']);
    }

    public function testRangeWriteOnlyForManagedFullRows(): void
    {
        $row = ['full_range' => ['minimum' => 3, 'maximum' => 9]] + $this->fullRow(1, 0);
        $write = FullSuggestionPlanner::rangeWrite($row, false);
        self::assertSame(['minimum' => 3, 'maximum' => 9], $write['params']);
        self::assertTrue($write['changed']);

        self::assertNull(FullSuggestionPlanner::rangeWrite($row, true));
        self::assertNull(FullSuggestionPlanner::rangeWrite(['auto_manage_stock' => 0] + $row, false));
        self::assertFalse(FullSuggestionPlanner::rangeWrite(['minimum' => 3, 'maximum' => 9] + $row, false)['changed']);
    }

    private function product(array $rows): array
    {
        return ['product_id' => 7, 'product_name' => 'P', 'sku' => 'S', 'unity' => 'UN', 'price' => 10.0, 'own_inventory_id' => 18, 'unit_cost' => 5.0, 'cost_estimated' => false, 'rows' => $rows];
    }

    private function ownRow(float $available, string $type = 'own'): array
    {
        return ['is_fulfillment' => false, 'inventory_type' => $type, 'available' => $available];
    }

    private function fullRow(int $inventoryId, ?float $suggestion, ?float $limitPct = null): array
    {
        return [
            'is_fulfillment' => true, 'inventory_type' => 'fulfillment', 'inventory_id' => $inventoryId, 'pi_id' => 100 + $inventoryId,
            'available' => 0, 'external_stock' => null, 'minimum' => 0, 'maximum' => 0, 'auto_manage_stock' => 1,
            'restock_limit_pct' => $limitPct, 'restock_max_quantity' => null, 'restock_suggestion' => $suggestion,
        ];
    }
}
