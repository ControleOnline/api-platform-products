<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\AutoManage\AutoManageSettings;
use PHPUnit\Framework\TestCase;

class AutoManageSettingsTest extends TestCase
{
    public function testPriceIsEnabledByDefault(): void
    {
        $this->assertTrue((new AutoManageSettings())->priceEnabled());
        $this->assertTrue((new AutoManageSettings(['priceEnabled' => '']))->priceEnabled());
    }

    public function testPriceCanBeTurnedOff(): void
    {
        foreach (['0', 0, 'false', 'off', false, 'no'] as $value) {
            $this->assertFalse((new AutoManageSettings(['priceEnabled' => $value]))->priceEnabled(), var_export($value, true));
        }
        foreach (['1', 1, 'true', 'on', true] as $value) {
            $this->assertTrue((new AutoManageSettings(['priceEnabled' => $value]))->priceEnabled(), var_export($value, true));
        }
    }

    /** api-platform-products#26: a price percentage is never a default of the code. */
    public function testPricePercentagesAreOnlyTheConfiguredOnes(): void
    {
        $empty = new AutoManageSettings();
        foreach (AutoManageSettings::PRICE_KEYS as $name) {
            $this->assertFalse($empty->isConfigured($name), $name);
            $this->assertNull($empty->configuredPct($name), $name);
        }

        $settings = new AutoManageSettings(['taxPct' => '0', 'minMarkupPct' => '25,5', 'mercadoLivreFeePct' => '', 'feePct' => '-1']);
        $this->assertSame(0.0, $settings->configuredPct('taxPct'));
        $this->assertSame(25.5, $settings->configuredPct('minMarkupPct'));
        $this->assertNull($settings->configuredPct('mercadoLivreFeePct'));
        $this->assertNull($settings->configuredPct('feePct'));
    }
}
