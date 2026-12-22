<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\AutoManage\MercadoLivreAutoPricingPolicy as Policy;
use ControleOnline\Service\AutoManage\MercadoLivreAutoPricingSettings as Settings;
use PHPUnit\Framework\TestCase;

/** Target minimum price of a Mercado Livre listing (api-platform-products#72). */
class MercadoLivreAutoPricingPolicyTest extends TestCase
{
    private function settings(array $company = [], array $override = []): array
    {
        return Settings::resolve(json_encode($company), json_encode(['1' => $override]), 1);
    }

    private function facts(array $over = []): array
    {
        return $over + [
            'catalog' => true,
            'current_price' => 120.0,
            'current_minimum' => 100.0,
            'competition' => ['status' => 'competing', 'price_to_win' => 105.0, 'best_competitor_price' => 105.0],
            'total_cost' => 80.0,
            'cost_proven' => true,
            'in_full' => false,
            'full_age_days' => null,
        ];
    }

    public function testDisabledDoesNotTouchThePrice(): void
    {
        $decision = Policy::decide($this->settings(['enabled' => false]), $this->facts());

        $this->assertSame('none', $decision['action']);
        $this->assertSame('disabled', $decision['reason']);
    }

    public function testProductCanTurnItOffWhileTheCompanyHasItOn(): void
    {
        $decision = Policy::decide($this->settings(['enabled' => true], ['enabled' => false]), $this->facts());

        $this->assertSame('disabled', $decision['reason']);
    }

    public function testMatchAimsAtThePriceToWinAndIsTheDefault(): void
    {
        $decision = Policy::decide($this->settings(), $this->facts());

        $this->assertSame('set_minimum', $decision['action']);
        $this->assertSame('catalog_match', $decision['rule']);
        $this->assertSame(105.0, $decision['target_minimum']);
        $this->assertSame(100.0, $decision['current_minimum']);
        $this->assertSame('competing', $decision['competition']['status']);
    }

    public function testWinGoesJustBelowThePriceToWin(): void
    {
        $decision = Policy::decide($this->settings(['strategy' => 'win']), $this->facts());

        $this->assertSame('catalog_win', $decision['rule']);
        $this->assertSame(104.99, $decision['target_minimum']);
    }

    public function testProfitStaysAboveTheCatalogAndIgnoresTheDispute(): void
    {
        $decision = Policy::decide($this->settings(['strategy' => 'profit', 'profitAbovePct' => 10]), $this->facts());

        $this->assertSame('catalog_profit', $decision['rule']);
        $this->assertSame(115.5, $decision['target_minimum']);
    }

    public function testProductStrategyOverridesTheCompanyOne(): void
    {
        $decision = Policy::decide($this->settings(['strategy' => 'match'], ['strategy' => 'win']), $this->facts());

        $this->assertSame('catalog_win', $decision['rule']);
    }

    public function testTheFloorBlocksAnyTargetBelowIt(): void
    {
        // cost 80 + 30% margin = 104: the price to win (90) is below the floor, so the floor is used.
        $decision = Policy::decide($this->settings(['minMarginPct' => 30]), $this->facts(['competition' => ['status' => 'competing', 'price_to_win' => 90.0]]));

        $this->assertSame(104.0, $decision['floor']);
        $this->assertSame(104.0, $decision['target_minimum']);
        $this->assertTrue($decision['floor_blocked']);
        $this->assertSame('floor_blocked', $decision['reason']);
        $this->assertGreaterThanOrEqual($decision['floor'], $decision['target_minimum']);
    }

    public function testFloorBlockedOnTheCurrentMinimumChangesNothing(): void
    {
        $decision = Policy::decide($this->settings(['minMarginPct' => 30]), $this->facts(['current_minimum' => 104.0, 'competition' => ['status' => 'competing', 'price_to_win' => 90.0]]));

        $this->assertSame('none', $decision['action']);
        $this->assertSame('floor_blocked', $decision['reason']);
    }

