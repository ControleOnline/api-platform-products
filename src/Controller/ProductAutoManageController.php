<?php

namespace ControleOnline\Controller;

use ControleOnline\Entity\People;
use ControleOnline\Service\ProductAutoManageService;
use ControleOnline\Service\ProductCatalogAccessService;
use ControleOnline\Service\ProductService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Stock/price auto management and the purchase suggestion by profit (api-platform-products#27). */
class ProductAutoManageController extends AbstractController
{
    public function __construct(
        private ProductService $productService,
        private ProductAutoManageService $autoManageService,
        private ProductCatalogAccessService $catalogAccess,
    ) {}

    /**
     * Purchase suggestion of a period: period=week|month|custom (from, to as Y-m-d), all=1 also lists products
     * sold in the period that need nothing. Items ranked by total profit, grouped by supplier.
     */
    #[Route('/products/auto-manage/purchasing-suggestion', name: 'products_auto_manage_purchasing_suggestion', methods: ['GET'])]
    #[IsGranted('ROLE_HUMAN')]
    public function purchasingSuggestion(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'Empresa não encontrada'], Response::HTTP_NOT_FOUND);
        }
        $this->catalogAccess->assertReadCompany($company);

        return new JsonResponse($this->autoManageService->getPurchasingSuggestion(
            $company,
            $request->query->get('period'),
            $request->query->get('from'),
            $request->query->get('to'),
            !filter_var($request->query->get('all', false), FILTER_VALIDATE_BOOLEAN),
        ));
    }

    /** Screen "Sugestão do Full" (api-platform-products#84): what to send from the own stock to the Full. */
    #[Route('/products/auto-manage/full-suggestion', name: 'products_auto_manage_full_suggestion', methods: ['GET'])]
    #[IsGranted('ROLE_HUMAN')]
    public function fullSuggestion(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'Empresa não encontrada'], Response::HTTP_NOT_FOUND);
        }
        $this->catalogAccess->assertReadCompany($company);

        return new JsonResponse($this->autoManageService->getFullSuggestion(
            $company,
            !filter_var($request->query->get('all', false), FILTER_VALIDATE_BOOLEAN),
        ));
    }

    #[Route('/products/auto-manage/recalculate', name: 'products_auto_manage_recalculate', methods: ['POST'])]
    #[IsGranted('ROLE_HUMAN')]
    public function recalculate(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'Empresa não encontrada'], Response::HTTP_NOT_FOUND);
        }
        $this->catalogAccess->assertManageCompany($company);

        return new JsonResponse($this->autoManageService->recalculate($company));
    }

    /** Creates the automatic purchase orders now (ignores the configured frequency). */
    #[Route('/products/auto-manage/purchase-orders', name: 'products_auto_manage_purchase_orders', methods: ['POST'])]
    #[IsGranted('ROLE_HUMAN')]
    public function purchaseOrders(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company instanceof People) {
            return new JsonResponse(['error' => 'Empresa não encontrada'], Response::HTTP_NOT_FOUND);
        }
        $this->catalogAccess->assertManageCompany($company);

        return new JsonResponse($this->autoManageService->generatePurchaseOrders($company, true));
    }

    private function resolveCompany(Request $request): ?People
    {
        $payload = json_decode((string) $request->getContent(), true);
        $reference = $request->query->get('company') ?? (is_array($payload) ? ($payload['company'] ?? null) : null);

        return $reference === null || $reference === '' ? null : $this->productService->resolveCompanyReference($reference);
    }
}
