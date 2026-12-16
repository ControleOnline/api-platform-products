<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\AutoManage\CostEstimatePlanner as P;
use PHPUnit\Framework\TestCase;

/** api-platform-products#48 */
class CostEstimatePlannerTest extends TestCase
{
    private const NONE = ['cost_price' => null, 'cost_estimated' => false, 'cost_source' => null];

    public function testRatioAcceptsFractionCommaOrPercentage(): void
    {
        self::assertSame(0.5, P::normalizeRatio('0.5'));
        self::assertSame(0.5, P::normalizeRatio('0,5'));
        self::assertSame(0.5, P::normalizeRatio(50));
        self::assertNull(P::normalizeRatio(0));
        self::assertNull(P::normalizeRatio(150));
        self::assertNull(P::normalizeRatio(''));
    }

    public function testMissingCostBecomesHalfOfTheListingPrice(): void
    {
        $plan = P::plan(self::NONE, false, null, 79.9, 70.0, 0.5);
        self::assertSame('set', $plan['action']);
        self::assertSame('missing', $plan['reason']);
        self::assertSame(39.95, $plan['cost']);
        self::assertTrue($plan['estimated']);
        self::assertSame(P::SOURCE_ML, $plan['source']);
    }

    public function testFallsBackToTheProductPriceAndSkipsWithoutPrice(): void
    {
        $plan = P::plan(self::NONE, false, null, null, 30.0, 0.5);
        self::assertSame(15.0, $plan['cost']);
        self::assertSame(P::SOURCE_PRICE, $plan['source']);
        self::assertSame('no_sale_price', P::plan(self::NONE, false, null, null, 0.0, 0.5)['reason']);
    }

    public function testEstimateFollowsThePriceButRealCostsAreNeverOverwritten(): void
    {
        $estimated = ['cost_price' => 40.0, 'cost_estimated' => true, 'cost_source' => P::SOURCE_ML];
        self::assertSame('price_changed', P::plan($estimated, false, null, 100.0, 0.0, 0.5)['reason']);
        self::assertSame('unchanged', P::plan($estimated, false, null, 80.0, 0.0, 0.5)['reason']);
        self::assertSame('already_estimated', P::plan($estimated, false, null, 100.0, 0.0, 0.5, true)['reason']);

        $real = ['cost_price' => 12.0, 'cost_estimated' => false, 'cost_source' => 'real_csv'];
        self::assertSame('keep', P::plan($real, false, null, 100.0, 0.0, 0.5)['action']);
        self::assertSame('real_cost', P::plan($real, false, null, 100.0, 0.0, 0.5)['reason']);
    }

    public function testCsvRealCostReplacesTheEstimateAndSupplierClearsIt(): void
    {
        $estimated = ['cost_price' => 40.0, 'cost_estimated' => true, 'cost_source' => P::SOURCE_ML];
        $plan = P::plan($estimated, false, 31.5, 80.0, 0.0, 0.5);
        self::assertSame('set', $plan['action']);
        self::assertFalse($plan['estimated']);
        self::assertSame(31.5, $plan['cost']);
        self::assertSame('clear', P::plan($estimated, true, null, 80.0, 0.0, 0.5)['action']);
        self::assertSame('keep', P::plan(self::NONE, true, null, 80.0, 0.0, 0.5)['action']);
    }

    public function testPriceFloorAnchorsTheEstimate(): void
    {
        // The automatic price raised the listing to 120, but the estimate stays on the floor snapshot (100).
        $plan = P::plan(self::NONE, false, null, 120.0, 120.0, 0.5, false, 100.0);
        self::assertSame(50.0, $plan['cost']);
        self::assertSame(P::SOURCE_FLOOR, $plan['source']);
    }
}
