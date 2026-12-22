<?php

namespace ControleOnline\Entity;

use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ControleOnline\Repository\ProductShowcaseRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    operations: [
        new Get(security: 'is_granted(\'ROLE_HUMAN\')'),
        new GetCollection(security: 'is_granted(\'ROLE_HUMAN\')'),
        new Post(securityPostDenormalize: 'is_granted(\'ROLE_HUMAN\')'),
        new Put(security: 'is_granted(\'ROLE_HUMAN\')'),
        new Delete(security: 'is_granted(\'ROLE_HUMAN\')'),
    ],
    formats: ['jsonld', 'json', 'html', 'jsonhal', 'csv' => ['text/csv']],
    normalizationContext: ['groups' => ['product_showcase:read']],
    denormalizationContext: ['groups' => ['product_showcase:write']]
)]
#[ApiFilter(OrderFilter::class, properties: ['id', 'name', 'integrationKey', 'active'])]
#[ApiFilter(SearchFilter::class, properties: [
    'id' => 'exact',
    'company' => 'exact',
    'peopleDomain' => 'exact',
    'peopleDomain.domain' => 'exact',
    'integrationKey' => 'exact',
    'active' => 'exact',
    'name' => 'partial',
])]
#[ORM\Table(name: 'product_showcase')]
#[ORM\UniqueConstraint(name: 'product_showcase_company_integration_name', columns: ['company_id', 'integration_key', 'name'])]
#[ORM\Index(name: 'product_showcase_company_integration_active', columns: ['company_id', 'integration_key', 'active'])]
#[ORM\Index(name: 'product_showcase_people_domain', columns: ['people_domain_id'])]
#[ORM\Entity(repositoryClass: ProductShowcaseRepository::class)]
#[ORM\HasLifecycleCallbacks]
class ProductShowcase
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    #[Groups(['product_showcase:read', 'product_showcase_item:read', 'order_product:read'])]
    private int $id = 0;

    #[ORM\ManyToOne(targetEntity: People::class)]
    #[ORM\JoinColumn(name: 'company_id', referencedColumnName: 'id', nullable: false)]
    #[Groups(['product_showcase:read', 'product_showcase:write', 'product_showcase_item:read'])]
    private People $company;

    #[ORM\ManyToOne(targetEntity: PeopleDomain::class)]
    #[ORM\JoinColumn(name: 'people_domain_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[Groups(['product_showcase:read', 'product_showcase:write', 'product_showcase_item:read'])]
    private ?PeopleDomain $peopleDomain = null;

    #[ORM\Column(name: 'name', type: 'string', length: 120, nullable: false)]
    #[Groups(['product_showcase:read', 'product_showcase:write', 'product_showcase_item:read'])]
    private string $name = '';

    #[ORM\Column(name: 'integration_key', type: 'string', length: 50, nullable: false)]
    #[Groups(['product_showcase:read', 'product_showcase:write', 'product_showcase_item:read'])]
    private string $integrationKey = '';

    #[ORM\Column(name: 'external_store_code', type: 'string', length: 120, nullable: true)]
    #[Groups(['product_showcase:read', 'product_showcase:write'])]
    private ?string $externalStoreCode = null;

    #[ORM\Column(name: 'settings', type: 'json', nullable: true)]
    #[Groups(['product_showcase:read', 'product_showcase:write'])]
    private ?array $settings = [];

    #[ORM\Column(name: 'active', type: 'boolean', nullable: false, options: ['default' => 1])]
    #[Groups(['product_showcase:read', 'product_showcase:write'])]
    private bool $active = true;

    #[ORM\Column(name: 'created_at', type: 'datetime', nullable: false, insertable: false, updatable: false, columnDefinition: 'DATETIME DEFAULT CURRENT_TIMESTAMP')]
    #[Groups(['product_showcase:read'])]
    private ?\DateTimeInterface $createdAt = null;

    #[ORM\Column(name: 'updated_at', type: 'datetime', nullable: false, insertable: false, updatable: false, columnDefinition: 'DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP')]
    #[Groups(['product_showcase:read'])]
    private ?\DateTimeInterface $updatedAt = null;

    #[ORM\OneToMany(targetEntity: ProductShowcaseItem::class, mappedBy: 'showcase')]
    private Collection $items;

    /**
     * Warehouses (depósitos) that feed availability for this showcase/marketplace channel.
     *
     * @var Collection<int, Inventory>
     */
    #[ORM\ManyToMany(targetEntity: Inventory::class, inversedBy: 'showcases')]
    #[ORM\JoinTable(name: 'product_showcase_inventory')]
    #[ORM\JoinColumn(name: 'product_showcase_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'inventory_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[Groups(['product_showcase:read', 'product_showcase:write'])]
    private Collection $inventories;

    public function __construct()
    {
        $this->items = new ArrayCollection();
        $this->inventories = new ArrayCollection();
    }

    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->integrationKey = self::normalizeIntegrationKey($this->integrationKey);
    }

    public static function normalizeIntegrationKey(?string $value): string
    {
        $normalized = strtolower(trim((string) $value));
        $normalized = str_replace(['_', ' '], ['-', '-'], $normalized);

        return match ($normalized) {
            '99', '99-food', 'food99' => '99food',
            'i-food' => 'ifood',
            'pdv' => 'pos',
            default => $normalized,
        };
    }

    /** Store stock rule kept in settings (api-platform-products#75): uses stock? null = not defined (no stock control). */
    #[Groups(['product_showcase:read', 'product_showcase:write'])]
    public function getUseStock(): ?bool
    {
        return $this->settingFlag('useStock');
    }

    public function setUseStock(?bool $useStock): self
    {
        return $this->setSettingFlag('useStock', $useStock);
    }

    /** Store stock rule (api-platform-products#75): show products without stock (grey, no purchase)? null = shows. */
    #[Groups(['product_showcase:read', 'product_showcase:write'])]
    public function getShowOutOfStock(): ?bool
    {
        return $this->settingFlag('showOutOfStock');
    }

    public function setShowOutOfStock(?bool $showOutOfStock): self
    {
        return $this->setSettingFlag('showOutOfStock', $showOutOfStock);
    }

    private function settingFlag(string $key): ?bool
    {
        $value = ($this->settings ?? [])[$key] ?? null;

        return $value === null || $value === '' ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function setSettingFlag(string $key, ?bool $value): self
    {
        $settings = $this->settings ?? [];
        if ($value === null) {
            unset($settings[$key]);
        } else {
            $settings[$key] = $value;
        }
        $this->settings = $settings;

        return $this;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getCompany(): People
    {
        return $this->company;
    }

    public function setCompany(People $company): self
    {
        $this->company = $company;
        return $this;
    }

    public function getPeopleDomain(): ?PeopleDomain
    {
        return $this->peopleDomain;
    }

    public function setPeopleDomain(?PeopleDomain $peopleDomain): self
    {
        $this->peopleDomain = $peopleDomain;
        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = trim($name);
        return $this;
    }

    public function getIntegrationKey(): string
    {
        return $this->integrationKey;
    }

    public function setIntegrationKey(string $integrationKey): self
    {
        $this->integrationKey = self::normalizeIntegrationKey($integrationKey);
        return $this;
    }

    public function getExternalStoreCode(): ?string
    {
        return $this->externalStoreCode;
    }

    public function setExternalStoreCode(?string $externalStoreCode): self
    {
        $value = trim((string) $externalStoreCode);
        $this->externalStoreCode = $value !== '' ? $value : null;
        return $this;
    }

    public function getSettings(): array
    {
        return $this->settings ?? [];
    }

    public function setSettings(?array $settings): self
    {
        $this->settings = $settings ?? [];
        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): self
    {
        $this->active = $active;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeInterface
    {
        return $this->updatedAt;
    }

    /** @return Collection<int, Inventory> */
    public function getInventories(): Collection
    {
        return $this->inventories;
    }

    public function addInventory(Inventory $inventory): self
    {
        if (!$this->inventories->contains($inventory)) {
            $this->inventories->add($inventory);
        }

        return $this;
    }

    public function removeInventory(Inventory $inventory): self
    {
        $this->inventories->removeElement($inventory);

        return $this;
    }

    public function setInventories(iterable $inventories): self
    {
        $this->inventories->clear();
        foreach ($inventories as $inventory) {
            if ($inventory instanceof Inventory) {
                $this->addInventory($inventory);
            }
        }

        return $this;
    }
}
