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

// App\Service\EmailService lives in api-community; stub it when this package is tested alone.
if (!class_exists(\App\Service\EmailService::class)) {
    eval('namespace App\Service; class EmailService { public function sendMessage(string $recipient, string $subject, string $bodyHtml): void {} }');
}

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
        $mailer = $this->createMock(\App\Service\EmailService::class);
        $mailer->expects($this->once())->method('sendMessage')->with(
            'a@b.com',
            'Camiseta voltou ao estoque - Loja Boa',
            $this->stringContains('Camiseta')
        );
        [$service, $manager, $dispatcher, $integration] = $this->build(true, $mailer);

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

    public function testNoEmailAddressSendsNoEmailButStillFinishes(): void
    {
        $this->requireIntegration();
        $mailer = $this->createMock(\App\Service\EmailService::class);
        $mailer->expects($this->never())->method('sendMessage');
        [$service, $manager, $dispatcher, $integration] = $this->build(true, $mailer, null);

        $dispatcher->expects($this->once())->method('dispatch');
        $manager->expects($this->once())->method('remove')->with($integration);

        $service->integrate($integration);
    }

    public function testEmailFailureKeepsTheRowForTheRetry(): void
    {
        $this->requireIntegration();
        $mailer = $this->createMock(\App\Service\EmailService::class);
        $mailer->method('sendMessage')->willThrowException(new \RuntimeException('smtp down'));
        [$service, $manager, $dispatcher, $integration] = $this->build(true, $mailer);

        $dispatcher->expects($this->never())->method('dispatch');
        $manager->expects($this->never())->method('remove');
        $manager->expects($this->never())->method('persist');
        $manager->expects($this->never())->method('flush');

        $this->expectException(\RuntimeException::class);
        $service->integrate($integration);
    }

    public function testEmailTextIsPortugueseAndEscaped(): void
    {
        $this->assertSame(
            'Camiseta voltou ao estoque - Loja Boa',
            ProductStockAlertService::buildEmailSubject('Camiseta', 'Loja Boa')
        );
        $html = ProductStockAlertService::buildEmailBody('Ana <b>', 'Tênis & Cia', 'Loja Boa', 'https://loja.com/shop/product/7');
        $this->assertStringContainsString('Olá, Ana &lt;b&gt;!', $html);
        $this->assertStringContainsString('Tênis &amp; Cia', $html);
        $this->assertStringContainsString('href="https://loja.com/shop/product/7"', $html);
        $this->assertStringContainsString('Loja Boa', $html);
        $this->assertStringNotContainsString('href', ProductStockAlertService::buildEmailBody(null, 'X', 'Loja', null));
    }

    private function requireIntegration(): void
    {
        if (!class_exists(Integration::class) || !class_exists(\ControleOnline\Message\SendIntegrationMessage::class)) {
            $this->markTestSkipped('api-platform-integration is not installed.');
        }
    }

    private function build(bool $purchasable, ?\App\Service\EmailService $mailer = null, ?string $email = 'a@b.com'): array
    {
        $company = $this->createMock(People::class);
        $company->method('getId')->willReturn(1);
        $company->method('getAlias')->willReturn('Loja Boa');
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn(7);
        $product->method('isActive')->willReturn(true);
        $product->method('getProduct')->willReturn('Camiseta');

        $repositories = [Product::class => $product, People::class => $company];
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturnCallback(function (string $class) use ($repositories) {
            $repository = $this->createMock(EntityRepository::class);
            $repository->method('find')->willReturn($repositories[$class] ?? null);
            $repository->method('findBy')->willReturn([]);
            $repository->method('findOneBy')->willReturn(null);

            return $repository;
        });

        $policy = $this->createMock(ProductStockPolicyService::class);
        $policy->method('evaluate')->willReturn(['purchasable' => $purchasable]);
        $statuses = $this->createMock(StatusService::class);
        $statuses->method('discoveryStatus')->willReturn($this->createMock(Status::class));
        $dispatcher = $this->createMock(EventDispatcherInterface::class);

        $integration = (new Integration())
            ->setQueueName(ProductStockAlertService::QUEUE_NAME)
            ->setBody(ProductStockAlertService::buildBody(1, 7, null, null, 'Ana', $email, null));

        return [
            new ProductStockAlertService($manager, $policy, $dispatcher, $statuses, $this->createMock(MessageBusInterface::class), $mailer),
            $manager,
            $dispatcher,
            $integration,
        ];
    }
}
