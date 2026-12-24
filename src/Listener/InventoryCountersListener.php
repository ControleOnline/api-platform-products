<?php

namespace ControleOnline\Listener;

use ControleOnline\Entity\Inventory;
use ControleOnline\Entity\Order;
use ControleOnline\Entity\OrderProduct;
use ControleOnline\Entity\People;
use ControleOnline\Service\Inventory\InventoryCountersService;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Psr\Log\LoggerInterface;

/**
 * What the "stock triggers" were expected to do (api-platform-products#84): after a flush that creates, changes or
 * removes order items, or changes an order (status, type), the sales / purchases / transit counters of the touched
 * products are recomputed. Never breaks the order flow: a failure is logged and the daily routine fixes it.
 */
final class InventoryCountersListener
{
    /** @var array<int, array<int, true>> company id => product ids */
    private array $pending = [];
    private bool $running = false;

    public function __construct(
        private readonly InventoryCountersService $counters,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        if ($this->running) {
            return;
        }
        try {
            $this->collect($event);
        } catch (\Throwable $exception) {
            $this->logger?->warning('inventory counters collect failed', ['error' => $exception->getMessage()]);
        }
    }

    private function collect(OnFlushEventArgs $event): void
    {
        $unit = $event->getObjectManager()->getUnitOfWork();
        $entities = [...$unit->getScheduledEntityInsertions(), ...$unit->getScheduledEntityUpdates(), ...$unit->getScheduledEntityDeletions()];
        foreach ($entities as $entity) {
            if ($entity instanceof OrderProduct) {
                $this->collectItem($entity, $unit->getEntityChangeSet($entity));
            } elseif ($entity instanceof Order && $entity->getId()) {
                $changes = $unit->getEntityChangeSet($entity);
                if (isset($changes['status']) || isset($changes['orderType'])) {
                    foreach ($entity->getOrderProducts() as $item) {
                        if ($item instanceof OrderProduct) {
                            $this->collectItem($item, []);
                        }
                    }
                }
            }
        }
    }

    public function postFlush(PostFlushEventArgs $event): void
    {
        if ($this->running || $this->pending === []) {
            return;
        }
        $pending = $this->pending;
        $this->pending = [];
        $this->running = true;
        try {
            foreach ($pending as $companyId => $products) {
                $this->counters->refresh((int) $companyId, false, array_keys($products));
            }
        } catch (\Throwable $exception) {
            $this->logger?->warning('inventory counters refresh failed', ['error' => $exception->getMessage()]);
        } finally {
            $this->running = false;
        }
    }

    /** @param array<string, array{0: mixed, 1: mixed}> $changes */
    private function collectItem(OrderProduct $item, array $changes): void
    {
        $productId = (int) ($item->getProduct()?->getId() ?? 0);
        if ($productId <= 0) {
            return;
        }
        $inventories = [$item->getInInventory(), $item->getOutInventory()];
        foreach (['inInventory', 'outInventory'] as $field) {
            if (isset($changes[$field][0])) {
                $inventories[] = $changes[$field][0];
            }
        }
        foreach ($inventories as $inventory) {
            if (!$inventory instanceof Inventory) {
                continue;
            }
            $people = $inventory->getPeople();
            if ($people instanceof People && $people->getId()) {
                $this->pending[(int) $people->getId()][$productId] = true;
            }
        }
    }
}
