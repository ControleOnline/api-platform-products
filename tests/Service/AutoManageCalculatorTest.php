<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\AutoManage\AutoManageCalculator as Calc;
use ControleOnline\Service\AutoManage\AutoManageSettings;
use PHPUnit\Framework\TestCase;

/** api-platform-products#27 */
class AutoManageCalculatorTest extends TestCase
{
    public function testDailyDemandUsesTheWholeWindow(): void
    {
        self::assertSame(0.5, Calc::dailyDemand(30, 60));
        self::assertSame(0.0, Calc::dailyDemand(0, 60));
        self::assertSame(0.0, Calc::dailyDemand(10, 0));
    }

    public function testStockRangeCoversLeadTimeSafetyAndCycle(): void
    {
        // 0.5/day, lead 7 + safety 7 = 7 units; cycle 30 = 15 more.
        self::assertSame(['minimum' => 7, 'maximum' => 22], Calc::stockRange(0.5, 7, 7, 30));
        self::assertSame(['minimum' => 0, 'maximum' => 0], Calc::stockRange(0, 7, 7, 30));
        // Rounds up partial units.
        self::assertSame(['minimum' => 1, 'maximum' => 3], Calc::stockRange(0.05, 7, 7, 30));
    }

    public function testFullCommitmentIsCappedShareOfTheChannelSuggestion(): void
    {
        self::assertSame(4, Calc::fullCommitment(10, 40, null));
        self::assertSame(3, Calc::fullCommitment(10, 40, 3));
        self::assertSame(0, Calc::fullCommitment(null, 40, 5));
        self::assertSame(0, Calc::fullCommitment(10, 0, 5));
        self::assertSame(10, Calc::fullCommitment(10, 150, null));
    }

    public function testPositionCountsOpenPurchasesOnce(): void
    {
        self::assertSame(12.0, Calc::stockPosition(10, 2, 3, 3, 1));
        self::assertSame(14.0, Calc::stockPosition(10, 2, 3, 0, 5));
    }

    public function testPurchaseNeedRefillsToMaximumPlusFullCommitment(): void
    {
        self::assertSame(0, Calc::purchaseNeed(10, 7, 22, 0));
        self::assertSame(17, Calc::purchaseNeed(5, 7, 22, 0));
        // Full shipment leaves the own warehouse: 10 − 4 < 7 → buy 22 + 4 − 10.
        self::assertSame(16, Calc::purchaseNeed(10, 7, 22, 4));
        self::assertSame(4, Calc::purchaseNeed(0, 0, 0, 4));
        self::assertSame(0, Calc::purchaseNeed(0, 0, 0, 0));
    }

    public function testPriceRangeIncludesFeesTaxesAndHistory(): void
    {
        // cost 100, +20% / (1 − 16% − 4%) = 150; target +60% = 200.
        self::assertSame(['minimum' => 150.0, 'maximum' => 200.0], Calc::priceRange(100, 20, 60, 16, 4));
        self::assertSame(['minimum' => 150.0, 'maximum' => 230.0], Calc::priceRange(100, 20, 60, 16, 4, 230, 210));
        self::assertSame(['minimum' => null, 'maximum' => null], Calc::priceRange(null, 20, 60, 16, 4));
        self::assertSame(['minimum' => null, 'maximum' => null], Calc::priceRange(100, 20, 60, 90, 10));
    }

    public function testMarginAndPeriodProfit(): void
    {
        self::assertSame(40.0, Calc::marginPct(200, 120));
        self::assertSame(-12.5, Calc::marginPct(80, 90));
        self::assertNull(Calc::marginPct(100, null));
        self::assertSame(300.0, Calc::periodProfit(1000, 10, 70));
        self::assertSame(1000.0, Calc::periodProfit(1000, 10, null));
    }

