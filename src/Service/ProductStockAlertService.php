<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Notification;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\ProductShowcase;
use ControleOnline\Entity\ProductStockAlert;
use ControleOnline\Event\ProductBackInStockEvent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/** "Avise-me quando chegar" (api-platform-products#75): keeps the request and answers it when stock is back. */
class ProductStockAlertService
{
    public function __construct(
        private EntityManagerInterface $manager,
        private ProductStockPolicyService $stockPolicy,
        private EventDispatcherInterface $dispatcher,
    ) {}

    public function subscribe(
        Product $product,
        ?ProductShowcase $showcase,
        ?People $people,
        ?string $name,
        ?string $email,
        ?string $phone
    ): ProductStockAlert {
        $email = $email !== null ? strtolower(trim($email)) : null;
        $phone = $phone !== null ? preg_replace('/\D+/', '', $phone) : null;
        $email = $email === '' ? null : $email;
        $phone = $phone === '' ? null : $phone;

        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('E-mail inválido.');
        }
        if (!$people instanceof People && $email === null && $phone === null) {
            throw new \InvalidArgumentException('Informe e-mail ou telefone para receber o aviso.');
        }

        $company = $product->getCompany();
        if (!$company instanceof People) {
            throw new \InvalidArgumentException('Produto sem empresa.');
        }

        // One pending request per product and contact.
        foreach ($this->manager->getRepository(ProductStockAlert::class)->findBy(['product' => $product, 'notifiedAt' => null]) as $pending) {
            if (
                ($people instanceof People && $pending->getPeople()?->getId() === $people->getId())
                || ($email !== null && $pending->getEmail() === $email)
                || ($phone !== null && $pending->getPhone() === $phone)
            ) {
                return $pending;
            }
        }

        $alert = (new ProductStockAlert($company, $product))
            ->setShowcase($showcase)
            ->setPeople($people)
            ->setName($name !== null ? mb_substr(trim($name), 0, 120) : null)
            ->setEmail($email)
            ->setPhone($phone);
        $this->manager->persist($alert);
        $this->manager->flush();

        return $alert;
    }

    /**
     * Answers every pending request whose product is sellable again (stock balance, or no stock control).
     *
     * @return array{checked: int, notified: int}
     */
    public function notifyAvailable(?People $company = null, bool $dryRun = false): array
    {
        $criteria = ['notifiedAt' => null];
        if ($company instanceof People) {
            $criteria['company'] = $company;
        }

        $checked = 0;
        $notified = 0;
        $sellable = [];
        foreach ($this->manager->getRepository(ProductStockAlert::class)->findBy($criteria) as $alert) {
            $checked++;
            $product = $alert->getProduct();
            $key = (int) $product->getId() . ':' . (int) $alert->getShowcase()?->getId();
            $sellable[$key] ??= $product->isActive()
                && $this->stockPolicy->evaluate($product, $alert->getShowcase(), $alert->getCompany())['purchasable'];
            if (!$sellable[$key]) {
                continue;
            }

            $notified++;
            if ($dryRun) {
                continue;
            }

            if ($alert->getPeople() instanceof People) {
                $notification = (new Notification())
                    ->setNotification(sprintf('%s voltou ao estoque.', $product->getProduct()))
                    ->setRoute('products')
                    ->setRouteId((int) $product->getId())
                    ->setRead(false)
                    ->setPeople($alert->getPeople());
                $this->manager->persist($notification);
            }

            $this->dispatcher->dispatch(new ProductBackInStockEvent(
                (int) $alert->getId(),
                (int) $alert->getCompany()->getId(),
                (int) $product->getId(),
                (string) $product->getProduct(),
                $alert->getPeople()?->getId() !== null ? (int) $alert->getPeople()->getId() : null,
                $alert->getName(),
                $alert->getEmail(),
                $alert->getPhone()
            ));
            $alert->markNotified();
        }

        if (!$dryRun) {
            $this->manager->flush();
        }

        return ['checked' => $checked, 'notified' => $notified];
    }
}
