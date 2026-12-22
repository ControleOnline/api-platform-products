<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Entity\Integration;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Product;
use ControleOnline\Entity\Status;
use ControleOnline\Event\ProductBackInStockEvent;
use ControleOnline\Service\ProductStockAlertService;
use ControleOnline\Service\ProductStockPolicyService;
use ControleOnline\Service\StatusService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/** "Avise-me quando chegar" on the integration table (api-platform-products#75). */
class ProductStockAlertServiceTest extends TestCase
{
    public function testBodyKeepsProductBeforeTheLastKeyForTheLikeLookup(): void
    {
        $body = ProductStockAlertService::buildBody(1, 123, null, 9, 'Ana', 'a@b.com', null);
        $this->assertStringContainsString(trim(ProductStockAlertService::productLikePattern(123), '%'), $body);
        $this->assertStringNotContainsString(trim(ProductStockAlertService::productLikePattern(12), '%'), $body);
        $this->assertSame(123, json_decode($body, true)['product']);
    }

    public function testContactIsNormalized(): void
    {
        $this->assertSame(
            ['email' => 'a@b.com', 'phone' => '11999998888'],
            ProductStockAlertService::normalizeContact(' A@B.com ', '(11) 99999-8888')
        );
        $this->assertSame(['email' => null, 'phone' => null], ProductStockAlertService::normalizeContact('  ', 'x'));
    }

    public function testOneRequestPerProductAndContact(): void
    {
        $payload = ['people' => 9, 'email' => 'a@b.com', 'phone' => null];
        $this->assertTrue(ProductStockAlertService::sameContact($payload, 9, null, null));
        $this->assertTrue(ProductStockAlertService::sameContact($payload, null, 'a@b.com', null));
        $this->assertFalse(ProductStockAlertService::sameContact($payload, 8, 'x@b.com', '11'));
        $this->assertFalse(ProductStockAlertService::sameContact($payload, null, null, null));
    }

    public function testMessengerHandlerSendsTheNoticeAndCleansTheRow(): void
    {
        $this->requireIntegration();
        [$service, $manager, $dispatcher, $integration] = $this->build(true);

        $dispatcher->expects($this->once())->method('dispatch')->with($this->callback(
            fn (object $e): bool => $e instanceof ProductBackInStockEvent
                && $e->productId === 7 && $e->email === 'a@b.com' && $e->companyId === 1
        ));
        $manager->expects($this->once())->method('remove')->with($integration);
        $manager->expects($this->never())->method('persist');
        $manager->expects($this->once())->method('flush');

        $service->integrate($integration);
    }

    public function testMessengerHandlerParksAgainWhenSoldOutBeforeTheWorkerRan(): void
    {
        $this->requireIntegration();
        [$service, $manager, $dispatcher, $integration] = $this->build(false);

        $dispatcher->expects($this->never())->method('dispatch');
        $manager->expects($this->once())->method('persist')->with($this->callback(
            fn (Integration $i): bool => $i->getQueueName() === ProductStockAlertService::QUEUE_NAME
                && $i->getBody() === $integration->getBody()
        ));
        $manager->expects($this->once())->method('remove')->with($integration);

        $service->integrate($integration);
    }

    private function requireIntegration(): void
    {
        if (!class_exists(Integration::class) || !class_exists(\ControleOnline\Message\SendIntegrationMessage::class)) {
            $this->markTestSkipped('api-platform-integration is not installed.');
        }
    }

    private function build(bool $purchasable): array
    {
        $company = $this->createMock(People::class);
        $company->method('getId')->willReturn(1);
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn(7);
        $product->method('isActive')->willReturn(true);
        $product->method('getProduct')->willReturn('Camiseta');

        $repositories = [Product::class => $product, People::class => $company];
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturnCallback(function (string $class) use ($repositories) {
            $repository = $this->createMock(EntityRepository::class);
            $repository->method('find')->willReturn($repositories[$class] ?? null);

            return $repository;
        });

        $policy = $this->createMock(ProductStockPolicyService::class);
        $policy->method('evaluate')->willReturn(['purchasable' => $purchasable]);
        $statuses = $this->createMock(StatusService::class);
        $statuses->method('discoveryStatus')->willReturn($this->createMock(Status::class));
        $dispatcher = $this->createMock(EventDispatcherInterface::class);

        $integration = (new Integration())
            ->setQueueName(ProductStockAlertService::QUEUE_NAME)
            ->setBody(ProductStockAlertService::buildBody(1, 7, null, null, 'Ana', 'a@b.com', null));

        return [
            new ProductStockAlertService($manager, $policy, $dispatcher, $statuses, $this->createMock(MessageBusInterface::class)),
            $manager,
            $dispatcher,
            $integration,
        ];
    }
}