    public function testGroupBySupplierRanksByTotalProfit(): void
    {
        $groups = Calc::groupBySupplier([
            ['product_name' => 'A', 'supplier_id' => 1, 'supplier_name' => 'S1', 'total_profit' => 50, 'sold_quantity' => 5],
            ['product_name' => 'B', 'supplier_id' => 2, 'supplier_name' => 'S2', 'total_profit' => 300, 'sold_quantity' => 2],
            ['product_name' => 'C', 'supplier_id' => 1, 'supplier_name' => 'S1', 'total_profit' => 100, 'sold_quantity' => 1],
            ['product_name' => 'D', 'supplier_id' => null, 'total_profit' => 10, 'sold_quantity' => 1],
        ]);

        self::assertSame([2, 1, null], array_column($groups, 'supplier_id'));
        self::assertSame(['C', 'A'], array_column($groups[1]['rows'], 'product_name'));
        self::assertSame(150.0, $groups[1]['total_profit']);
        self::assertSame('Sem fornecedor', $groups[2]['supplier_name']);
    }

    public function testResolvePeriod(): void
    {
        $now = new \DateTimeImmutable('2026-12-15 10:00:00');
        [$start, $end, $period] = Calc::resolvePeriod('week', null, null, $now);
        self::assertSame(['2026-12-09', '2026-12-15', 'week'], [$start->format('Y-m-d'), $end->format('Y-m-d'), $period]);
        [$start, , $period] = Calc::resolvePeriod(null, null, null, $now);
        self::assertSame(['2026-11-16', 'month'], [$start->format('Y-m-d'), $period]);
        [$start, $end, $period] = Calc::resolvePeriod('custom', '2026-12-01', '2026-11-01', $now);
        self::assertSame(['2026-11-01', '2026-12-01', 'custom'], [$start->format('Y-m-d'), $end->format('Y-m-d'), $period]);
    }

    public function testFulfillmentInventoryDetection(): void
    {
        self::assertTrue(Calc::isFulfillmentInventory('fulfillment', 'Depósito'));
        self::assertTrue(Calc::isFulfillmentInventory('sales', 'Full Mercado Livre'));
        self::assertTrue(Calc::isFulfillmentInventory('sales', 'ML Full'));
        self::assertFalse(Calc::isFulfillmentInventory('sales', 'Fullgás Depósito'));
        self::assertFalse(Calc::isFulfillmentInventory('internal', 'Galpão'));
    }

    public function testSettingsDefaultsAndOverrides(): void
    {
        $settings = new AutoManageSettings(['referenceDays' => '90', 'fullRestockPct' => '35,5', 'purchaseFrequency' => 'MONTHLY', 'safetyDays' => '-3']);
        self::assertSame(90, $settings->referenceDays());
        self::assertSame(35.5, $settings->get('fullRestockPct'));
        self::assertSame(30, $settings->purchaseIntervalDays());
        self::assertSame(7, $settings->get('safetyDays'));
        self::assertSame(7, (new AutoManageSettings(['purchaseFrequency' => 'bogus']))->purchaseIntervalDays());
    }

    /** api-platform-products#48 */
    public function testPriceFloorNeverLetsTheMinimumGoBelowTheSnapshot(): void
    {
        self::assertSame(['minimum' => 100.0, 'maximum' => 120.0], Calc::applyPriceFloor(['minimum' => 85.71, 'maximum' => 120.0], 100.0));
        self::assertSame(['minimum' => 130.0, 'maximum' => 130.0], Calc::applyPriceFloor(['minimum' => 130.0, 'maximum' => 110.0], 100.0));
        self::assertSame(['minimum' => 109.09, 'maximum' => 145.45], Calc::applyPriceFloor(['minimum' => 109.09, 'maximum' => 145.45], 100.0));
        self::assertSame(['minimum' => null, 'maximum' => null], Calc::applyPriceFloor(['minimum' => null, 'maximum' => null], 100.0));
        self::assertSame(['minimum' => 50.0, 'maximum' => 60.0], Calc::applyPriceFloor(['minimum' => 50.0, 'maximum' => 60.0], null));
    }

    public function testEffectiveFeeAndNetMargin(): void
    {
        self::assertSame(35.0, Calc::effectiveFeePct(35, 100));
        self::assertNull(Calc::effectiveFeePct(10, 0));
        // price 100, cost 50, fees 55% → loses 5 per sale
        self::assertSame(-5.0, Calc::netMarginPct(100, 50, 55, 0));
        self::assertSame(20.0, Calc::netMarginPct(100, 50, 25, 5));
        self::assertNull(Calc::netMarginPct(100, null, 25, 0));
    }

