<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\ProductEstimatedCostService as S;
use PHPUnit\Framework\TestCase;

/** api-platform-products#32 */
class ProductEstimatedCostServiceTest extends TestCase
{
    public function testParseMoneyAcceptsBrazilianAndDotFormats(): void
    {
        self::assertSame(12.5, S::parseMoney('12,50'));
        self::assertSame(1234.56, S::parseMoney('R$ 1.234,56'));
        self::assertSame(1234.56, S::parseMoney('1,234.56'));
        self::assertSame(7.0, S::parseMoney('7'));
        self::assertNull(S::parseMoney('custo'));
        self::assertNull(S::parseMoney(''));
    }

    public function testParseCsvSkipsHeaderAndReadsSemicolonCommaOrTab(): void
    {
        $rows = S::parseCsv("\xEF\xBB\xBFsku;custo;produto\nMLMLB123;10,90;Chave\n\n7898666495826;3,2\nMLB999,4.5\nABC\t1,00\n");

        self::assertSame([
            ['MLMLB123', '10,90'],
            ['7898666495826', '3,2'],
            ['MLB999', '4.5'],
            ['ABC', '1,00'],
        ], $rows);
    }
}
