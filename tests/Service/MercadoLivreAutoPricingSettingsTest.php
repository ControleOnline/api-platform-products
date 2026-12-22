<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\AutoManage\MercadoLivreAutoPricingSettings as Settings;
use PHPUnit\Framework\TestCase;

/** Company -> product inheritance of the Mercado Livre automatic pricing (api-platform-products#72). */
class MercadoLivreAutoPricingSettingsTest extends TestCase
{
    public function testWithoutAnyConfigTheDefaultsOfTheEmergencyApply(): void
    {
        $settings = Settings::resolve(null, null, 10);

        $this->assertTrue($settings['enabled']);
        $this->assertSame('match', $settings['strategy'], 'empatar is the default');
        $this->assertSame(5, $settings['fullBurn']['ceilingBelowCostPct']);
        $this->assertSame([5, 10, 15], array_column($settings['fullBurn']['bands'], 'discountPct'));
        $this->assertTrue($settings['fullBurn']['bands']['band3']['daily']);
        $this->assertFalse($settings['ads']['enabled'], 'ads are off by default');
    }

    public function testCompanyValuesOverrideTheDefaultsAndTheProductInheritsThem(): void
    {
        $company = json_encode(['enabled' => false, 'strategy' => 'win', 'outsideCatalog' => ['abovePct' => 12]]);

        $settings = Settings::resolve($company, null, 10);

        $this->assertFalse($settings['enabled']);
        $this->assertSame('win', $settings['strategy']);
        $this->assertSame(12, $settings['outsideCatalog']['abovePct']);
        $this->assertTrue($settings['outsideCatalog']['enabled'], 'fields the company did not set keep the default');
    }

    public function testProductOverrideWinsOnlyForTheFieldsItSets(): void
    {
        $company = json_encode(['enabled' => true, 'strategy' => 'win']);
        $overrides = json_encode(['10' => ['enabled' => false, 'fullBurn' => ['bands' => ['band1' => ['discountPct' => 7]]]], '11' => ['strategy' => 'profit']]);

        $one = Settings::resolve($company, $overrides, 10);
        $this->assertFalse($one['enabled'], 'the product turns it off');
        $this->assertSame('win', $one['strategy'], 'strategy still comes from the company');
        $this->assertSame(7, $one['fullBurn']['bands']['band1']['discountPct']);
        $this->assertSame(10, $one['fullBurn']['bands']['band2']['discountPct']);

        $two = Settings::resolve($company, $overrides, 11);
        $this->assertTrue($two['enabled']);
        $this->assertSame('profit', $two['strategy']);

        $other = Settings::resolve($company, $overrides, 99);
        $this->assertSame('win', $other['strategy']);
        $this->assertTrue($other['enabled']);
    }

    public function testBadValuesAreIgnored(): void
    {
        $settings = Settings::resolve('not json', json_encode(['10' => ['strategy' => 'banana', 'minMarginPct' => 'abc', 'fullBurn' => 'x', 'junk' => 1]]), 10);

        $this->assertSame('match', $settings['strategy']);
        $this->assertSame(0, $settings['minMarginPct']);
        $this->assertSame(5, $settings['fullBurn']['ceilingBelowCostPct']);
        $this->assertArrayNotHasKey('junk', $settings);
    }

    public function testBooleansAndDecimalCommasFromTheConfigAreCoerced(): void
    {
        $settings = Settings::resolve(['enabled' => 'false', 'minMarginPct' => '12,5', 'ads' => ['enabled' => 'true']], null, null);

        $this->assertFalse($settings['enabled']);
        $this->assertSame(12.5, $settings['minMarginPct']);
        $this->assertTrue($settings['ads']['enabled']);
    }

    public function testIsOverriddenTellsWhichFieldsArePersonalised(): void
    {
        $overrides = json_encode(['10' => ['strategy' => 'win', 'fullBurn' => ['bands' => ['band1' => ['discountPct' => 7]]]]]);

        $this->assertTrue(Settings::isOverridden($overrides, 10, 'strategy'));
        $this->assertTrue(Settings::isOverridden($overrides, 10, 'fullBurn.bands.band1.discountPct'));
        $this->assertFalse(Settings::isOverridden($overrides, 10, 'enabled'));
        $this->assertFalse(Settings::isOverridden($overrides, 11, 'strategy'));
    }
}
