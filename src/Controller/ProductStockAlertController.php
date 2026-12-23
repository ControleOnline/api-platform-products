<?php

namespace ControleOnline\Controller;

use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\ProductShowcase;
use ControleOnline\Entity\User;
use ControleOnline\Service\ProductPublicCatalogAccessService;
use ControleOnline\Service\ProductStockAlertService;
use ControleOnline\Service\ProductStockPolicyService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** "Avise-me quando chegar" of the public storefront (api-platform-products#75): the request is an `integration` row. */
class ProductStockAlertController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $manager,
        private ProductStockAlertService $alerts,
        private ProductStockPolicyService $stockPolicy,
        private ProductPublicCatalogAccessService $publicCatalogAccess,
        private TokenStorageInterface $tokenStorage,
    ) {}

    #[Route('/products/{id}/stock-alert', name: 'product_stock_alert', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('PUBLIC_ACCESS')]
    public function subscribe(int $id, Request $request): JsonResponse
    {
        $product = $this->manager->getRepository(Product::class)->find($id);
        $company = $product?->getCompany();
        if (!$product instanceof Product || !$product->isActive() || !$company instanceof People) {
            return new JsonResponse(['error' => 'Produto não encontrado'], Response::HTTP_NOT_FOUND);
        }

        try {
            $this->publicCatalogAccess->assertCatalog($company, 'shop');
        } catch (AccessDeniedException) {
            return new JsonResponse(['error' => 'Produto não encontrado'], Response::HTTP_NOT_FOUND);
        }

        $payload = json_decode((string) $request->getContent(), true);
        $payload = is_array($payload) ? $payload : [];

        $showcase = null;
        if (!empty($payload['showcase'])) {
            $showcase = $this->manager->getRepository(ProductShowcase::class)->findOneBy([
                'id' => (int) preg_replace('/\D+/', '', (string) $payload['showcase']),
                'company' => $company,
            ]);
        }

        $policy = $this->stockPolicy->evaluate($product, $showcase, $company);
        if ($policy['purchasable']) {
            return new JsonResponse(['error' => 'Produto disponível para compra.'], Response::HTTP_CONFLICT);
        }

        $user = $this->tokenStorage->getToken()?->getUser();
        $people = is_object($user) && method_exists($user, 'getPeople') ? $user->getPeople() : null;
        $account = $user instanceof User ? $user : null;

        try {
            $alert = $this->alerts->subscribe(
                $product,
                $showcase,
                $people instanceof People ? $people : null,
                isset($payload['name']) ? (string) $payload['name'] : null,
                isset($payload['email']) ? (string) $payload['email'] : null,
                isset($payload['phone']) ? (string) $payload['phone'] : null,
                $account
            );
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(['id' => $alert->getId(), 'status' => 'waiting'], Response::HTTP_CREATED);
    }
}
