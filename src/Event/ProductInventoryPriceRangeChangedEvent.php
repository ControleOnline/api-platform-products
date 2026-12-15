<?php

namespace ControleOnline\Event;

/**
 * Dispatched after the auto management stored a new price range on stocks with auto_manage_price on
 * (api-platform-products#27). Channel integrations (e.g. Mercado Livre pricing automation,
 * api-platform-integration#167) listen to push the range to the marketplace.
 */
final class ProductInventoryPriceRangeChangedEvent
{
    /** @param list<int> $productInventoryIds */
    public function __construct(
        public readonly int $companyId,
        public readonly array $productInventoryIds,
    ) {}
}
