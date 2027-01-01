<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Listener\ProductPriceFloorTriggerListener as Trigger;
use ControleOnline\Service\AutoManage\PriceFloorComponents as Floor;
use PHPUnit\Framework\TestCase;

/** api-platform-products#26 (owner order 2027-01-01): price floor from the real cost and configured components. */
class PriceFloorComponentsTest extends TestCase
{
    private const CONFIGURED = [
        'packaging' => 0.0,
        'fixed_fee' => 25.0,   // freight paid by the seller + fixed fee of the channel
        'fee_pct' => 16.5,     // Mercado Livre commission
        'fee_source' => 'ml_listing_fees',
        'tax_pct' => 10.0,
        'min_margin_pct' => 20.0,
        'target_margin_pct' => null,
    ];

    /**
     * Bench lathe 8 EDA: invoice cost R$ 198,72, sale R$ 336,60, old floor R$ 333,00 (from the estimated cost
     * R$ 166,50). The new floor comes from 198,72 and the configured components, never from the estimate and never
     * "2 × invoice" (R$ 397,44) by itself.
     */
    public function testLatheFloorComesFromTheInvoiceCostAndTheComponents(): void
    {
        $floor = Floor::resolve(['cost' => 198.72, 'cost_source' => 'supplier', 'current_price' => 336.60] + self::CONFIGURED);

        self::assertSame(Floor::STATUS_OK, $floor['status']);
        // (198,72 × 1,20 + 25) / (1 − 0,165 − 0,10) = 263,464 / 0,735
        self::assertSame(358.45, $floor['minimum']);
        self::assertNotSame(333.0, $floor['minimum']);
        self::assertNotSame(397.44, $floor['minimum']);
        self::assertGreaterThan(336.60, $floor['minimum'], 'the current sale price is below the new floor: it must be raised');
        self::assertSame(358.45, $floor['maximum']);

        $c = $floor['components'];
        self::assertSame(198.72, $c['cost']);
        self::assertSame('supplier', $c['cost_source']);
        self::assertSame(25.0, $c['fixed_fee']);
        self::assertSame(16.5, $c['fee_pct']);
        self::assertSame(10.0, $c['tax_pct']);
        self::assertSame(20.0, $c['min_margin_pct']);
        self::assertSame(39.74, $c['margin_value']);
        self::assertEqualsWithDelta(59.14, $c['fee_value'], 0.011);
        self::assertEqualsWithDelta(35.85, $c['tax_value'], 0.011);
        // What is left after fees, tax and freight pays the cost plus the minimum margin.
        self::assertEqualsWithDelta(198.72 * 1.2, $c['net_received'], 0.01);
        self::assertSame(Floor::FORMULA, $c['formula']);
    }

    public function testEstimatedOrUnknownCostNeverMakesAFloor(): void
    {
        foreach ([['cost' => 166.50, 'cost_source' => 'estimated_ml_listing'], ['cost' => 166.50, 'cost_source' => 'estimated'], ['cost' => 166.50, 'cost_source' => null], ['cost' => null, 'cost_source' => 'supplier'], ['cost' => 0.0, 'cost_source' => 'supplier']] as $cost) {
            $floor = Floor::resolve($cost + self::CONFIGURED);
            self::assertSame(Floor::STATUS_NEEDS_REAL_COST, $floor['status'], json_encode($cost));
            self::assertNull($floor['minimum']);
            self::assertNull($floor['maximum']);
        }
    }

    public function testMissingPercentageIsReportedNeverInvented(): void
    {
        $floor = Floor::resolve(['cost' => 198.72, 'cost_source' => 'supplier', 'tax_pct' => null] + self::CONFIGURED);
        self::assertSame(Floor::STATUS_MISSING_CONFIG, $floor['status']);
        self::assertSame(['tax_pct'], $floor['missing_config']);
        self::assertNull($floor['minimum']);

        $floor = Floor::resolve(['cost' => 198.72, 'cost_source' => 'supplier'] + self::CONFIGURED, ['auto-manage-price-min-markup-pct']);
        self::assertSame(Floor::STATUS_MISSING_CONFIG, $floor['status']);
        self::assertSame(['auto-manage-price-min-markup-pct'], $floor['missing_config']);

        // Zero is a valid configured value (e.g. no tax), not a missing one.
        $floor = Floor::resolve(['cost' => 100.0, 'cost_source' => 'last_purchase', 'tax_pct' => 0.0, 'fixed_fee' => 0.0, 'fee_pct' => 0.0, 'min_margin_pct' => 0.0] + self::CONFIGURED);
        self::assertSame(Floor::STATUS_OK, $floor['status']);
        self::assertSame(100.0, $floor['minimum']);
    }

    public function testTargetMarginMakesTheMaximum(): void
    {
        $floor = Floor::resolve(['cost' => 100.0, 'cost_source' => 'supplier', 'fixed_fee' => 0.0, 'fee_pct' => 10.0, 'tax_pct' => 10.0, 'min_margin_pct' => 20.0, 'target_margin_pct' => 60.0, 'packaging' => 2.0, 'highest_sold_price' => 150.0]);
        // (102 × 1,2) / 0,8 = 153 ; (102 × 1,6) / 0,8 = 204
        self::assertSame(153.0, $floor['minimum']);
        self::assertSame(204.0, $floor['maximum']);
        self::assertSame(102.0, $floor['components']['unit_cost']);
    }

    public function testRealCostSources(): void
    {
        foreach (['supplier', 'last_purchase', 'real_csv', 'compra ML #123', 'product'] as $source) {
            self::assertTrue(Floor::realCostSource($source), $source);
        }
        foreach (['', null, 'estimated', 'estimated_ml_listing', 'estimated_price_floor', ' Estimated_product_price'] as $source) {
            self::assertFalse(Floor::realCostSource($source), var_export($source, true));
        }
    }

    public function testTriggers(): void
    {
        self::assertTrue(Trigger::invoiceItemTriggers('confirmed', ['matchStatus', 'confirmedAt'], false));
        self::assertTrue(Trigger::invoiceItemTriggers('confirmed', [], true));
        self::assertTrue(Trigger::invoiceItemTriggers('confirmed', ['product'], false));
        self::assertFalse(Trigger::invoiceItemTriggers('confirmed', ['suggestions'], false));
        self::assertFalse(Trigger::invoiceItemTriggers('suggested', ['matchStatus'], false));
        self::assertFalse(Trigger::invoiceItemTriggers('pending', [], true));

        self::assertTrue(Trigger::productCostChanged(['costPrice']));
        self::assertTrue(Trigger::productCostChanged(['name', 'costEstimated']));
        self::assertFalse(Trigger::productCostChanged(['price', 'description']));

        self::assertTrue(Trigger::configTriggers('auto-manage-price-tax-pct'));
        self::assertTrue(Trigger::configTriggers('auto-manage-price-min-markup-pct'));
        self::assertTrue(Trigger::configTriggers('auto-manage-price-fee-pct-mercadolivre'));
        self::assertFalse(Trigger::configTriggers('auto-manage-stock-safety-days'));
    }
}
