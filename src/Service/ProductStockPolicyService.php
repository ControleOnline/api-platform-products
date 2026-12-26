<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Inventory;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\ProductShowcase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stock rules of the storefront/menu (api-platform-products#75).
 *
 * - use stock: store (showcase.settings.useStock) with a per-product exception (product.use_stock). Without stock
 *   control only the active/inactive status of the product matters.
 * - sell without stock: company (config product-sell-without-stock) with a per-product exception.
 * - show without stock: store (showcase.settings.showOutOfStock) with a per-product exception. Shown = grey, no
 *   purchase, "Avise-me quando chegar"; not shown = hidden.
 * - sellable balance: the company chooses which own stock locations count (config product-sellable-inventory-ids;
 *   a showcase linked to locations, api-platform-products#25, wins). Marketplace fulfillment (ML Full) never counts.
 */
class ProductStockPolicyService
{
    public const CONFIG_SELL_WITHOUT_STOCK = 'product-sell-without-stock';
    public const CONFIG_SELLABLE_INVENTORY_IDS = 'product-sellable-inventory-ids';
    public const SETTING_USE_STOCK = 'useStock';
    public const SETTING_SHOW_OUT_OF_STOCK = 'showOutOfStock';

    /** @var array<string, int[]> */
    private array $inventoryIdsCache = [];

    public function __construct(
        private EntityManagerInterface $manager,
        private ConfigService $configService,
    ) {}

    /**
     * Pure inheritance rule: product exception > store/company setting > default.
     *
     * @return array{useStock: bool, sellWithoutStock: bool, showOutOfStock: bool}
     */
    public static function resolveFlags(
        ?bool $productUseStock,
        ?bool $productSellWithoutStock,
        ?bool $productShowOutOfStock,
        ?bool $storeUseStock,
        ?bool $companySellWithoutStock,
        ?bool $storeShowOutOfStock
    ): array {
        return [
            'useStock' => $productUseStock ?? $storeUseStock ?? false,
            'sellWithoutStock' => $productSellWithoutStock ?? $companySellWithoutStock ?? false,
            'showOutOfStock' => $productShowOutOfStock ?? $storeShowOutOfStock ?? true,
        ];
    }

    public static function toBool(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value)) {
            $value = trim($value, " \t\n\r\"'");
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    /** Whether the store/showcase (or this product) explicitly opted in/out of stock control. */
    public function hasExplicitStockRule(Product $product, ?ProductShowcase $showcase): bool
    {
        return $product->getUseStock() !== null
            || ($showcase instanceof ProductShowcase
                && array_key_exists(self::SETTING_USE_STOCK, (array) $showcase->getSettings()));
    }

    /**
     * @return array{useStock: bool, sellWithoutStock: bool, showOutOfStock: bool}
     */
    public function resolveProductFlags(Product $product, ?ProductShowcase $showcase, People $company): array
    {
        return $this->flagsFor(
            $product->getUseStock(),
            $product->getSellWithoutStock(),
            $product->getShowOutOfStock(),
            $showcase,
            $this->companySellWithoutStock($company)
        );
    }

    /**
     * Policy of one product for the catalog payload and the cart guard.
     *
     * @return array<string, mixed>
     */
    public function evaluate(Product $product, ?ProductShowcase $showcase, People $company): array
    {
        $flags = $this->resolveProductFlags($product, $showcase, $company);
        $available = null;
        if ($flags['useStock']) {
            $ids = $this->sellableInventoryIds($company, $showcase);
            $available = $this->availableByProduct([(int) $product->getId()], $ids)[(int) $product->getId()] ?? 0.0;
        }
        $outOfStock = $flags['useStock'] && $available <= 0;

        return $flags + [
            'available' => $available,
            'outOfStock' => $outOfStock,
            'purchasable' => $product->isActive() && (!$outOfStock || $flags['sellWithoutStock']),
            'notifyWhenAvailable' => $outOfStock && !$flags['sellWithoutStock'],
        ];
    }

    /** Cart guard: throws when the product cannot be bought in this quantity. */
    public function assertPurchasable(Product $product, ?ProductShowcase $showcase, People $company, float $quantity): void
    {
        $flags = $this->resolveProductFlags($product, $showcase, $company);
        if (!$flags['useStock'] || $flags['sellWithoutStock']) {
            return;
        }

        $ids = $this->sellableInventoryIds($company, $showcase);
        $available = $this->availableByProduct([(int) $product->getId()], $ids)[(int) $product->getId()] ?? 0.0;
        if ($available < $quantity) {
            throw new \InvalidArgumentException(sprintf('Estoque insuficiente para %s.', $product->getProduct()));
        }
    }

    /**
     * Products of the company that must disappear from the storefront: stock controlled, no balance, cannot be sold
     * without stock and not set to be shown without stock.
     *
     * @return int[]
     */
    public function hiddenProductIds(People $company, ?ProductShowcase $showcase): array
    {
        $rows = $this->manager->getConnection()->fetchAllAssociative(
            'SELECT id, use_stock, sell_without_stock, show_out_of_stock FROM product WHERE company_id = ? AND active = 1',
            [$company->getId()]
        );
        $companySell = $this->companySellWithoutStock($company);
        $candidates = [];
        foreach ($rows as $row) {
            $flags = $this->flagsFor(
                self::toBool($row['use_stock']),
                self::toBool($row['sell_without_stock']),
                self::toBool($row['show_out_of_stock']),
                $showcase,
                $companySell
            );
            if ($flags['useStock'] && !$flags['sellWithoutStock'] && !$flags['showOutOfStock']) {
                $candidates[] = (int) $row['id'];
            }
        }
        if ($candidates === []) {
            return [];
        }

        $available = $this->availableByProduct($candidates, $this->sellableInventoryIds($company, $showcase));

        return array_values(array_filter(
            $candidates,
            static fn(int $id): bool => ($available[$id] ?? 0.0) <= 0
        ));
    }

    /**
     * Stock locations that count in the sellable balance. Fulfillment (ML Full) and locations of other companies
     * never count.
     *
     * @return int[]
     */
    public function sellableInventoryIds(People $company, ?ProductShowcase $showcase = null): array
    {
        $cacheKey = (int) $company->getId() . ':' . ($showcase instanceof ProductShowcase ? (int) $showcase->getId() : 0);

        return $this->inventoryIdsCache[$cacheKey] ??= $this->loadSellableInventoryIds($company, $showcase);
    }

    /** @return int[] */
    private function loadSellableInventoryIds(People $company, ?ProductShowcase $showcase): array
    {
        $own = [];
        foreach ($this->manager->getRepository(Inventory::class)->findBy(['people' => $company]) as $inventory) {
            if ($inventory instanceof Inventory && !$inventory->isFulfillment() && !$inventory->isDropshipping()) {
                $own[(int) $inventory->getId()] = $inventory;
            }
        }

        if ($showcase instanceof ProductShowcase && !$showcase->getInventories()->isEmpty()) {
            $linked = [];
            foreach ($showcase->getInventories() as $inventory) {
                if ($inventory instanceof Inventory && !$inventory->isFulfillment() && !$inventory->isDropshipping()) {
                    $linked[] = (int) $inventory->getId();
                }
            }
            if ($linked !== []) {
                return $linked;
            }
        }

        $configured = $this->configService->getConfig($company, self::CONFIG_SELLABLE_INVENTORY_IDS, true);
        if (is_array($configured) && $configured !== []) {
            $ids = array_values(array_filter(
                array_map('intval', $configured),
                static fn(int $id): bool => isset($own[$id])
            ));
            if ($ids !== []) {
                return $ids;
            }
        }

        return array_keys($own);
    }

    /**
     * @param int[] $productIds
     * @param int[] $inventoryIds
     *
     * @return array<int, float>
     */
    public function availableByProduct(array $productIds, array $inventoryIds): array
    {
        if ($productIds === [] || $inventoryIds === []) {
            return [];
        }

        $rows = $this->manager->getConnection()->fetchAllAssociative(
            'SELECT product_id, SUM(GREATEST(0, available + purchases + transit - sales)) AS balance
             FROM product_inventory
             WHERE product_id IN (' . implode(',', array_map('intval', $productIds)) . ')
               AND inventory_id IN (' . implode(',', array_map('intval', $inventoryIds)) . ')
             GROUP BY product_id'
        );

        $balances = [];
        foreach ($rows as $row) {
            $balances[(int) $row['product_id']] = (float) $row['balance'];
        }

        return $balances;
    }

    private function companySellWithoutStock(People $company): ?bool
    {
        return self::toBool($this->configService->getConfig($company, self::CONFIG_SELL_WITHOUT_STOCK));
    }

    /**
     * @return array{useStock: bool, sellWithoutStock: bool, showOutOfStock: bool}
     */
    private function flagsFor(
        ?bool $useStock,
        ?bool $sellWithoutStock,
        ?bool $showOutOfStock,
        ?ProductShowcase $showcase,
        ?bool $companySellWithoutStock
    ): array {
        $settings = $showcase instanceof ProductShowcase ? (array) $showcase->getSettings() : [];

        return self::resolveFlags(
            $useStock,
            $sellWithoutStock,
            $showOutOfStock,
            self::toBool($settings[self::SETTING_USE_STOCK] ?? null),
            $companySellWithoutStock,
            self::toBool($settings[self::SETTING_SHOW_OUT_OF_STOCK] ?? null)
        );
    }
}
