<?php

namespace ControleOnline\Service\Imports;

use ControleOnline\Entity\Import;
use ControleOnline\Entity\People;
use ControleOnline\Service\ProductEstimatedCostJobService;
use ControleOnline\Service\ProductEstimatedCostService;
use Doctrine\ORM\EntityManagerInterface;

/** Runs a queued estimated-purchases job and stores its result as JSON in the feedback (api-platform-products#38). */
abstract class AbstractEstimatedCostProcessor implements ImportProcessorInterface
{
    public function __construct(
        protected readonly EntityManagerInterface $entityManager,
        protected readonly ProductEstimatedCostService $service,
    ) {}

    abstract protected function run(int $companyId, array $params): array;

    public function process(Import $import): void
    {
        $company = $import->getPeople();
        if (!$company instanceof People) {
            throw new \RuntimeException('Job sem empresa.');
        }
        $startedAt = date(DATE_ATOM);
        try {
            $result = $this->run((int) $company->getId(), ProductEstimatedCostJobService::params($import));
        } catch (\Throwable $exception) {
            $this->store($import, ['error' => $exception->getMessage(), 'started_at' => $startedAt, 'finished_at' => date(DATE_ATOM)]);
            throw $exception;
        }
        $this->store($import, $result + ['started_at' => $startedAt, 'finished_at' => date(DATE_ATOM)]);
        if (isset($result['error'])) {
            throw new \RuntimeException((string) $result['error']);
        }
    }

    public function getExampleCsv(): array
    {
        return [];
    }

    private function store(Import $import, array $result): void
    {
        if (!$this->entityManager->isOpen()) {
            return;
        }
        $import = $this->entityManager->contains($import) ? $import : $this->entityManager->find(Import::class, $import->getId());
        if (!$import instanceof Import) {
            return;
        }
        $import->setFeedback((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
        $this->entityManager->persist($import);
        $this->entityManager->flush();
    }
}
