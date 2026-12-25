<?php

namespace ControleOnline\Entity;

use Symfony\Component\Serializer\Attribute\Groups;
use ApiPlatform\Doctrine\Orm\Filter\BooleanFilter;
use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Doctrine\Orm\Filter\RangeFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ControleOnline\Filter\ProductInventoryBelowMinimumFilter;
use ControleOnline\Repository\ProductInventoryRepository;
use Doctrine\ORM\Mapping as ORM;

#[ApiResource(
    operations: [
        new Get(security: 'is_granted(\'PUBLIC_ACCESS\')'),
        new Put(
            security: 'is_granted(\'ROLE_HUMAN\')',
            denormalizationContext: ['groups' => ['product_inventory:write']]
        ),
        new Delete(security: 'is_granted(\'ROLE_HUMAN\')'),
        new Post(
            securityPostDenormalize: 'is_granted(\'ROLE_HUMAN\')',
            denormalizationContext: ['groups' => ['product_inventory:write']]
        ),
        new GetCollection(security: 'is_granted(\'PUBLIC_ACCESS\')'),
    ],
    formats: ['jsonld', 'json', 'html', 'jsonhal', 'csv' => ['text/csv']],
    normalizationContext: ['groups' => ['product_inventory:read']],
    denormalizationContext: ['groups' => ['product_inventory:write']]
)]
#[ApiFilter(OrderFilter::class, properties: ['id', 'available', 'sales', 'purchases', 'transit'])]
#[ApiFilter(SearchFilter::class, properties: ['id' => 'exact', 'inventory' => 'exact', 'product' => 'exact'])]
#[ApiFilter(BooleanFilter::class, properties: ['autoManageStock', 'autoManagePrice'])]
// Balances screen filters (api-platform-products#90): ?sales[gt]=0 and ?belowMinimum=1.
#[ApiFilter(RangeFilter::class, properties: ['sales', 'available', 'minimum'])]
#[ApiFilter(ProductInventoryBelowMinimumFilter::class)]
#[ORM\Table(name: 'product_inventory')]
#[ORM\Index(name: 'inventory_id', columns: ['inventory_id'])]
#[ORM\Index(name: 'product_id', columns: ['product_id'])]
#[ORM\Entity(repositoryClass: ProductInventoryRepository::class)]
#[ORM\HasLifecycleCallbacks]
class ProductInventory
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    #[Groups(['product_inventory:read'])]
    private $id;

    #[ORM\ManyToOne(targetEntity: Inventory::class)]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['product_inventory:read', 'product_inventory:write'])]
    private $inventory;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['product_inventory:read', 'product_inventory:write'])]
    private $product;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    #[Groups(['product_inventory:read'])]
    private int $available = 0;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    #[Groups(['product_inventory:read'])]
    private int $sales = 0;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    #[Groups(['product_inventory:read'])]
    private int $purchases = 0;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    #[Groups(['product_inventory:read'])]
    private int $transit = 0;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    #[Groups(['product_inventory:read', 'product_inventory:write'])]
    private int $minimum = 0;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    #[Groups(['product_inventory:read', 'product_inventory:write'])]
    private int $maximum = 0;

    /** Auto management of this stock (api-platform-products#27): the algorithm keeps minimum/maximum and creates purchase orders. */
    #[ORM\Column(name: 'auto_manage_stock', type: 'boolean', options: ['default' => 1])]
    #[Groups(['product_inventory:read', 'product_inventory:write'])]
    private bool $autoManageStock = true;

    /** Auto management of the price range of this stock/channel; the channel integration receives it (e.g. ML pricing automation). */
    #[ORM\Column(name: 'auto_manage_price', type: 'boolean', options: ['default' => 1])]
    #[Groups(['product_inventory:read', 'product_inventory:write'])]
    private bool $autoManagePrice = true;

    #[ORM\Column(name: 'minimum_price', type: 'decimal', precision: 10, scale: 2, nullable: true)]
    #[Groups(['product_inventory:read', 'product_inventory:write'])]
    private ?string $minimumPrice = null;

    #[ORM\Column(name: 'maximum_price', type: 'decimal', precision: 10, scale: 2, nullable: true)]
    #[Groups(['product_inventory:read', 'product_inventory:write'])]
    private ?string $maximumPrice = null;

    /** Share (%) of the channel restock suggestion sent to a fulfillment stock; null = company default (40). */
    #[ORM\Column(name: 'restock_limit_pct', type: 'decimal', precision: 5, scale: 2, nullable: true)]
    #[Groups(['product_inventory:read', 'product_inventory:write'])]
    private ?string $restockLimitPct = null;

    /** Cap of units per shipment to a fulfillment stock. */
    #[ORM\Column(name: 'restock_max_quantity', type: 'integer', nullable: true)]
    #[Groups(['product_inventory:read', 'product_inventory:write'])]
    private ?int $restockMaxQuantity = null;

    /** Restock suggestion of the channel (e.g. Mercado Livre Full replenishment); pluggable source. */
    #[ORM\Column(name: 'restock_suggestion', type: 'integer', nullable: true)]
    #[Groups(['product_inventory:read', 'product_inventory:write'])]
    private ?int $restockSuggestion = null;

    #[ORM\Column(name: 'restock_suggestion_source', type: 'string', length: 32, nullable: true)]
    #[Groups(['product_inventory:read'])]
    private ?string $restockSuggestionSource = null;

    #[ORM\Column(name: 'restock_suggestion_at', type: 'datetime', nullable: true)]
    #[Groups(['product_inventory:read'])]
    private ?\DateTimeInterface $restockSuggestionAt = null;

    /** Stock reported by the channel for a fulfillment warehouse (information only, never own stock). */
    #[ORM\Column(name: 'external_stock', type: 'float', nullable: true)]
    #[Groups(['product_inventory:read'])]
    private ?float $externalStock = null;

    #[ORM\Column(name: 'auto_managed_at', type: 'datetime', nullable: true)]
    #[Groups(['product_inventory:read'])]
    private ?\DateTimeInterface $autoManagedAt = null;

    /** How the last calculation was made: parameters, demand, cost, results. */
    #[ORM\Column(name: 'auto_manage_log', type: 'json', nullable: true)]
    #[Groups(['product_inventory:read'])]
    private ?array $autoManageLog = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getInventory(): ?Inventory
    {
        return $this->inventory;
    }
    public function setInventory(Inventory $inventory): self
    {
        $this->inventory = $inventory;
        return $this;
    }

    public function getProduct(): ?Product
    {
        return $this->product;
    }
    public function setProduct(Product $product): self
    {
        $this->product = $product;
        return $this;
    }

    public function getAvailable(): int
    {
        return $this->available;
    }
    public function getSales(): int
    {
        return $this->sales;
    }
    public function getPurchases(): int
    {
        return $this->purchases;
    }
    public function getTransit(): int
    {
        return $this->transit;
    }

    public function setAvailable(int $v): self
    {
        throw new \RuntimeException('available não pode ser alterado manualmente.');
    }
    public function setSales(int $v): self
    {
        throw new \RuntimeException('sales não pode ser alterado manualmente.');
    }
    public function setPurchases(int $v): self
    {
        throw new \RuntimeException('purchases não pode ser alterado manualmente.');
    }
    public function setTransit(int $v): self
    {
        throw new \RuntimeException('transit não pode ser alterado manualmente.');
    }

    public function getMinimum(): int
    {
        return $this->minimum;
    }
    public function setMinimum(int $minimum): self
    {
        $this->minimum = $minimum;
        return $this;
    }

    public function getMaximum(): int
    {
        return $this->maximum;
    }
    public function setMaximum(int $maximum): self
    {
        $this->maximum = $maximum;
        return $this;
    }

    public function isAutoManageStock(): bool
    {
        return $this->autoManageStock;
    }
    public function setAutoManageStock(bool $autoManageStock): self
    {
        $this->autoManageStock = $autoManageStock;
        return $this;
    }

    public function isAutoManagePrice(): bool
    {
        return $this->autoManagePrice;
    }
    public function setAutoManagePrice(bool $autoManagePrice): self
    {
        $this->autoManagePrice = $autoManagePrice;
        return $this;
    }

    public function getMinimumPrice(): ?string
    {
        return $this->minimumPrice;
    }
    public function setMinimumPrice(?string $minimumPrice): self
    {
        $this->minimumPrice = $minimumPrice;
        return $this;
    }

    public function getMaximumPrice(): ?string
    {
        return $this->maximumPrice;
    }
    public function setMaximumPrice(?string $maximumPrice): self
    {
        $this->maximumPrice = $maximumPrice;
        return $this;
    }

    public function getRestockLimitPct(): ?string
    {
        return $this->restockLimitPct;
    }
    public function setRestockLimitPct(?string $restockLimitPct): self
    {
        $this->restockLimitPct = $restockLimitPct;
        return $this;
    }

    public function getRestockMaxQuantity(): ?int
    {
        return $this->restockMaxQuantity;
    }
    public function setRestockMaxQuantity(?int $restockMaxQuantity): self
    {
        $this->restockMaxQuantity = $restockMaxQuantity;
        return $this;
    }

    public function getRestockSuggestion(): ?int
    {
        return $this->restockSuggestion;
    }
    public function setRestockSuggestion(?int $restockSuggestion): self
    {
        $this->restockSuggestion = $restockSuggestion;
        $this->restockSuggestionSource = $restockSuggestion === null ? null : 'manual';
        $this->restockSuggestionAt = $restockSuggestion === null ? null : new \DateTime();
        return $this;
    }

    public function getRestockSuggestionSource(): ?string
    {
        return $this->restockSuggestionSource;
    }

    public function getRestockSuggestionAt(): ?\DateTimeInterface
    {
        return $this->restockSuggestionAt;
    }

    public function getExternalStock(): ?float
    {
        return $this->externalStock;
    }

    public function getAutoManagedAt(): ?\DateTimeInterface
    {
        return $this->autoManagedAt;
    }

    public function getAutoManageLog(): ?array
    {
        return $this->autoManageLog;
    }
}
