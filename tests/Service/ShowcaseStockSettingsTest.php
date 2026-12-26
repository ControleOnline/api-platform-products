<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\Inventory\ShowcaseStockSettings as S;
use PHPUnit\Framework\TestCase;

/** Store stock switches (api-platform-products#75): set, keep, back to default and the revert line. */
final class ShowcaseStockSettingsTest extends TestCase
{
    public function testSetsTheSwitchesAndKeepsTheOtherSettings(): void
    {
        $r = S::apply(['domain' => 'loja.example.com'], ['useStock' => '1', 'showOutOfStock' => '1']);
        self::assertTrue($r['ok']);
        self::assertTrue($r['changed']);
        self::assertSame(['domain' => 'loja.example.com', 'useStock' => true, 'showOutOfStock' => true], $r['settings']);
    }

    public function testNullKeepsAndDefaultRemoves(): void
    {
        $r = S::apply(['useStock' => true, 'showOutOfStock' => false], ['useStock' => null, 'showOutOfStock' => 'default']);
        self::assertSame(['useStock' => true], $r['settings']);
        $same = S::apply(['useStock' => true], ['useStock' => '1', 'showOutOfStock' => null]);
        self::assertFalse($same['changed']);
    }

    public function testRejectsUnknownValuesAndKeys(): void
    {
        self::assertFalse(S::apply([], ['useStock' => 'talvez'])['ok']);
        self::assertFalse(S::apply([], ['sellWithoutStock' => '1'])['ok']);
    }

    public function testRevertLineRestoresThePreviousState(): void
    {
        self::assertSame('--use-stock=default --show-out-of-stock=default', S::revertArguments(['domain' => 'x']));
        self::assertSame('--use-stock=0 --show-out-of-stock=1', S::revertArguments(['useStock' => false, 'showOutOfStock' => true]));
        $before = ['domain' => 'x'];
        $after = S::apply($before, ['useStock' => '1', 'showOutOfStock' => '1'])['settings'];
        self::assertSame($before, S::apply($after, ['useStock' => 'default', 'showOutOfStock' => 'default'])['settings']);
    }
}
