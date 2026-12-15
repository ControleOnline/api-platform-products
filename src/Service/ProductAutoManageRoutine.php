<?php

namespace ControleOnline\Service;

/**
 * Maintenance routine "products_auto_manage" (api-platform-products#27): enable it and give it a cron in the
 * "maintenance-routines" config of the main company (e.g. daily at 06:00). Per company it recalculates the
 * stock/price ranges of every stock and, when the configured purchase frequency is due (weekly by default,
 * config auto-purchase-frequency), creates the automatic purchase orders as drafts.
 */
class ProductAutoManageRoutine implements MaintenanceRoutineInterface
{
    public const KEY = 'products_auto_manage';

    public function __construct(private ProductAutoManageService $autoManageService) {}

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
        return 'Recalcula estoque mínimo/máximo e preço mínimo/máximo de cada estoque pelas vendas e gera os pedidos '
            . 'de compra (rascunho, por fornecedor) na periodicidade configurada.';
    }

    public function run(): array
    {
        $summary = [];
        foreach ($this->autoManageService->getManagedCompanies() as $company) {
            $key = (string) $company->getId();
            try {
                $summary[$key] = [
                    'recalculate' => $this->autoManageService->recalculate($company),
                    'purchase_orders' => $this->autoManageService->generatePurchaseOrders($company),
                ];
            } catch (\Throwable $exception) {
                $summary[$key] = ['success' => false, 'error' => $exception->getMessage()];
            }
        }

        return $summary;
    }
}
