<?php

namespace ControleOnline\Listener;

use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderProduct;
use ControleOnline\Service\Inventory\StockMovementService;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Psr\Log\LoggerInterface;

/**
 * The stock balance "trigger" (api-platform-products#87): after a flush that changes the status of an order, or adds
 * items to one, StockMovementService moves the balance of those items (closed = move, canceled = revert).
 *
 * Only status changes and new items are watched on purpose: editing an old closed order that never moved the balance
 * (before #87) must not move it now; history is reprocessed only by products:inventory:movements. Never breaks the
 * order flow: a failure is logged and the command can redo it (idempotent).
 */
final class StockMovementListener
{
    /** @var array<int, OrderProduct> new items (ids exist only after the flush) */
    private array $items = [];
    /** @var array<int, true> order ids whose status changed */
    private array $orders = [];
    private bool $running = false;

    public function __construct(
        private readonly StockMovementService $movements,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        if ($this->running) {
            return;
        }
        try {
            $unit = $event->getObjectManager()->getUnitOfWork();
            foreach ($unit->getScheduledEntityInsertions() as $entity) {
                if ($entity instanceof OrderProduct) {
                    $this->items[spl_object_id($entity)] = $entity;
                }
            }
            foreach ($unit->getScheduledEntityUpdates() as $entity) {
                if ($entity instanceof Order && $entity->getId() && isset($unit->getEntityChangeSet($entity)['status'])) {
                    $this->orders[(int) $entity->getId()] = true;
                }
            }
        } catch (\Throwable $exception) {
            $this->logger?->warning('stock movement collect failed', ['error' => $exception->getMessage()]);
        }
    }

    public function postFlush(PostFlushEventArgs $event): void
    {
        if ($this->running || ($this->items === [] && $this->orders === [])) {
            return;
        }
        $itemIds = [];
        foreach ($this->items as $item) {
            if ($item->getId()) {
                $itemIds[] = (int) $item->getId();
            }
        }
        $orderIds = array_keys($this->orders);
        $this->items = [];
        $this->orders = [];
        $this->running = true;
        try {
            $this->movements->applyOrders($orderIds);
            $this->movements->applyItems($itemIds);
        } catch (\Throwable $exception) {
            $this->logger?->warning('stock movement failed', ['error' => $exception->getMessage(), 'orders' => $orderIds, 'items' => $itemIds]);
        } finally {
            $this->running = false;
        }
    }
}