    public function testWithoutCostAndMinimumThereIsNoFloorSoNothingChanges(): void
    {
        $decision = Policy::decide($this->settings(), $this->facts(['total_cost' => null, 'current_minimum' => null]));

        $this->assertSame('none', $decision['action']);
        $this->assertSame('floor_unknown', $decision['reason']);
    }

    public function testWithoutCostTheConfiguredMinimumIsTheFloor(): void
    {
        $decision = Policy::decide($this->settings(['strategy' => 'win']), $this->facts(['total_cost' => null, 'competition' => ['status' => 'competing', 'price_to_win' => 90.0]]));

        $this->assertSame('current_minimum', $decision['floor_source']);
        $this->assertSame(100.0, $decision['target_minimum']);
        $this->assertSame('none', $decision['action'], 'blocked at the current minimum: nothing to send');
    }

    public function testNoCompetitionDataDoesNotTouchThePrice(): void
    {
        foreach ([null, [], ['status' => 'no_data'], ['status' => 'competing'], ['status' => 'banana', 'price_to_win' => 50.0]] as $competition) {
            $decision = Policy::decide($this->settings(), $this->facts(['competition' => $competition]));

            $this->assertSame('none', $decision['action'], json_encode($competition));
            $this->assertSame('no_competition_data', $decision['reason']);
        }
    }

    public function testAlreadyWinningOrSharingWithMatchDoesNothing(): void
    {
        $winning = Policy::decide($this->settings(['strategy' => 'win']), $this->facts(['competition' => ['status' => 'winning', 'price_to_win' => 120.0]]));
        $this->assertSame('already_winning', $winning['reason']);

        $sharing = Policy::decide($this->settings(), $this->facts(['competition' => ['status' => 'sharing_first_place', 'price_to_win' => 120.0]]));
        $this->assertSame('already_matching', $sharing['reason']);

        $sharingWin = Policy::decide($this->settings(['strategy' => 'win']), $this->facts(['competition' => ['status' => 'sharing_first_place', 'price_to_win' => 120.0]]));
        $this->assertSame('set_minimum', $sharingWin['action']);
        $this->assertSame(119.99, $sharingWin['target_minimum']);
    }

    public function testOutsideCatalogOnlyRaisesAndNeverLowers(): void
    {
        $raise = Policy::decide($this->settings(['outsideCatalog' => ['abovePct' => 10]]), $this->facts(['catalog' => false, 'competition' => ['status' => 'competing', 'price_to_win' => 50.0]]));

        $this->assertSame('outside_catalog', $raise['rule']);
        $this->assertSame(110.0, $raise['target_minimum']);
        $this->assertSame('set_minimum', $raise['action']);

        $zero = Policy::decide($this->settings(['outsideCatalog' => ['abovePct' => 0]]), $this->facts(['catalog' => false]));
        $this->assertSame('none', $zero['action'], 'at 0% the minimum stays where it is');
        $this->assertGreaterThanOrEqual(100.0, $zero['target_minimum']);
    }

    public function testOutsideCatalogCanBeTurnedOff(): void
    {
        $decision = Policy::decide($this->settings(['outsideCatalog' => ['enabled' => false]]), $this->facts(['catalog' => false]));

        $this->assertSame('outside_catalog_disabled', $decision['reason']);
        $this->assertSame('none', $decision['action']);
    }

    public function testFullBurnHasPriorityOverTheCatalogStrategy(): void
    {
        // Full, 3 months (band 2: -10%): reference price 120 -> 108, above the burn ceiling (80 cost - 5% = 76).
        $decision = Policy::decide($this->settings(['strategy' => 'profit']), $this->facts(['in_full' => true, 'full_age_days' => 90]));

        $this->assertSame('full_burn', $decision['rule']);
        $this->assertSame('band2', $decision['band']);
        $this->assertSame('band', $decision['cadence']);
        $this->assertSame(108.0, $decision['target_minimum']);
    }

