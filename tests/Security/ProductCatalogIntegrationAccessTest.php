<?php
namespace ControleOnline\Tests\Security;

use ControleOnline\Entity\{People, Product};
use ControleOnline\Service\{PeopleRoleService, ProductCatalogAccessService};
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** Marketplace orders run without a logged user: only the store of the order, only during the order. */
final class ProductCatalogIntegrationAccessTest extends TestCase
{
    public function testStoreOfTheOrderCanBeWrittenWithoutUser(): void
    {
        $access = $this->access();
        $store = $this->company(7);
        self::assertSame('done', $access->runForIntegration($store, static function () use ($access, $store): string {
            $access->assertReadCompany($store);
            $access->assertWrite((new Product())->setCompany($store));

            return 'done';
        }));
    }

    public function testOtherCompanyStaysRefusedDuringTheOrder(): void
    {
        $access = $this->access();
        $this->expectException(AccessDeniedException::class);
        $access->runForIntegration($this->company(7), fn () => $access->assertWrite((new Product())->setCompany($this->company(8))));
    }

    public function testProductCannotMoveToTheStore(): void
    {
        $access = $this->access();
        $store = $this->company(7);
        $this->expectException(AccessDeniedException::class);
        $access->runForIntegration($store, fn () => $access->assertWrite((new Product())->setCompany($store), ['company' => $this->company(8)]));
    }

    public function testPermissionEndsWithTheOrderEvenAfterFailure(): void
    {
        $access = $this->access();
        $store = $this->company(7);
        try {
            $access->runForIntegration($store, static fn () => throw new \RuntimeException('order failed'));
        } catch (\RuntimeException) {
        }
        $this->expectException(AccessDeniedException::class);
        $access->assertManageCompany($store);
    }

    public function testCompanyWithoutIdIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->access()->runForIntegration(new People(), static fn () => null);
    }

    private function access(): ProductCatalogAccessService
    {
        $roles = $this->createStub(PeopleRoleService::class);
        $roles->method('canAccessCompany')->willReturn(false);

        return new ProductCatalogAccessService($roles, $this->createStub(EntityManagerInterface::class));
    }

    private function company(int $id): People
    {
        $company = new People();
        (new \ReflectionProperty(People::class, 'id'))->setValue($company, $id);

        return $company;
    }
}
