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
}
