<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Import;
use ControleOnline\Entity\People;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Queue of the estimated purchases (api-platform-products#38): the request records the parameters in a JSON
 * file and an Import row in "open"; the imports worker (import:start) runs it and stores the result as JSON in
 * the feedback. Same format as the integration jobs (api-platform-integration#176), so both screens read it.
 */
class ProductEstimatedCostJobService
{
    public const TYPE_GENERATE = 'estimated_costs_generate';
    public const TYPE_APPLY = 'estimated_costs_apply';
    public const TYPES = [self::TYPE_GENERATE, self::TYPE_APPLY];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FileService $fileService,
        private readonly StatusService $statusService,
    ) {}

    public function enqueue(People $company, string $type, array $params, ?People $createdBy = null): array
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('unknown_job_type');
        }
        foreach ($this->list($company, 5) as $job) {
            if (in_array($job['state'], ['queued', 'processing'], true)) {
                return $job + ['already_queued' => true];
            }
        }

        $file = $this->fileService->addFile(
            $company,
            (string) json_encode(['type' => $type, 'params' => $params], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'import',
            sprintf('%s-%s.json', $type, date('YmdHis')),
            'text',
            'json'
        );
        $import = new Import();
        $import->setImportType($type);
        // imports.file_format is an enum('csv','xml') in the tenants.
        $import->setFileFormat('csv');
        $import->setFile($file);
        $import->setPeople($company);
        $import->setCreatedBy($createdBy);
        $import->setStatus($this->statusService->discoveryStatus('open', 'open', 'integration'));
        $this->entityManager->persist($import);
        $this->entityManager->flush();

        return $this->describe($import);
    }

    /** @return list<array> newest first */
    public function list(People $company, int $limit = 20): array
    {
        $imports = $this->entityManager->getRepository(Import::class)->findBy(
            ['people' => $company, 'importType' => self::TYPES],
            ['id' => 'DESC'],
            max(1, min($limit, 100))
        );

        return array_map(fn (Import $import): array => $this->describe($import), $imports);
    }

    public function find(People $company, int $id): ?array
    {
        $import = $this->entityManager->getRepository(Import::class)->findOneBy(['id' => $id, 'people' => $company]);

        return $import instanceof Import && in_array($import->getImportType(), self::TYPES, true) ? $this->describe($import) : null;
    }

    public static function params(Import $import): array
    {
        $content = $import->getFile()?->getContent();
        $decoded = is_string($content) ? json_decode($content, true) : null;

        return is_array($decoded['params'] ?? null) ? $decoded['params'] : [];
    }

    public function describe(Import $import): array
    {
        $realStatus = strtolower((string) $import->getStatus()?->getRealStatus());
        $status = strtolower((string) $import->getStatus()?->getStatus());
        $state = match (true) {
            $realStatus === 'open' => 'queued',
            in_array($status, ['processing', 'error', 'done'], true) => $status,
            default => $status ?: 'queued',
        };
        $feedback = $import->getFeedback();
        $result = is_string($feedback) ? json_decode($feedback, true) : null;

        return [
            'id' => $import->getId(),
            'type' => $import->getImportType(),
            'state' => $state,
            'queued_at' => $import->getUploadDate()->format(DATE_ATOM),
            'created_by' => $import->getCreatedBy()?->getName(),
            'result' => is_array($result) ? $result : null,
            'error' => !is_array($result) && $feedback !== null ? $feedback : ($result['error'] ?? null),
        ];
    }
}