    public function testFullBurnCriticalBandIsDaily(): void
    {
        $decision = Policy::decide($this->settings(), $this->facts(['in_full' => true, 'full_age_days' => 150]));

        $this->assertSame('band3', $decision['band']);
        $this->assertSame('daily', $decision['cadence']);
        $this->assertSame(102.0, $decision['target_minimum']);
    }

    public function testFullBurnNeverPassesTheCeilingBelowTheProvenCost(): void
    {
        // Price 78: -15% = 66.3, ceiling = 80 * 0.95 = 76.
        $decision = Policy::decide($this->settings(), $this->facts(['in_full' => true, 'full_age_days' => 150, 'current_price' => 78.0, 'current_minimum' => 85.0]));

        $this->assertSame(76.0, $decision['target_minimum']);
        $this->assertTrue($decision['floor_blocked']);
        $this->assertSame(76.0, $decision['floor']);
    }

    public function testEstimatedCostCannotOpenTheBurnCeiling(): void
    {
        // Cost not proven: the floor stays cost + margin (80), never the 76 ceiling.
        $decision = Policy::decide($this->settings(), $this->facts(['in_full' => true, 'full_age_days' => 150, 'cost_proven' => false, 'current_price' => 78.0, 'current_minimum' => 85.0]));

        $this->assertSame(80.0, $decision['target_minimum']);
    }

    public function testFullWithoutProvenAgeDoesNotInventABurnStep(): void
    {
        foreach ([null, -3.0] as $age) {
            $decision = Policy::decide($this->settings(), $this->facts(['in_full' => true, 'full_age_days' => $age]));

            $this->assertSame('catalog_match', $decision['rule'], 'falls back to the normal strategy');
        }
    }

    public function testFullBurnCanBeTurnedOffByTheProduct(): void
    {
        $decision = Policy::decide($this->settings([], ['fullBurn' => ['enabled' => false]]), $this->facts(['in_full' => true, 'full_age_days' => 90]));

        $this->assertSame('catalog_match', $decision['rule']);
    }

    public function testBurnBandsFollowTheConfiguredAgeRanges(): void
    {
        $burn = $this->settings()['fullBurn'];

        $this->assertSame('band1', Policy::band($burn, 10)['key']);
        $this->assertSame('band1', Policy::band($burn, 59)['key']);
        $this->assertSame('band2', Policy::band($burn, 60)['key']);
        $this->assertSame('band3', Policy::band($burn, 120)['key']);
        $this->assertSame('band3', Policy::band($burn, 400)['key'], 'past six months stays critical');
        $this->assertNull(Policy::band($burn, null));
        $this->assertNull(Policy::band($burn, -1));
    }

    public function testWithAdjustOffTheDecisionIsOnlyASuggestion(): void
    {
        $decision = Policy::decide($this->settings(['competition' => ['autoAdjust' => false]]), $this->facts());

        $this->assertSame('suggest', $decision['mode']);
        $this->assertSame('set_minimum', $decision['action']);
        $this->assertSame(105.0, $decision['target_minimum']);
    }

    public function testTinyChangesAreNotSent(): void
    {
        $decision = Policy::decide($this->settings(), $this->facts(['current_minimum' => 105.0]));

        $this->assertSame('none', $decision['action']);
        $this->assertSame('unchanged', $decision['reason']);
    }

    public function testTheRecordCarriesWhyWhoAndBeforeAfter(): void
    {
        $decision = Policy::decide($this->settings(), $this->facts());
        $record = Policy::record($decision, 'MLB1', new \DateTimeImmutable('2026-12-22T10:00:00+00:00'));

        $this->assertSame('MLB1', $record['item_id']);
        $this->assertSame('catalog_match', $record['rule']);
        $this->assertSame('competing', $record['competition']['status']);
        $this->assertSame(105.0, $record['competition']['price_to_win']);
        $this->assertSame(100.0, $record['previous_minimum']);
        $this->assertSame(105.0, $record['new_minimum']);
        $this->assertSame('2026-12-22T10:00:00+00:00', $record['at']);
    }
}
