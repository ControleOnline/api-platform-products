<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\Integration;
use ControleOnline\Entity\Notification;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\ProductShowcase;
use ControleOnline\Entity\User;
use ControleOnline\Event\ProductBackInStockEvent;
use ControleOnline\Message\SendIntegrationMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Avise-me quando chegar" (api-platform-products#75) on the `integration` table, the project's work queue
 * (no table of its own; api-platform-integration#IntegrationService runs it through Symfony Messenger):
 *
 *  1. subscribe(): the customer request is an `integration` row, queue_name `ProductStockAlert`, parked in the
 *     status pending/"waiting stock" (the fallback worker only picks `open` rows, so nothing runs yet).
 *  2. releaseForProducts(): when stock comes in (ProductStockAlertListener) the rows of that product that are
 *     sellable again go to `open` and are dispatched to Messenger (SendIntegrationMessage).
 *  3. integrate(): called by IntegrationService::executeIntegration() (it resolves
 *     ControleOnline\Service\<QueueName>Service::integrate). Sends the e-mail notice through the system's
 *     App\Service\EmailService (the one used for password recovery), then the Notification and the
 *     ProductBackInStockEvent, and deletes the row. If the e-mail fails the exception goes up and the row stays:
 *     IntegrationService::handleRetryableFailure re-queues it (bounded by MAX_RETRIES, then status pending/error).
 */
class ProductStockAlertService
{
    public const QUEUE_NAME = 'ProductStockAlert';
    public const STATUS_WAITING = 'waiting stock';
    public const CONTEXT = 'integration';

    public function __construct(
        private EntityManagerInterface $manager,
        private ProductStockPolicyService $stockPolicy,
        private EventDispatcherInterface $dispatcher,
        private StatusService $statusService,
        private MessageBusInterface $bus,
        private ?\App\Service\EmailService $emailService = null,
    ) {}

    /** @return array{email: ?string, phone: ?string} */
    public static function normalizeContact(?string $email, ?string $phone): array
    {
        $email = $email !== null ? strtolower(trim($email)) : null;
        $phone = $phone !== null ? preg_replace('/\D+/', '', $phone) : null;

        return ['email' => $email === '' ? null : $email, 'phone' => $phone === '' ? null : $phone];
    }

    /**
     * Body of the integration row. "product" is never the last key: releaseForProducts() finds the rows of a
     * product with LIKE '%"product":<id>,%' (no JSON functions on a column other queues also use).
     */
    public static function buildBody(
        int $companyId,
        int $productId,
        ?int $showcaseId,
        ?int $peopleId,
        ?string $name,
        ?string $email,
        ?string $phone
    ): string {
        return json_encode([
            'event' => 'product.back_in_stock',
            'company' => $companyId,
            'product' => $productId,
            'showcase' => $showcaseId,
            'people' => $peopleId,
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function productLikePattern(int $productId): string
    {
        return '%"product":' . $productId . ',%';
    }

    /** Whether a pending request already covers this contact (one request per product and contact). */
    public static function sameContact(array $payload, ?int $peopleId, ?string $email, ?string $phone): bool
    {
        return ($peopleId !== null && (int) ($payload['people'] ?? 0) === $peopleId)
            || ($email !== null && ($payload['email'] ?? null) === $email)
            || ($phone !== null && ($payload['phone'] ?? null) === $phone);
    }

    public function subscribe(
        Product $product,
        ?ProductShowcase $showcase,
        ?People $people,
        ?string $name,
        ?string $email,
        ?string $phone,
        ?User $user = null
    ): Integration {
        ['email' => $email, 'phone' => $phone] = self::normalizeContact($email, $phone);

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

        $waiting = $this->statusService->discoveryStatus('pending', self::STATUS_WAITING, self::CONTEXT);
        $peopleId = $people instanceof People ? (int) $people->getId() : null;

        foreach ($this->manager->getRepository(Integration::class)->findBy([
            'queueName' => self::QUEUE_NAME,
            'status' => $waiting,
            'people' => $company,
        ]) as $pending) {
            $payload = json_decode($pending->getBody(), true);
            if (
                is_array($payload)
                && (int) ($payload['product'] ?? 0) === (int) $product->getId()
                && self::sameContact($payload, $peopleId, $email, $phone)
            ) {
                return $pending;
            }
        }

        $integration = (new Integration())
            ->setQueueName(self::QUEUE_NAME)
            ->setStatus($waiting)
            ->setPeople($company)
            ->setUser($user)
            ->setBody(self::buildBody(
                (int) $company->getId(),
                (int) $product->getId(),
                $showcase instanceof ProductShowcase ? (int) $showcase->getId() : null,
                $peopleId,
                $name !== null ? mb_substr(trim($name), 0, 120) : null,
                $email,
                $phone
            ));
        $this->manager->persist($integration);
        $this->manager->flush();

        return $integration;
    }

    /**
     * Stock came in (or the product changed): waiting requests of these products that are sellable again are
     * opened and queued on Messenger. Plain DBAL, so it is safe right after a flush. Never throws.
     *
     * @param int[] $productIds
     * @return int requests queued
     */
    public function releaseForProducts(array $productIds): int
    {
        $queued = 0;
        try {
            $connection = $this->manager->getConnection();
            $waitingId = $connection->fetchOne(
                'SELECT id FROM status WHERE status = ? AND context = ? LIMIT 1',
                [self::STATUS_WAITING, self::CONTEXT]
            );
            $openId = $waitingId ? $connection->fetchOne(
                'SELECT id FROM status WHERE real_status = ? AND status = ? AND context = ? LIMIT 1',
                ['open', 'open', self::CONTEXT]
            ) : null;
            if (!$waitingId || !$openId) {
                return 0;
            }

            $sellable = [];
            foreach (array_unique(array_map('intval', $productIds)) as $productId) {
                $rows = $connection->fetchAllAssociative(
                    'SELECT id, body FROM integration WHERE queue_name = ? AND queue_status_id = ? AND body LIKE ? ORDER BY id LIMIT 500',
                    [self::QUEUE_NAME, $waitingId, self::productLikePattern($productId)]
                );
                foreach ($rows as $row) {
                    $payload = json_decode((string) $row['body'], true);
                    if (!is_array($payload) || (int) ($payload['product'] ?? 0) !== $productId) {
                        continue;
                    }
                    $key = $productId . ':' . (int) ($payload['showcase'] ?? 0);
                    $sellable[$key] ??= $this->isSellable($payload);
                    if (!$sellable[$key]) {
                        continue;
                    }
                    if ($connection->executeStatement(
                        'UPDATE integration SET queue_status_id = ? WHERE id = ? AND queue_status_id = ?',
                        [$openId, (int) $row['id'], $waitingId]
                    ) > 0) {
                        $this->bus->dispatch(new SendIntegrationMessage((int) $row['id']));
                        $queued++;
                    }
                }
            }
        } catch (\Throwable) {
            // The stock write that triggered this must never fail because of the notice.
        }

        return $queued;
    }

    /** Called by IntegrationService::executeIntegration() for queue_name ProductStockAlert (Messenger). */
    public function integrate(Integration $integration): void
    {
        $payload = json_decode($integration->getBody(), true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Invalid ProductStockAlert payload.');
        }

        $product = $this->manager->getRepository(Product::class)->find((int) ($payload['product'] ?? 0));
        $company = $this->manager->getRepository(People::class)->find((int) ($payload['company'] ?? 0));
        if ($product instanceof Product && $company instanceof People && !$this->isSellable($payload)) {
            // Sold out again before the worker ran: back to waiting (new row), this one is cleaned.
            $parked = (new Integration())
                ->setQueueName(self::QUEUE_NAME)
                ->setStatus($this->statusService->discoveryStatus('pending', self::STATUS_WAITING, self::CONTEXT))
                ->setPeople($integration->getPeople())
                ->setUser($integration->getUser())
                ->setBody($integration->getBody());
            $this->manager->persist($parked);
        } elseif ($product instanceof Product && $company instanceof People) {
            $peopleId = (int) ($payload['people'] ?? 0);
            $people = $peopleId > 0 ? $this->manager->getRepository(People::class)->find($peopleId) : null;

            // First, so a transport failure leaves the row (and no Notification) for the retry.
            $this->sendEmail($product, $company, $payload, $people);

            if ($people instanceof People) {
                $this->manager->persist((new Notification())
                    ->setNotification(sprintf('%s voltou ao estoque.', $product->getProduct()))
                    ->setRoute('products')
                    ->setRouteId((int) $product->getId())
                    ->setRead(false)
                    ->setPeople($people));
            }

            $this->dispatcher->dispatch(new ProductBackInStockEvent(
                (int) $integration->getId(),
                (int) $company->getId(),
                (int) $product->getId(),
                (string) $product->getProduct(),
                $people instanceof People ? (int) $people->getId() : null,
                $payload['name'] ?? null,
                $payload['email'] ?? null,
                $payload['phone'] ?? null
            ));
        }

        // Done (sent, or the product no longer exists): the row is cleaned, as the other ephemeral queues.
        $this->manager->remove($integration);
        $this->manager->flush();
    }

    /** E-mail of the request, else the logged customer's e-mail; null when there is none. */
    private function resolveEmail(array $payload, ?People $people): ?string
    {
        $candidates = [$payload['email'] ?? null];
        if ($people instanceof People) {
            try {
                $candidates[] = $people->getOneEmail()?->getEmail();
            } catch (\Throwable) {
            }
        }
        foreach ($candidates as $candidate) {
            $email = strtolower(trim((string) $candidate));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $email;
            }
        }

        return null;
    }

    /** Store domain of the showcase of the request (or of any active showcase of the company). */
    private function resolveStoreDomain(People $company, array $payload): ?string
    {
        $showcases = [];
        $showcaseId = (int) ($payload['showcase'] ?? 0);
        if ($showcaseId > 0) {
            $showcases[] = $this->manager->getRepository(ProductShowcase::class)->findOneBy(['id' => $showcaseId, 'company' => $company]);
        }
        foreach ($this->manager->getRepository(ProductShowcase::class)->findBy(['company' => $company, 'active' => true]) as $showcase) {
            $showcases[] = $showcase;
        }
        foreach ($showcases as $showcase) {
            $domain = $showcase instanceof ProductShowcase ? trim((string) $showcase->getPeopleDomain()?->getDomain()) : '';
            if ($domain !== '') {
                return preg_replace('#^https?://#i', '', rtrim($domain, '/'));
            }
        }

        return null;
    }

    public static function buildEmailSubject(string $productName, string $companyName): string
    {
        return sprintf('%s voltou ao estoque - %s', $productName, $companyName);
    }

    public static function buildEmailBody(?string $customerName, string $productName, string $companyName, ?string $link): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $greeting = trim((string) $customerName) !== '' ? 'Olá, ' . $e(trim((string) $customerName)) . '!' : 'Olá!';
        $html = '<p>' . $greeting . '</p>'
            . '<p>Boa notícia: o produto <strong>' . $e($productName) . '</strong>, que você pediu para ser avisado, voltou ao estoque.</p>';
        if ($link !== null) {
            $html .= '<p><a href="' . $e($link) . '">Ver o produto na loja</a></p>';
        }

        return $html . '<p>' . $e($companyName) . '</p>';
    }

    /**
     * Sends the "voltou ao estoque" e-mail with the system's EmailService. No e-mail address: nothing to send (the
     * Notification still goes). Transport failure: the exception propagates so the integration row is retried.
     */
    private function sendEmail(Product $product, People $company, array $payload, ?People $people): void
    {
        $recipient = $this->resolveEmail($payload, $people);
        if ($recipient === null) {
            return;
        }
        if (!$this->emailService instanceof \App\Service\EmailService) {
            throw new \RuntimeException('E-mail service is not available to send the ProductStockAlert notice.');
        }

        $companyName = trim((string) ($company->getAlias() ?: $company->getName()));
        $domain = $this->resolveStoreDomain($company, $payload);
        $link = $domain !== null ? sprintf('https://%s/shop/product/%d', $domain, (int) $product->getId()) : null;
        $productName = (string) $product->getProduct();

        $this->emailService->sendMessage(
            $recipient,
            self::buildEmailSubject($productName, $companyName),
            self::buildEmailBody($payload['name'] ?? null, $productName, $companyName, $link)
        );
    }

    private function isSellable(array $payload): bool
    {
        $product = $this->manager->getRepository(Product::class)->find((int) ($payload['product'] ?? 0));
        $company = $this->manager->getRepository(People::class)->find((int) ($payload['company'] ?? 0));
        if (!$product instanceof Product || !$company instanceof People || !$product->isActive()) {
            return false;
        }
        $showcaseId = (int) ($payload['showcase'] ?? 0);
        $showcase = $showcaseId > 0 ? $this->manager->getRepository(ProductShowcase::class)->findOneBy(['id' => $showcaseId, 'company' => $company]) : null;

        return $this->stockPolicy->evaluate($product, $showcase, $company)['purchasable'];
    }
}
