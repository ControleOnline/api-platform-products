<?php

namespace ControleOnline\Controller;

use ControleOnline\Entity\People;
use ControleOnline\Service\ProductCatalogAccessService;
use ControleOnline\Service\ProductEstimatedCostJobService;
use ControleOnline\Service\ProductEstimatedCostService;
use ControleOnline\Service\ProductService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Estimated purchases and the switch to real costs (ControleOnline/api-platform-products#32). */
class ProductEstimatedCostController extends AbstractController
{
    public function __construct(
        private ProductService $productService,
        private ProductEstimatedCostService $service,
        private ProductCatalogAccessService $catalogAccess,
        private ProductEstimatedCostJobService $jobs,
        private TokenStorageInterface $tokenStorage,
    ) {}

    /** CSV template: sku;custo;produto;... one line per product sold. */
    #[Route('/products/estimated-costs/template', name: 'products_estimated_costs_template', methods: ['GET'])]
    #[IsGranted('ROLE_HUMAN')]
    public function template(Request $request): Response
    {
        $company = $this->resolveCompany($request);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'Empresa não encontrada'], Response::HTTP_NOT_FOUND);
        }
        $this->catalogAccess->assertReadCompany($company);

        return new Response($this->service->exportTemplate((int) $company->getId()), Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="custos-produtos.csv"',
        ]);
    }

    /**
     * Real costs: multipart "file" (CSV sku;custo) or JSON {"company": 1, "costs": [{"sku": "...", "cost": 12.3}]}
     * or {"company": 1, "csv": "sku;custo\n..."}. dry_run=1 only checks the matches. Queued (#38): answers 202
     * with the job; follow it in GET /products/estimated-costs/jobs/{id}.
     */
    #[Route('/products/estimated-costs/apply', name: 'products_estimated_costs_apply', methods: ['POST'])]
    #[IsGranted('ROLE_HUMAN')]
    public function apply(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'Empresa não encontrada'], Response::HTTP_NOT_FOUND);
        }
        $this->catalogAccess->assertManageCompany($company);

        $payload = json_decode((string) $request->getContent(), true);
        $payload = is_array($payload) ? $payload : [];
        $params = ['dry_run' => filter_var($request->query->get('dry_run', $payload['dry_run'] ?? false), FILTER_VALIDATE_BOOLEAN)];
        $file = $request->files->get('file');
        if ($file !== null) {
            $params['csv'] = (string) file_get_contents($file->getPathname());
        } elseif (isset($payload['csv'])) {
            $params['csv'] = (string) $payload['csv'];
        } else {
            $params['costs'] = array_values(array_filter((array) ($payload['costs'] ?? []), 'is_array'));
        }
        // Validate the sheet in the request (cheap); the matching and the rebuild run in the worker.
        $rows = isset($params['csv']) ? ProductEstimatedCostService::parseCsv($params['csv']) : $params['costs'];
        if ($rows === []) {
            return new JsonResponse(['error' => 'Nenhuma linha sku;custo recebida'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->jobs->enqueue($company, ProductEstimatedCostJobService::TYPE_APPLY, $params, $this->user()), Response::HTTP_ACCEPTED);
    }

    /** Rebuilds the estimated purchases (pct and app optional), queued (#38). */
    #[Route('/products/estimated-costs/generate', name: 'products_estimated_costs_generate', methods: ['POST'])]
    #[IsGranted('ROLE_HUMAN')]
    public function generate(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'Empresa não encontrada'], Response::HTTP_NOT_FOUND);
        }
        $this->catalogAccess->assertManageCompany($company);
        $payload = json_decode((string) $request->getContent(), true);
        $payload = is_array($payload) ? $payload : [];

        return new JsonResponse($this->jobs->enqueue($company, ProductEstimatedCostJobService::TYPE_GENERATE, [
            'pct' => isset($payload['pct']) ? (float) $payload['pct'] : null,
            'app' => isset($payload['app']) ? (string) $payload['app'] : null,
            'dry_run' => filter_var($payload['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ], $this->user()), Response::HTTP_ACCEPTED);
    }

    /** History of the queued jobs (state queued / processing / done / error and the result). */
    #[Route('/products/estimated-costs/jobs', name: 'products_estimated_costs_jobs', methods: ['GET'])]
    #[IsGranted('ROLE_HUMAN')]
    public function jobs(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'Empresa não encontrada'], Response::HTTP_NOT_FOUND);
        }
        $this->catalogAccess->assertReadCompany($company);

        return new JsonResponse(['jobs' => $this->jobs->list($company, (int) $request->query->get('limit', 20))]);
    }

    #[Route('/products/estimated-costs/jobs/{id}', name: 'products_estimated_costs_job', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_HUMAN')]
    public function job(int $id, Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'Empresa não encontrada'], Response::HTTP_NOT_FOUND);
        }
        $this->catalogAccess->assertReadCompany($company);
        $job = $this->jobs->find($company, $id);

        return $job === null ? new JsonResponse(['error' => 'job_not_found'], Response::HTTP_NOT_FOUND) : new JsonResponse($job);
    }

    private function user(): ?People
    {
        $user = $this->tokenStorage->getToken()?->getUser();
        $people = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;

        return $people instanceof People ? $people : null;
    }

    private function resolveCompany(Request $request): ?People
    {
        $payload = json_decode((string) $request->getContent(), true);
        $reference = $request->query->get('company') ?? $request->request->get('company') ?? (is_array($payload) ? ($payload['company'] ?? null) : null);

        return $reference === null || $reference === '' ? null : $this->productService->resolveCompanyReference($reference);
    }
}
