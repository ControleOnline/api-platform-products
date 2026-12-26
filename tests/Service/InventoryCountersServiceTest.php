<?php

namespace ControleOnline\Products\Tests\Service;

use ControleOnline\Service\Inventory\InventoryCountersService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** api-platform-products#84: order counters of the stocks, written only when they change. */
class InventoryCountersServiceTest extends TestCase
{
    public function testWritesOnlyChangedCountersAndInsertsMissingRows(): void
    {
        $statements = [];
        $connection = $this->connection(
            sales: [['inventory_id' => 20, 'product_id' => 7, 'qty' => '3']],
            purchases: [['inventory_id' => 18, 'product_id' => 9, 'qty' => '5']],
            transit: [],
            current: [
                ['id' => 1, 'inventory_id' => 20, 'product_id' => 7, 'sales' => '0', 'purchases' => '0', 'transit' => '0'],
                ['id' => 2, 'inventory_id' => 18, 'product_id' => 7, 'sales' => '0', 'purchases' => '0', 'transit' => '0'],
                ['id' => 3, 'inventory_id' => 18, 'product_id' => 8, 'sales' => '2', 'purchases' => '0', 'transit' => '0'],
            ],
            statements: $statements,
        );

        $summary = (new InventoryCountersService($this->manager($connection)))->refresh(1);

        self::assertSame(3, $summary['rows']);
        self::assertSame(2, $summary['changed']);
        self::assertSame(1, $summary['inserted']);
        self::assertCount(3, $statements);
        self::assertStringStartsWith('UPDATE product_inventory', $statements[0][0]);
        self::assertSame(['id' => 1, 'sales' => 3.0, 'purchases' => 0.0, 'transit' => 0.0], $statements[0][1]);
        self::assertSame(['id' => 3, 'sales' => 0.0, 'purchases' => 0.0, 'transit' => 0.0], $statements[1][1]);
        self::assertStringStartsWith('INSERT INTO product_inventory', $statements[2][0]);
        self::assertSame(['inventory_id' => 18, 'product_id' => 9, 'sales' => 0.0, 'purchases' => 5.0, 'transit' => 0.0], $statements[2][1]);
    }

    public function testManualDraftWithNullInformationsStaysInPurchases(): void
    {
        $sqls = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static function (string $sql) use (&$sqls): array {
                $sqls[] = $sql;

                return [];
            }
        );

        (new InventoryCountersService($this->manager($connection)))->refresh(1, true);

        $purchase = current(array_filter($sqls, static fn(string $sql): bool => str_contains($sql, "order_type = 'purchase'")));
        self::assertStringContainsString("COALESCE(o.other_informations, '') LIKE :auto", $purchase);
    }

    public function testOpenTransferOutReservesTheUnitsInTheOriginStock(): void
    {
        $statements = [];
        $connection = $this->connection(
            sales: [['inventory_id' => 18, 'product_id' => 7, 'qty' => '1']],
            purchases: [],
            transit: [['inventory_id' => 20, 'product_id' => 7, 'qty' => '8']],
            current: [],
            statements: $statements,
            transferOut: [['inventory_id' => 18, 'product_id' => 7, 'qty' => '8']],
        );

        (new InventoryCountersService($this->manager($connection)))->refresh(1);

        $byInventory = [];
        foreach ($statements as [$sql, $params]) {
            $byInventory[$params['inventory_id']] = $params;
        }
        // Loja (18): 1 sold + 8 going to Full = 9 reserved; Full (20): 8 in transit.
        self::assertSame(9.0, $byInventory[18]['sales']);
        self::assertSame(0.0, $byInventory[18]['transit']);
        self::assertSame(8.0, $byInventory[20]['transit']);
        self::assertSame(0.0, $byInventory[20]['sales']);
    }

    /** Paid Mercado Livre sales are "closed" since integration#349 and still count in sales until shipped. */
    public function testPaidMercadoLivreSaleStillCountsInSales(): void
    {
        $calls = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$calls): array {
                $calls[] = [$sql, $params];

                return [];
            }
        );

        (new InventoryCountersService($this->manager($connection)))->refresh(1, true);

        [$sql, $params] = current(array_filter($calls, static fn(array $call): bool => str_contains($call[0], "order_type = 'sale'")));
        self::assertStringContainsString("o.app = 'MercadoLivre' AND s.real_status = 'closed' AND s.status IN (:mlWaiting)", $sql);
        self::assertSame(['paid', 'ready to ship'], $params['mlWaiting']);
    }

    public function testDryRunWritesNothing(): void
    {
        $statements = [];
        $connection = $this->connection(
            sales: [['inventory_id' => 20, 'product_id' => 7, 'qty' => '1']],
            purchases: [],
            transit: [],
            current: [['id' => 1, 'inventory_id' => 20, 'product_id' => 7, 'sales' => '0', 'purchases' => '0', 'transit' => '0']],
            statements: $statements,
        );

        $summary = (new InventoryCountersService($this->manager($connection)))->refresh(1, true);

        self::assertSame(1, $summary['changed']);
        self::assertTrue($summary['dry_run']);
        self::assertSame([], $statements);
    }

    public function testEmptyProductListDoesNothing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('fetchAllAssociative');

        $summary = (new InventoryCountersService($this->manager($connection)))->refresh(1, false, []);

        self::assertSame(0, $summary['rows']);
    }

    private function connection(array $sales, array $purchases, array $transit, array $current, array &$statements, array $transferOut = []): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static function (string $sql) use ($sales, $purchases, $transit, $current, $transferOut): array {
                return match (true) {
                    str_contains($sql, "order_type = 'sale'") => $sales,
                    str_contains($sql, "order_type = 'purchase'") => $purchases,
                    str_contains($sql, "order_type = 'transfer'") && str_contains($sql, 'op.out_inventory_id AS inventory_id') => $transferOut,
                    str_contains($sql, "order_type = 'transfer'") => $transit,
                    default => $current,
                };
            }
        );
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$statements): int {
                $statements[] = [trim($sql), $params];

                return 1;
            }
        );

        return $connection;
    }

    private function manager(Connection $connection): EntityManagerInterface
    {
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);

        return $manager;
    }
}
