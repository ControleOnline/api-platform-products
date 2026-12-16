<?php

namespace ControleOnline\Service\Imports;

use ControleOnline\Service\ProductEstimatedCostJobService;
use ControleOnline\Service\ProductEstimatedCostService;

/** Params: csv ("sku;custo" sheet) and/or costs [{sku, cost}], dry_run?. */
class EstimatedCostApplyProcessor extends AbstractEstimatedCostProcessor
{
    public function getType(): string
    {
        return ProductEstimatedCostJobService::TYPE_APPLY;
    }

    protected function run(int $companyId, array $params): array
    {
        $rows = isset($params['csv']) ? ProductEstimatedCostService::parseCsv((string) $params['csv']) : [];
        foreach ((array) ($params['costs'] ?? []) as $row) {
            if (is_array($row)) {
                $rows[] = [(string) ($row['sku'] ?? ''), $row['cost'] ?? null];
            }
        }
        if ($rows === []) {
            return ['error' => 'Nenhuma linha sku;custo recebida'];
        }

        return $this->service->applyRealCosts($companyId, $rows, !empty($params['dry_run']));
    }
}