    public function testSettingsPriceFloorAndFeeWindow(): void
    {
        self::assertFalse((new AutoManageSettings())->priceFloorEnabled());
        self::assertTrue((new AutoManageSettings(['priceFloorEnabled' => '1']))->priceFloorEnabled());
        self::assertSame(90, (int) (new AutoManageSettings())->get('feeHistoryDays'));
    }

    public function testFeesSplitIntoCommissionAndFixedPerUnit(): void
    {
        // R$ 27 item paying R$ 24,35 per unit: 16% commission (4,32) + 20,03 fixed (shipping/fixed fee).
        self::assertSame(['pct' => 16.0, 'fixed' => 20.03], Calc::splitFees(24.35, 27.0, 16));
        self::assertSame(['pct' => 10.0, 'fixed' => 0.0], Calc::splitFees(10.0, 100.0, 16));
        // min = (13,50 × 1,2 + 20,03) / 0,84
        self::assertSame(43.13, Calc::priceRange(13.5, 20, 60, 16, 0, 0, 27, 20.03)['minimum']);
        self::assertSame(-40.2, Calc::netMarginPct(27, 13.5, 16, 0, 20.03));
    }

    public function testListingFeesUseTheMostExpensiveListingAndFlexCost(): void
    {
        $listings = [
            ['price' => 50, 'percentage_fee' => 11.5, 'fixed_fee' => 6.25, 'shipping_cost' => 0, 'logistic_type' => 'drop_off'],
            ['price' => 50, 'percentage_fee' => 16.5, 'fixed_fee' => 6.25, 'shipping_cost' => 0, 'logistic_type' => 'drop_off'],
        ];
        self::assertSame(['pct' => 16.5, 'fixed' => 6.25], Calc::listingFees($listings, null));
        $flex = [['price' => 50, 'percentage_fee' => 11.5, 'fixed_fee' => 6.25, 'shipping_cost' => 20, 'flex' => true]];
        self::assertSame(['pct' => 11.5, 'fixed' => 6.25], Calc::listingFees($flex, null));
        self::assertSame(['pct' => 11.5, 'fixed' => 14.25], Calc::listingFees($flex, 8.0));
        self::assertNull(Calc::listingFees([], null));
        $selfService = [['price' => 50, 'percentage_fee' => 11.5, 'fixed_fee' => 0, 'shipping_cost' => 4.65, 'logistic_type' => 'self_service', 'flex' => true]];
        self::assertSame(['pct' => 11.5, 'fixed' => 15.0], Calc::listingFees($selfService, 15.0));
    }

    /** Full (or drop-off) listing with Flex as a second channel keeps the observed shipping, not the own Flex cost (#71). */
    public function testListingFeesFullWithFlexSecondChannelUseObservedShipping(): void
    {
        $full = [['price' => 29.9, 'percentage_fee' => 17, 'fixed_fee' => 0, 'shipping_cost' => 4.65, 'logistic_type' => 'fulfillment', 'flex' => true]];
        self::assertSame(['pct' => 17.0, 'fixed' => 4.65], Calc::listingFees($full, 15.0));
        $dropOff = [['price' => 29.9, 'percentage_fee' => 17, 'fixed_fee' => 0, 'shipping_cost' => 6.1, 'logistic_type' => 'xd_drop_off', 'flex' => true]];
        self::assertSame(['pct' => 17.0, 'fixed' => 6.1], Calc::listingFees($dropOff, 15.0));

        // Product 2165 (issue #71): cost 12.45, commission 17%, tax 0%, observed shipping 4.65 → 23.60 / 29.60.
        $fees = Calc::listingFees($full, 15.0);
        self::assertSame(['minimum' => 23.6, 'maximum' => 29.6], Calc::priceRange(12.45, 20, 60, $fees['pct'], 0, 0, 0, $fees['fixed']));
    }

    /** api-platform-integration#533: supplier stock is neither own stock nor Full. */
    public function testDropshippingInventoryIsRecognisedByType(): void
    {
        self::assertTrue(Calc::isDropshippingInventory('dropshipping'));
        self::assertTrue(Calc::isDropshippingInventory(' Dropshipping '));
        self::assertFalse(Calc::isDropshippingInventory('fulfillment'));
        self::assertFalse(Calc::isDropshippingInventory(null));
        self::assertFalse(Calc::isFulfillmentInventory('dropshipping', 'B2drop Brás'));
    }
}
