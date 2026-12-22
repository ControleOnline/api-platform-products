<?php

namespace ControleOnline\Event;

/**
 * Dispatched when an "Avise-me quando chegar" request (api-platform-products#75) can be answered because the
 * product is sellable again. Messaging channels (e-mail, WhatsApp, push) listen to deliver the notice to the customer.
 */
final class ProductBackInStockEvent
{
    public function __construct(
        public readonly int $alertId,
        public readonly int $companyId,
        public readonly int $productId,
        public readonly string $productName,
        public readonly ?int $peopleId,
        public readonly ?string $name,
        public readonly ?string $email,
        public readonly ?string $phone,
    ) {}
}
