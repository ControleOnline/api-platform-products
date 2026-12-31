<?php

namespace ControleOnline\Tests\Entity;

use ApiPlatform\Doctrine\Orm\Filter\RangeFilter;
use ApiPlatform\Metadata\ApiFilter;
use ControleOnline\Entity\ProductInventory;
use ControleOnline\Filter\ProductInventoryBelowMinimumFilter;
use PHPUnit\Framework\TestCase;

/** api-platform-products#90 */
class ProductInventoryBelowMinimumFilterTest extends TestCase
{
    public function testOnlyTruthyScalarValuesEnableTheFilter(): void
    {
        foreach ([1, '1', 'true', true, 'on', 'yes'] as $value) {
            self::assertTrue(ProductInventoryBelowMinimumFilter::isEnabled($value), var_export($value, true));
        }
        foreach ([0, '0', 'false', false, '', null, 'abc', ['1']] as $value) {
            self::assertFalse(ProductInventoryBelowMinimumFilter::isEnabled($value), var_export($value, true));
        }
    }

    public function testProductInventoryDeclaresTheStockFilters(): void
    {
        $filters = [];
        foreach ((new \ReflectionClass(ProductInventory::class))->getAttributes(ApiFilter::class) as $attribute) {
            $arguments = $attribute->getArguments();
            $filters[$arguments[0]] = $arguments['properties'] ?? [];
        }

        self::assertArrayHasKey(ProductInventoryBelowMinimumFilter::class, $filters);
        self::assertArrayHasKey(RangeFilter::class, $filters);
        self::assertContains('sales', $filters[RangeFilter::class]);
    }
}
