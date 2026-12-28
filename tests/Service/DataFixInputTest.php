<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\Inventory\DataFixInput;
use PHPUnit\Framework\TestCase;

/** products:data:fix input (api-platform-products#118). */
class DataFixInputTest extends TestCase
{
    public function testBarcodeTakesProductAndEan(): void
    {
        self::assertSame([2422, '7895315018412'], DataFixInput::barcode(' 2422:7895315018412 '));
        self::assertSame([12, '12345678'], DataFixInput::barcode('12:12345678'));
    }

    public function testBarcodeRefusesWrongShapes(): void
    {
        self::assertNull(DataFixInput::barcode('2422'));
        self::assertNull(DataFixInput::barcode('2422:ABC'));
        self::assertNull(DataFixInput::barcode('2422:1234567'));
        self::assertNull(DataFixInput::barcode('x:7895315018412'));
    }

    public function testStockTakesProductInventoryAndQuantity(): void
    {
        self::assertSame([2403, 18, 4], DataFixInput::stock('2403:18:4'));
        self::assertSame([1, 2, 0], DataFixInput::stock('1:2:0'));
    }

    public function testStockRefusesNegativeOrIncomplete(): void
    {
        self::assertNull(DataFixInput::stock('2403:18:-1'));
        self::assertNull(DataFixInput::stock('2403:18'));
        self::assertNull(DataFixInput::stock('2403:18:4:1'));
    }

    public function testNameKeepsColonsInTheText(): void
    {
        self::assertSame([2318, 'Headset Gamer Kapbom Ka-9008: Preto'], DataFixInput::name('2318: Headset Gamer Kapbom Ka-9008: Preto '));
        self::assertNull(DataFixInput::name('2318:   '));
        self::assertNull(DataFixInput::name('abc:Nome'));
    }
}
