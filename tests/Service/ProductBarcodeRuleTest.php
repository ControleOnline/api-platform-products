<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\ProductBarcodeRule;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class ProductBarcodeRuleTest extends TestCase
{
    public function testNormalizesAndNamesTheOtherProduct(): void
    {
        self::assertSame('789123', ProductBarcodeRule::normalize(' 000789 123 '));
        self::assertSame('ABC-1', ProductBarcodeRule::normalize('abc-1'));
        self::assertSame(
            'Este código de barras já está no produto #12 Caneta azul.',
            ProductBarcodeRule::message(12, 'Caneta azul')
        );
    }

    public function testConflictReturnsTheProductThatHoldsTheCode(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('fetchAssociative')->willReturn(['id' => '12', 'name' => 'Caneta azul']);

        self::assertSame(['id' => 12, 'name' => 'Caneta azul'], (new ProductBarcodeRule())->conflict($db, 3, '789'));
        self::assertNull((new ProductBarcodeRule())->conflict($this->createMock(Connection::class), 3, ' 000 '));
    }
}
