<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Service\Inventory\InventoryCountersService;

/**
 * Maintenance routine "products_auto_manage" (api-platform-products#27): enable it and give it a cron in the
 * "maintenance-routines" config of the main company (e.g. daily at 06:00). Per company it refreshes the estimated
 * product cost when the company turned it on (#48), recalculates the stock/price ranges of every stock and builds
 * the purchase drafts (one per supplier, plus "Fornecedor a definir"): an open draft of the routine is rebuilt
 * every day; a new one only when the configured purchase frequency is due (weekly by default,
 * config auto-purchase-frequency).
 */
class ProductAutoManageRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'products_auto_manage';

    public function __construct(
        private ProductAutoManageService $autoManageService,
        private ProductCostEstimateService $costEstimateService,
        private ?InventoryCountersService $counters = null,
        private ?ProductEstimatedCostService $estimatedPurchases = null,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'Auto gestão de estoque e preço';
    }

    public function description(): string
    {
        return 'Atualiza o custo estimado (quando ligado), recalcula estoque mínimo/máximo e preço mínimo/máximo de cada '
            . 'estoque pelas vendas e gera os pedidos de compra (rascunho, por fornecedor ou "Fornecedor a definir").';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->autoManageService->getManagedCompanies() as $company) {
            $summary[(string) $company->getId()] = $this->runCompany($company);
        }

        return $summary;
    }

    /** One company; $forcePurchase ignores the purchase frequency; $dispatchPrices = false stores the price ranges without sending them. */
    public function runCompany(People $company, bool $forcePurchase = false, bool $dispatchPrices = true): array
    {
        try {
            $companyId = (int) $company->getId();
            // Order counters first (#84): the purchase need reads the open purchases and transfers.
            $counters = $this->counters?->refresh($companyId);
            if (is_array($counters)) {
                unset($counters['changes']);
            }

            return [
                'counters' => $counters,
                // Estimated bookkeeping purchases (cost = % of the sale) follow the new sales every day (#84).
                'estimated_purchases' => $this->estimatedPurchases?->refreshIfGenerated($companyId),
                'cost_estimate' => $this->costEstimateService->refresh($companyId),
                'recalculate' => $this->autoManageService->recalculate($company, $dispatchPrices),
                'purchase_orders' => $this->autoManageService->generatePurchaseOrders($company, $forcePurchase),
            ];
        } catch (\Throwable $exception) {
            return ['success' => false, 'error' => $exception->getMessage()];
        }
    }
}
