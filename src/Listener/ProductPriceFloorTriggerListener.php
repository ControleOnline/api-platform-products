<?php

namespace ControleOnline\Listener;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\ProductPeople;
use ControleOnline\Service\AutoManage\AutoManageSettings;
use ControleOnline\Service\ProductAutoManageService;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Psr\Log\LoggerInterface;

/**
 * Triggers of the price floor (api-platform-products#26, owner order 2027-01-01): the floor is recalculated, only
 * for the affected product, when
 *  - a purchase NF-e item is confirmed (InvoiceTaxItem of api-platform-accounting, match_status "confirmed");
 *  - the supplier cost (product_people.cost_price) or the product real cost changes;
 * and for the whole company when a price component of the configuration changes (fee, tax, margin).
 * The recalculation stores the new range and dispatches ProductInventoryPriceRangeChangedEvent, so the single
 * Mercado Livre price routine (api-platform-integration#664) applies it to that product only. A failure here never
 * breaks the flush that triggered it (the NF-e confirmation is saved anyway; the daily routine recalculates).
 */
final class ProductPriceFloorTriggerListener
{
    /** Entity of api-platform-accounting; referenced by name so this module does not depend on it. */
    public const INVOICE_ITEM_CLASS = 'ControleOnline\\Entity\\InvoiceTaxItem';
    private const PRODUCT_COST_FIELDS = ['costPrice', 'costEstimated', 'costSource'];
    private const INVOICE_ITEM_FIELDS = ['matchStatus', 'product', 'unitPrice', 'discount', 'quantity', 'total'];

    /** @var array<int, array<int, true>|null> company id => product ids (null = every product) */
    private array $pending = [];
    private bool $running = false;

    public function __construct(
        private readonly ProductAutoManageService $autoManage,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    public function onFlush(OnFlushEventArgs $event): void
    {
        if ($this->running) {
            return;
        }
        $unit = $event->getObjectManager()->getUnitOfWork();
        $inserts = $unit->getScheduledEntityInsertions();
        foreach ([...$inserts, ...$unit->getScheduledEntityUpdates()] as $entity) {
            $isInsert = in_array($entity, $inserts, true);
            $changed = array_keys($unit->getEntityChangeSet($entity));
            if ($entity instanceof Product) {
                if (!$isInsert && self::productCostChanged($changed)) {
                    $this->add($entity->getCompany(), $entity);
                }
            } elseif ($entity instanceof ProductPeople) {
                if ($isInsert || in_array('costPrice', $changed, true)) {
                    $product = $entity->getProduct();
                    $this->add($product?->getCompany(), $product);
                }
            } elseif (is_a($entity, self::INVOICE_ITEM_CLASS)) {
                if (self::invoiceItemTriggers((string) $entity->getMatchStatus(), $changed, $isInsert)) {
                    $this->add($entity->getCompany(), $entity->getProduct());
                }
            } elseif (method_exists($entity, 'getConfigKey') && method_exists($entity, 'getPeople')) {
                if (self::configTriggers((string) $entity->getConfigKey())) {
                    $company = $entity->getPeople();
                    if ($company instanceof People && $company->getId()) {
                        $this->pending[(int) $company->getId()] = null;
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
            foreach ($pending as $companyId => $productIds) {
                try {
                    $company = $event->getObjectManager()->find(People::class, $companyId);
                    if ($company instanceof People) {
                        $this->autoManage->recalculate($company, true, $productIds === null ? null : array_keys($productIds));
                    }
                } catch (\Throwable $exception) {
                    $this->logger?->error('Price floor recalculation failed (#26)', ['company' => $companyId, 'products' => $productIds === null ? 'all' : array_keys($productIds), 'error' => $exception->getMessage()]);
                }
            }
        } finally {
            $this->running = false;
        }
    }

    /** A confirmed purchase NF-e item whose confirmation, product or cost changed in this flush. */
    public static function invoiceItemTriggers(string $matchStatus, array $changedFields, bool $isInsert): bool
    {
        if ($matchStatus !== 'confirmed') {
            return false;
        }

        return $isInsert || array_intersect($changedFields, self::INVOICE_ITEM_FIELDS) !== [];
    }

    public static function productCostChanged(array $changedFields): bool
    {
        return array_intersect($changedFields, self::PRODUCT_COST_FIELDS) !== [];
    }

    /** Config keys of the price components (fee, tax, margin) and the price automation switch. */
    public static function configTriggers(string $configKey): bool
    {
        $keys = array_map(static fn(string $name): string => AutoManageSettings::KEYS[$name], [...AutoManageSettings::PRICE_KEYS, 'priceEnabled']);

        return in_array($configKey, $keys, true);
    }

    private function add(?People $company, ?Product $product): void
    {
        if (!$company instanceof People || !$company->getId() || !$product instanceof Product || !$product->getId()) {
            return;
        }
        $companyId = (int) $company->getId();
        if (array_key_exists($companyId, $this->pending) && $this->pending[$companyId] === null) {
            return; // the whole company is already recalculated
        }
        $this->pending[$companyId][(int) $product->getId()] = true;
    }
}
