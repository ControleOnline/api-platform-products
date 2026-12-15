<?php

namespace ControleOnline\Controller;

use ControleOnline\Entity\People;
use ControleOnline\Service\ProductCatalogAccessService;
use ControleOnline\Service\ProductEstimatedCostService;
use ControleOnline\Service\ProductService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Estimated purchases and the switch to real costs (ControleOnline/api-platform-products#32). */
class ProductEstimatedCostController extends AbstractController
{
    public function __construct(
        private ProductService $productService,
        private ProductEstimatedCostService $service,
        private ProductCatalogAccessService $catalogAccess,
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
     * or {"company": 1, "csv": "sku;custo\n..."}. dry_run=1 only checks the matches.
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
        $rows = [];
        $file = $request->files->get('file');
        if ($file !== null) {
            $rows = ProductEstimatedCostService::parseCsv((string) file_get_contents($file->getPathname()));
        } elseif (isset($payload['csv'])) {
            $rows = ProductEstimatedCostService::parseCsv((string) $payload['csv']);
        } else {
            foreach ((array) ($payload['costs'] ?? []) as $row) {
                if (is_array($row)) {
                    $rows[] = [(string) ($row['sku'] ?? ''), $row['cost'] ?? null];
                }
            }
        }
        if ($rows === []) {
            return new JsonResponse(['error' => 'Nenhuma linha sku;custo recebida'], Response::HTTP_BAD_REQUEST);
        }
        $dryRun = filter_var($request->query->get('dry_run', $payload['dry_run'] ?? false), FILTER_VALIDATE_BOOLEAN);

        return new JsonResponse($this->service->applyRealCosts((int) $company->getId(), $rows, $dryRun));
    }

    /** Rebuilds the estimated purchases (pct and app optional). */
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

        return new JsonResponse($this->service->generate(
            (int) $company->getId(),
            isset($payload['pct']) ? (float) $payload['pct'] : null,
            isset($payload['app']) ? (string) $payload['app'] : null,
            filter_var($payload['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ));
    }

    private function resolveCompany(Request $request): ?People
    {
        $payload = json_decode((string) $request->getContent(), true);
        $reference = $request->query->get('company') ?? $request->request->get('company') ?? (is_array($payload) ? ($payload['company'] ?? null) : null);

        return $reference === null || $reference === '' ? null : $this->productService->resolveCompanyReference($reference);
    }
}
