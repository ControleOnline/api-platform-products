<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\ProductStockPolicyService;
use PHPUnit\Framework\TestCase;

/** Stock rules inheritance (api-platform-products#75). */
class ProductStockPolicyServiceTest extends TestCase
{
    public function testDefaultsAreNoStockControlSellingAndShowing(): void
    {
        $this->assertSame(
            ['useStock' => false, 'sellWithoutStock' => false, 'showOutOfStock' => true],
            ProductStockPolicyService::resolveFlags(null, null, null, null, null, null)
        );
    }

    public function testStoreDecidesUseStockAndProductOverridesIt(): void
    {
        // Jagunços: shop uses stock, menu does not.
        $this->assertTrue(ProductStockPolicyService::resolveFlags(null, null, null, true, null, null)['useStock']);
        $this->assertFalse(ProductStockPolicyService::resolveFlags(null, null, null, false, null, null)['useStock']);
        $this->assertFalse(ProductStockPolicyService::resolveFlags(false, null, null, true, null, null)['useStock']);
        $this->assertTrue(ProductStockPolicyService::resolveFlags(true, null, null, false, null, null)['useStock']);
    }

    public function testCompanyDecidesSellWithoutStockAndProductOverridesIt(): void
    {
        $this->assertTrue(ProductStockPolicyService::resolveFlags(null, null, null, null, true, null)['sellWithoutStock']);
        $this->assertFalse(ProductStockPolicyService::resolveFlags(null, false, null, null, true, null)['sellWithoutStock']);
        $this->assertTrue(ProductStockPolicyService::resolveFlags(null, true, null, null, false, null)['sellWithoutStock']);
    }

    public function testStoreDecidesShowOutOfStockAndProductOverridesIt(): void
    {
        $this->assertFalse(ProductStockPolicyService::resolveFlags(null, null, null, null, null, false)['showOutOfStock']);
        $this->assertTrue(ProductStockPolicyService::resolveFlags(null, null, true, null, null, false)['showOutOfStock']);
        $this->assertFalse(ProductStockPolicyService::resolveFlags(null, null, false, null, null, true)['showOutOfStock']);
    }

    public function testToBoolAcceptsConfigAndSettingsValues(): void
    {
        $this->assertTrue(ProductStockPolicyService::toBool('1'));
        $this->assertTrue(ProductStockPolicyService::toBool('"true"'));
        $this->assertTrue(ProductStockPolicyService::toBool(true));
        $this->assertFalse(ProductStockPolicyService::toBool('0'));
        $this->assertFalse(ProductStockPolicyService::toBool(0));
        $this->assertFalse(ProductStockPolicyService::toBool('false'));
        $this->assertNull(ProductStockPolicyService::toBool(null));
        $this->assertNull(ProductStockPolicyService::toBool(''));
        $this->assertNull(ProductStockPolicyService::toBool('maybe'));
    }
}
