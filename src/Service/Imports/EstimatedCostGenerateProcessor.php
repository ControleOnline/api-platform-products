<?php

namespace ControleOnline\Service\Imports;

use ControleOnline\Service\ProductEstimatedCostJobService;

/** Params: pct?, app?, dry_run?. */
class EstimatedCostGenerateProcessor extends AbstractEstimatedCostProcessor
{
    public function getType(): string
    {
        return ProductEstimatedCostJobService::TYPE_GENERATE;
    }

    protected function run(int $companyId, array $params): array
    {
        return $this->service->generate(
            $companyId,
            isset($params['pct']) && $params['pct'] !== '' ? (float) $params['pct'] : null,
            isset($params['app']) && $params['app'] !== '' ? (string) $params['app'] : null,
            !empty($params['dry_run'])
        );
    }
}
