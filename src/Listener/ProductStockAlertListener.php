<?php

namespace ControleOnline\Listener;

use ControleOnline\Entity\Product;
use ControleOnline\Entity\ProductInventory;
use ControleOnline\Service\ProductStockAlertService;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;

/**
 * Stock came in / product changed: hands the waiting "Avise-me quando chegar" rows (integration table,
 * api-platform-products#75) of those products to Messenger. No worker of its own.
 */
final class ProductStockAlertListener
{
    /** @var array<int, true> */
    private array $productIds = [];

    public function __construct(private ProductStockAlertService $alerts) {}

    public function onFlush(OnFlushEventArgs $event): void
    {
        $unit = $event->getObjectManager()->getUnitOfWork();
        foreach ([...$unit->getScheduledEntityInsertions(), ...$unit->getScheduledEntityUpdates()] as $entity) {
            $product = match (true) {
                $entity instanceof ProductInventory => $entity->getProduct(),
                $entity instanceof Product => $entity,
                default => null,
            };
            if ($product instanceof Product && $product->getId()) {
                $this->productIds[(int) $product->getId()] = true;
            }
        }
    }

    public function postFlush(PostFlushEventArgs $event): void
    {
        if ($this->productIds === []) {
            return;
        }
        $ids = array_keys($this->productIds);
        $this->productIds = [];
        $this->alerts->releaseForProducts($ids);
    }
}
