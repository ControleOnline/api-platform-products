<?php

namespace ControleOnline\Products\Tests\Service;

use ControleOnline\Service\Inventory\StockMovementService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/** api-platform-products#87: balance movement by order status, idempotent per order item. */
class StockMovementServiceTest extends TestCase
{
    public function testReceivedPurchaseIncreasesTheBalanceOnceWithItsMarker(): void
    {
        $statements = [];
        $service = $this->service([self::row(1, 'purchase', 'closed')], [], $statements);

        $summary = $service->applyOrders([500]);

        self::assertSame(1, $summary['moved']);
        self::assertCount(2, $statements);
        self::assertStringStartsWith('INSERT INTO extra_data', $statements[0][0]);
        self::assertSame(7, $statements[0][1]['field']);
        self::assertSame('1', $statements[0][1]['id']);
        // JSON decodes 3.0 as int 3: compare by value.
        self::assertEquals([['inventory' => 18, 'delta' => 3]], json_decode($statements[0][1]['value'], true)['moves']);
        self::assertStringContainsString('available = available + VALUES(available)', $statements[1][0]);
        self::assertSame(['inventory' => 18, 'delta' => 3.0, 'item' => 1], $statements[1][1]);
    }

    public function testAlreadyMovedItemDoesNotMoveAgain(): void
    {
        $statements = [];
        $markers = [['entity_id' => '1', 'context' => 'StockMovement', 'field_name' => 'stock_moved', 'data_value' => '{"moves":[{"inventory":18,"delta":3}]}']];
        $summary = $this->service([self::row(1, 'purchase', 'closed')], $markers, $statements)->applyOrders([500]);

        self::assertSame(0, $summary['moved']);
        self::assertSame([], $statements);
    }

    public function testCancellationRevertsExactlyWhatWasMoved(): void
    {
        $statements = [];
        $markers = [['entity_id' => '1', 'context' => 'StockMovement', 'field_name' => 'stock_moved', 'data_value' => '{"moves":[{"inventory":18,"delta":3}]}']];
        // The item quantity changed to 5 after the move: the revert still takes out the 3 that entered.
        $summary = $this->service([self::row(1, 'purchase', 'canceled', ['quantity' => '5'])], $markers, $statements)->applyOrders([500]);

        self::assertSame(1, $summary['reverted']);
        self::assertStringStartsWith('INSERT INTO extra_data', $statements[0][0]);
        self::assertNull(json_decode($statements[0][1]['value'], true), 'stock_reverted holds the date, not JSON');
        self::assertSame(['inventory' => 18, 'delta' => -3.0, 'item' => 1], $statements[1][1]);
    }

    public function testMercadoLivreItemsAreLeftToTheIntegration(): void
    {
        $statements = [];
        $markers = [['entity_id' => '2', 'context' => 'MercadoLivre', 'field_name' => 'stock_out_inventory', 'data_value' => '20']];
        $summary = $this->service(
            [self::row(1, 'sale', 'closed', ['app' => 'MercadoLivre']), self::row(2, 'sale', 'closed', ['app' => 'Manual'])],
            $markers,
            $statements
        )->applyOrders([500]);

        self::assertSame(0, $summary['moved']);
        self::assertSame([], $statements);
    }

    public function testClosedTransferMovesOriginAndDestination(): void
    {
        $statements = [];
        $this->service([self::row(1, 'transfer', 'closed')], [], $statements)->applyOrders([500]);

        self::assertSame(['inventory' => 20, 'delta' => -3.0, 'item' => 1], $statements[1][1]);
        self::assertSame(['inventory' => 18, 'delta' => 3.0, 'item' => 1], $statements[2][1]);
    }

    public function testDryRunWritesNothing(): void
    {
        $statements = [];
        $summary = $this->service([self::row(1, 'sale', 'closed'), self::row(2, 'loss', 'closed')], [], $statements)->applyOrders([500], true);

        self::assertSame(2, $summary['moved']);
        self::assertTrue($summary['dry_run']);
        self::assertSame([], $statements);
    }

    public function testItemClaimedByAConcurrentRunIsSkipped(): void
    {
        $statements = [];
        $summary = $this->service([self::row(1, 'purchase', 'closed')], [], $statements, claimed: true)->applyOrders([500]);

        self::assertSame(0, $summary['moved']);
        self::assertSame([], $statements);
    }

    public function testEmptyIdsDoNothing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('fetchAllAssociative');

        self::assertSame(0, (new StockMovementService($this->manager($connection)))->applyItems([0, -1])['items']);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param list<array<string, mixed>> $markers
     * @param list<array{0: string, 1: array<string, mixed>}> $statements
     */
    private function service(array $items, array $markers, array &$statements, bool $claimed = false): StockMovementService
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static fn(string $sql): array => str_contains($sql, 'FROM extra_data ed') ? $markers : $items
        );
        $connection->method('fetchOne')->willReturnCallback(
            static fn(string $sql): mixed => str_contains($sql, 'FOR UPDATE') ? ($claimed ? 99 : false) : 7
        );
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$statements): int {
                $statements[] = [$sql, $params];

                return 1;
            }
        );

        return new StockMovementService($this->manager($connection));
    }

    private function manager(Connection $connection): EntityManagerInterface
    {
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);

        return $manager;
    }

    /** @param array<string, mixed> $extra @return array<string, mixed> */
    private static function row(int $id, string $type, string $realStatus, array $extra = []): array
    {
        return $extra + [
            'id' => $id,
            'order_id' => 500,
            'order_product_id' => null,
            'product_id' => 7,
            'quantity' => '3',
            'in_inventory_id' => 18,
            'out_inventory_id' => 20,
            'order_type' => $type,
            'app' => null,
            'real_status' => $realStatus,
            'product_type' => 'product',
        ];
    }
}
