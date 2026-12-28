<?php

namespace ControleOnline\Service\Inventory;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The stock balance "trigger" (api-platform-products#87): moves product_inventory.available when an order closes
 * or is canceled. Until now only the Mercado Livre integration moved the balance (MercadoLivreStockService::moveStock),
 * so received purchases, counter sales, losses and transfers never changed it. Rules: StockMovementPlanner.
 *
 * Idempotent per order item, like the Mercado Livre marker: the move writes extra_data StockMovement/stock_moved on
 * the OrderProduct (JSON of the stocks and deltas really moved) in the same transaction as the balance update; the
 * cancellation writes StockMovement/stock_reverted and undoes exactly what stock_moved recorded. Items marked by
 * the Mercado Livre integration (MercadoLivre/stock_out_inventory) are never moved here.
 *
 * Plain DBAL on purpose: it runs from StockMovementListener::postFlush, where a new ORM flush would re-enter the
 * listeners.
 */
class StockMovementService
{
    public const CONTEXT = 'StockMovement';
    public const FIELD_MOVED = 'stock_moved';
    public const FIELD_REVERTED = 'stock_reverted';
    public const ENTITY = 'OrderProduct';

    private const MARKETPLACE_CONTEXT = 'MercadoLivre';
    private const MARKETPLACE_FIELD_OUT = 'stock_out_inventory';

    /** @var array<string, int> field name => extra_fields id */
    private array $fieldIds = [];

    public function __construct(private readonly EntityManagerInterface $manager)
    {
    }

    /** @param list<int> $itemIds @return array<string, mixed> */
    public function applyItems(array $itemIds, bool $dryRun = false): array
    {
        $itemIds = self::ids($itemIds);

        return $itemIds === []
            ? self::emptySummary($dryRun)
            : $this->apply('op.id IN (:ids)', ['ids' => $itemIds], ['ids' => ArrayParameterType::INTEGER], $dryRun);
    }

    /** @param list<int> $orderIds @return array<string, mixed> */
    public function applyOrders(array $orderIds, bool $dryRun = false): array
    {
        $orderIds = self::ids($orderIds);

        return $orderIds === []
            ? self::emptySummary($dryRun)
            : $this->apply('o.id IN (:ids)', ['ids' => $orderIds], ['ids' => ArrayParameterType::INTEGER], $dryRun);
    }

    /**
     * History of a company (stocks of the company on either side of the item), orders dated from $since on
     * (null = every date). Use --dry-run first: an old closed order that never moved the balance moves it now.
     *
     * @return array<string, mixed>
     */
    public function applyCompany(int $companyId, ?string $since, bool $dryRun = false): array
    {
        $inventories = 'SELECT id FROM inventory WHERE people_id = :company';
        $where = "(op.in_inventory_id IN ($inventories) OR op.out_inventory_id IN ($inventories))";
        $params = ['company' => $companyId];
        if ($since !== null) {
            $where .= ' AND o.order_date >= :since';
            $params['since'] = $since;
        }

        return $this->apply($where, $params, [], $dryRun) + ['company' => $companyId];
    }

    /** @param array<string, mixed> $params @param array<string, mixed> $types @return array<string, mixed> */
    private function apply(string $where, array $params, array $types, bool $dryRun): array
    {
        $summary = self::emptySummary($dryRun);
        $items = $this->items($where, $params, $types);
        $summary['items'] = count($items);
        if ($items === []) {
            return $summary;
        }
        $markers = $this->markers(array_map(static fn(array $item): int => (int) $item['id'], $items));

        foreach ($items as $item) {
            $id = (int) $item['id'];
            $marker = $markers[$id] ?? [];
            $moved = StockMovementPlanner::parseMarker($marker[self::FIELD_MOVED] ?? null);
            $decision = StockMovementPlanner::decide($item, $moved, isset($marker[self::FIELD_REVERTED]), isset($marker['marketplace']));
            if ($decision === null) {
                continue;
            }
            $deltas = $decision === StockMovementPlanner::MOVE ? StockMovementPlanner::deltas($item) : StockMovementPlanner::revertDeltas((array) $moved);
            if ($deltas === []) {
                $summary['skipped_no_inventory']++;
                continue;
            }
            if (!$dryRun && !$this->write($id, $decision, $deltas)) {
                continue;
            }
            $summary[$decision === StockMovementPlanner::MOVE ? 'moved' : 'reverted']++;
            $summary['changes'][] = [
                'order_product_id' => $id,
                'order_id' => (int) $item['order_id'],
                'order_type' => (string) $item['order_type'],
                'product_id' => (int) $item['product_id'],
                'action' => $decision,
                'deltas' => $deltas,
            ];
        }

        return $summary;
    }

    /**
     * Marker + balance in one transaction; the marker is claimed first so a concurrent run (listener and command,
     * two requests) cannot move the same item twice. False = someone else already did it.
     *
     * @param list<array{inventory: int, delta: float}> $deltas
     */
    private function write(int $itemId, string $decision, array $deltas): bool
    {
        $field = $decision === StockMovementPlanner::MOVE ? self::FIELD_MOVED : self::FIELD_REVERTED;
        $value = $decision === StockMovementPlanner::MOVE
            ? (string) json_encode(['moves' => $deltas, 'at' => date('c')])
            : date('c');
        $fieldId = $this->fieldId($field);
        $connection = $this->connection();

        $connection->beginTransaction();
        try {
            $taken = $connection->fetchOne(
                'SELECT id FROM extra_data WHERE extra_fields_id = :field AND entity_name = :entity AND entity_id = :id LIMIT 1 FOR UPDATE',
                ['field' => $fieldId, 'entity' => self::ENTITY, 'id' => (string) $itemId]
            );
            if ($taken !== false && $taken !== null) {
                $connection->rollBack();

                return false;
            }
            $connection->executeStatement(
                'INSERT INTO extra_data (extra_fields_id, entity_id, entity_name, data_value, source) VALUES (:field, :id, :entity, :value, :source)',
                ['field' => $fieldId, 'id' => (string) $itemId, 'entity' => self::ENTITY, 'value' => $value, 'source' => 'stock-movement']
            );
            foreach ($deltas as $delta) {
                $connection->executeStatement(
                    'INSERT INTO product_inventory (inventory_id, product_id, available, sales, purchases, transit, minimum, maximum)
                     SELECT :inventory, op.product_id, :delta, 0, 0, 0, 0, 0 FROM order_product op WHERE op.id = :item
                     ON DUPLICATE KEY UPDATE available = available + VALUES(available)',
                    ['inventory' => $delta['inventory'], 'delta' => $delta['delta'], 'item' => $itemId]
                );
            }
            $connection->commit();
        } catch (UniqueConstraintViolationException) {
            $connection->rollBack();

            return false;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        return true;
    }

    /** @param array<string, mixed> $params @param array<string, mixed> $types @return list<array<string, mixed>> */
    private function items(string $where, array $params, array $types): array
    {
        return $this->connection()->fetchAllAssociative(
            "SELECT op.id, op.order_id, op.order_product_id, op.product_id, op.quantity, op.in_inventory_id, op.out_inventory_id,
                    o.order_type, o.app, s.real_status, p.type AS product_type
             FROM order_product op
             INNER JOIN orders o ON o.id = op.order_id
             INNER JOIN status s ON s.id = o.status_id
             INNER JOIN product p ON p.id = op.product_id
             WHERE op.order_product_id IS NULL AND o.order_type IN (:orderTypes) AND s.real_status IN (:realStatuses)
               AND ($where)
             ORDER BY op.id",
            $params + ['orderTypes' => StockMovementPlanner::ORDER_TYPES, 'realStatuses' => StockMovementPlanner::REAL_STATUSES],
            $types + ['orderTypes' => ArrayParameterType::STRING, 'realStatuses' => ArrayParameterType::STRING]
        );
    }

    /**
     * @param list<int> $itemIds
     * @return array<int, array<string, string>> item id => [stock_moved => json, stock_reverted => date, marketplace => warehouse]
     */
    private function markers(array $itemIds): array
    {
        $out = [];
        foreach (array_chunk($itemIds, 1000) as $chunk) {
            $rows = $this->connection()->fetchAllAssociative(
                'SELECT ed.entity_id, ef.context, ef.field_name, ed.data_value
                 FROM extra_data ed INNER JOIN extra_fields ef ON ef.id = ed.extra_fields_id
                 WHERE ed.entity_name = :entity AND ed.entity_id IN (:ids)
                   AND ((ef.context = :context AND ef.field_name IN (:fields)) OR (ef.context = :marketplace AND ef.field_name = :marketplaceField))',
                [
                    'entity' => self::ENTITY,
                    'ids' => array_map('strval', $chunk),
                    'context' => self::CONTEXT,
                    'fields' => [self::FIELD_MOVED, self::FIELD_REVERTED],
                    'marketplace' => self::MARKETPLACE_CONTEXT,
                    'marketplaceField' => self::MARKETPLACE_FIELD_OUT,
                ],
                ['ids' => ArrayParameterType::STRING, 'fields' => ArrayParameterType::STRING]
            );
            foreach ($rows as $row) {
                $key = $row['context'] === self::MARKETPLACE_CONTEXT ? 'marketplace' : (string) $row['field_name'];
                $out[(int) $row['entity_id']][$key] = (string) $row['data_value'];
            }
        }

        return $out;
    }

    private function fieldId(string $field): int
    {
        if (isset($this->fieldIds[$field])) {
            return $this->fieldIds[$field];
        }
        $connection = $this->connection();
        $lookup = 'SELECT id FROM extra_fields WHERE context = :context AND field_name = :field AND field_type = :type ORDER BY id LIMIT 1';
        $params = ['context' => self::CONTEXT, 'field' => $field, 'type' => 'text'];
        $id = $connection->fetchOne($lookup, $params);
        if ($id === false || $id === null) {
            $connection->executeStatement(
                "INSERT INTO extra_fields (field_name, field_type, context, required, field_configs) VALUES (:field, :type, :context, 0, '{}')",
                $params
            );
            $id = $connection->fetchOne($lookup, $params);
        }

        return $this->fieldIds[$field] = (int) $id;
    }

    /** @param list<mixed> $ids @return list<int> */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    }

    /** @return array<string, mixed> */
    private static function emptySummary(bool $dryRun): array
    {
        return ['items' => 0, 'moved' => 0, 'reverted' => 0, 'skipped_no_inventory' => 0, 'dry_run' => $dryRun, 'changes' => []];
    }

    private function connection(): Connection
    {
        return $this->manager->getConnection();
    }
}
