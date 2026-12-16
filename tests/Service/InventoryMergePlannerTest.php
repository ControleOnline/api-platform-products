<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\Inventory\InventoryMergePlanner as P;
use PHPUnit\Framework\TestCase;

/** api-platform-products#65 */
class InventoryMergePlannerTest extends TestCase
{
    private const FROM = ['available' => 4, 'sales' => 1, 'purchases' => 0, 'transit' => 0, 'minimum' => 1, 'maximum' => 2,
        'auto_managed_at' => '2026-12-16 06:00:00', 'auto_manage_log' => '{"a":1}', 'minimum_price' => '40.19', 'maximum_price' => null];
    private const INTO = ['available' => 4, 'sales' => 0, 'purchases' => 0, 'transit' => 0, 'minimum' => 0, 'maximum' => 0,
        'auto_managed_at' => null, 'auto_manage_log' => null, 'minimum_price' => '39.00', 'maximum_price' => null];

    public function testSumAddsCountersAndTakesTheSourceRange(): void
    {
        $plan = P::mergeRow(self::FROM, self::INTO, P::QUANTITIES_SUM, P::MINMAX_FROM);
        self::assertSame(['available' => 4.0, 'sales' => 1.0], $plan['delta']);
        self::assertSame(1, $plan['set']['minimum']);
        self::assertSame(2, $plan['set']['maximum']);
        self::assertArrayNotHasKey('minimum_price', $plan['set'], 'target price is kept');
    }

    public function testKeepDoesNotDuplicateTheSameStock(): void
    {
        $plan = P::mergeRow(self::FROM, self::INTO, P::QUANTITIES_KEEP, P::MINMAX_FROM);
        self::assertSame([], $plan['delta']);
        self::assertSame(1, $plan['set']['minimum']);
    }

    public function testIntoKeepsTheTargetRangeUnlessItIsEmpty(): void
    {
        $withRange = ['minimum' => 3, 'maximum' => 6] + self::INTO;
        self::assertArrayNotHasKey('minimum', P::mergeRow(self::FROM, $withRange, P::QUANTITIES_KEEP, P::MINMAX_INTO)['set']);
        self::assertSame(1, P::mergeRow(self::FROM, self::INTO, P::QUANTITIES_KEEP, P::MINMAX_INTO)['set']['minimum']);
    }

    public function testEmptyFieldsAreFilledFromTheSource(): void
    {
        $into = ['minimum_price' => null] + self::INTO;
        self::assertSame('40.19', P::mergeRow(self::FROM, $into, P::QUANTITIES_KEEP, P::MINMAX_INTO)['set']['minimum_price']);
    }

    public function testConfigIdsAreReplacedAtAnyDepth(): void
    {
        [$value, $count] = P::replaceInventoryId(['own' => 19, 'fulfillment' => 20, 'x' => ['y' => '19', 'z' => 190]], 19, 18);
        self::assertSame(['own' => 18, 'fulfillment' => 20, 'x' => ['y' => '18', 'z' => 190]], $value);
        self::assertSame(2, $count);
    }

    public function testRestoreKeepsFieldsChangedAfterTheMerge(): void
    {
        self::assertSame(['restore' => true, 'value' => 0], P::restoreValue(2, 2, 0));
        self::assertSame(['restore' => false, 'value' => 5], P::restoreValue(5, 2, 0));
    }
}
