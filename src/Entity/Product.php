<?php

namespace ControleOnline\Entity;

use Symfony\Component\Serializer\Attribute\Groups;

use ApiPlatform\Doctrine\Orm\Filter\ExistsFilter;
use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ControleOnline\Filter\RandomOrderFilter;
use ControleOnline\Filter\ProductCategoryTreeFilter;

use ControleOnline\Repository\ProductRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ApiResource(
    operations: [
        new Get(security: 'is_granted(\'PUBLIC_ACCESS\')'),
        new Put(security: 'is_granted(\'ROLE_HUMAN\')', denormalizationContext: ['groups' => ['product:write']]),
        new Delete(security: 'is_granted(\'ROLE_HUMAN\')'),
        new Post(securityPostDenormalize: 'is_granted(\'ROLE_HUMAN\')'),
        new GetCollection(
            security: 'is_granted(\'PUBLIC_ACCESS\')',
            fetchPartial: true,
        ),
    ],
    formats: ['jsonld', 'json', 'html', 'jsonhal', 'csv' => ['text/csv']],
    normalizationContext: ['groups' => ['product:read']],
    denormalizationContext: ['groups' => ['product:write']]
)]
#[ApiFilter(OrderFilter::class, properties: ['product', 'price', 'description'])]
#[ApiFilter(RandomOrderFilter::class)]
#[ORM\Table(name: 'product')]
#[ORM\Index(name: 'product_unity_id', columns: ['product_unity_id'])]
#[ORM\Index(name: 'IDX_D34A04AD979B1AD6', columns: ['company_id'])]
#[ORM\Index(name: 'default_out_inventory_id', columns: ['default_out_inventory_id'])]
#[ORM\Index(name: 'default_in_inventory_id', columns: ['default_in_inventory_id'])]
#[ORM\UniqueConstraint(name: 'company_id', columns: ['company_id', 'sku'])]
#[ORM\Entity(repositoryClass: ProductRepository::class)]
#[ORM\HasLifecycleCallbacks]
class Product
{
    private const SERVICE_TYPE = 'service';

    /** Billing-oriented unit patterns accepted for type=service (pt/en). */
    private const SERVICE_BILLING_PATTERNS = [
        '/\\bmes\\b|mens|month/',
        '/\\bsem\\b|seman|week/',
        '/quinzen/',
        '/bimens|bimes|bimestre/',
        '/trimes|quarter/',
        '/semes/',
        '/anual|year/',
        '/\\bhr\\b|hora|hour/',
        '/\\bdia\\b|diar|day/',
        '/unitar|execucao unica|execucao|avuls|\\bun\\b|\\bund\\b|unic[ao]?/',
        '/atend|sess/',
    ];
    #[ApiFilter(filterClass: SearchFilter::class, properties: ['id' => 'exact'])]
    #[ORM\Column(name: 'id', type: 'integer', nullable: false)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[Groups(['product_category:read', 'product_inventory:read', 'product:read', 'product_people:read', 'orders-queue:read', 'order_product:read', 'tracking:read'])]
    private $id;

    #[Groups(['product_category:read', 'product:read', 'orders-queue:read', 'product_group_product:read', 'order_product:read', 'order_product_queue:read', 'order:read', 'order_details:read', 'order:write',  'product:write'])]
    private $extraData = null;


    #[ApiFilter(filterClass: SearchFilter::class, properties: ['product' => 'partial'])]
    #[ORM\Column(name: 'product', type: 'string', length: 255, nullable: true)]
    #[Groups(['product_category:read', 'product_inventory:read', 'product:read', 'product_people:read', 'orders-queue:read', 'product_group_product:read', 'order_product:read', 'order_product_queue:read', 'order:read', 'order_details:read', 'order:write',  'product:write', 'tracking:read'])]
    private $product;

    #[ApiFilter(filterClass: ExistsFilter::class, properties: ['productFiles', 'queue'])]
    #[ApiFilter(filterClass: SearchFilter::class, properties: ['productFiles.file.fileType' => 'exact'])]
    #[ORM\OneToMany(targetEntity: ProductFile::class, mappedBy: 'product')]
    #[Groups(['product_inventory:read', 'product:read', 'orders-queue:read', 'product_category:read', 'order_details:read', 'order:write', 'order_product:read'])]
    private $productFiles;

    #[ApiFilter(ProductCategoryTreeFilter::class)]
    #[ORM\OneToMany(targetEntity: ProductCategory::class, mappedBy: 'product')]
    private $productCategory;

    #[ORM\OneToMany(targetEntity: ProductPeople::class, mappedBy: 'product')]
    #[Groups(['product:read'])]
    private $productPeople;

    #[ApiFilter(filterClass: SearchFilter::class, properties: ['sku' => 'partial'])]
    #[ORM\Column(name: 'sku', type: 'string', length: 32, nullable: true, options: ['default' => 'NULL'])]
    #[Groups(['product_category:read', 'product_inventory:read', 'product:read', 'product_people:read', 'orders-queue:read', 'product_group_product:read', 'order_product:read', 'order_product_queue:read', 'order:read', 'order_details:read', 'order:write',  'product:write'])]
    private $sku = null;

    #[ApiFilter(filterClass: SearchFilter::class, properties: ['type' => 'exact'])]
    #[ORM\Column(name: 'type', type: 'string', length: 0, nullable: false, options: ['default' => "'product'"])]
    #[Groups(['product_category:read', 'product_inventory:read', 'product:read', 'product_people:read', 'orders-queue:read', 'product_group_product:read', 'order_product:read', 'order_product_queue:read', 'order:read', 'order_details:read', 'order:write',  'product:write', 'tracking:read'])]
    private $type = 'product';

    #[ORM\Column(name: 'price', type: 'float', precision: 10, scale: 0, nullable: false)]
    #[Groups(['product_category:read', 'product_inventory:read', 'product:read', 'product_people:read', 'orders-queue:read', 'product_group_product:read', 'order_product:read', 'order_product_queue:read', 'order:read', 'order_details:read', 'order:write',  'product:write'])]
    private $price = 0;

    #[ApiFilter(filterClass: SearchFilter::class, properties: ['productCondition' => 'exact'])]
    #[ORM\Column(name: 'product_condition', type: 'string', length: 0, nullable: false, options: ['default' => "'new'"])]
    #[Groups(['product_category:read', 'product_inventory:read', 'product:read', 'product_people:read', 'orders-queue:read', 'product_group_product:read', 'order_product:read', 'order_product_queue:read', 'order:read', 'order_details:read', 'order:write',  'product:write'])]
    private $productCondition = 'new';

    #[ORM\Column(name: 'description', type: 'string', length: 0, nullable: false)]
    #[Groups(['product_category:read', 'product_inventory:read', 'product:read', 'product_people:read', 'orders-queue:read', 'product_group_product:read', 'order_product:read', 'order_product_queue:read', 'order:read', 'order_details:read', 'order:write',  'product:write'])]
    private $description = '';

    /**
     * Product cost when no supplier has one (api-platform-products#48): a real cost (CSV of real costs, ML purchase).
     * costEstimated = 1 marks an old estimate (share of the sale price): the estimate no longer exists and is ignored
     * by the price floor (api-platform-products#26).
     */
    #[ORM\Column(name: 'cost_price', type: 'decimal', precision: 12, scale: 4, nullable: true)]
    #[Groups(['product:read'])]
    private $costPrice = null;

    #[ORM\Column(name: 'cost_estimated', type: 'boolean', nullable: false, options: ['default' => 0])]
    #[Groups(['product:read'])]
    private $costEstimated = false;

    #[ORM\Column(name: 'cost_source', type: 'string', length: 40, nullable: true)]
    #[Groups(['product:read'])]
    private $costSource = null;

    #[ORM\Column(name: 'cost_updated_at', type: 'datetime', nullable: true)]
    private $costUpdatedAt = null;

    /** Price snapshot used as the floor of the automatic minimum price while the cost is an estimate (#48). */
    #[ORM\Column(name: 'price_floor', type: 'decimal', precision: 12, scale: 2, nullable: true)]
    #[Groups(['product:read'])]
    private $priceFloor = null;

    #[ORM\Column(name: 'price_floor_at', type: 'datetime', nullable: true)]
    private $priceFloorAt = null;

    #[ApiFilter(filterClass: SearchFilter::class, properties: ['featured' => 'exact'])]
    #[ORM\Column(name: 'featured', type: 'boolean', nullable: false, options: ['default' => '0'])]
    #[Groups(['product_category:read', 'product_inventory:read', 'product:read', 'orders-queue:read', 'product_group_product:read', 'order_product:read', 'order_product_queue:read', 'order:read', 'order_details:read', 'order:write',  'product:write'])]
    private $featured = false;

    #[ApiFilter(filterClass: SearchFilter::class, properties: ['active' => 'exact'])]
    #[ORM\Column(name: 'active', type: 'boolean', nullable: false, options: ['default' => '1'])]
    #[Groups(['product_category:read', 'product_inventory:read', 'product:read', 'product_people:read', 'orders-queue:read', 'product_group_product:read', 'order_product:read', 'order_product_queue:read', 'order:read', 'order_details:read', 'order:write',  'product:write'])]
    private $active = true;

    #[ApiFilter(filterClass: SearchFilter::class, properties: ['company' => 'exact'])]
    #[ORM\JoinColumn(name: 'company_id', referencedColumnName: 'id')]
    #[ORM\ManyToOne(targetEntity: People::class)]
    #[Groups(['product_category:read', 'product_inventory:read', 'product:read', 'orders-queue:read', 'product_group_product:read', 'order_product:read', 'order_product_queue:read', 'order:read', 'order:write',  'product:write'])]
    private $company;

    #[ORM\JoinColumn(name: 'product_unity_id', referencedColumnName: 'id')]
    #[ORM\ManyToOne(targetEntity: ProductUnity::class)]
    #[Groups(['product_category:read', 'product_inventory:read', 'product:read', 'orders-queue:read', 'product_group_product:read', 'order_product:read', 'order_product_queue:read', 'order:read', 'order_details:read', 'order:write',  'product:write'])]
    private $productUnit;

    #[ORM\JoinColumn(name: 'queue_id', referencedColumnName: 'id')]
    #[ORM\ManyToOne(targetEntity: Queue::class)]
    #[ApiFilter(filterClass: SearchFilter::class, properties: ['queue' => 'exact'])]
    #[Groups(['product_category:read', 'product_inventory:read', 'product:read', 'orders-queue:read', 'product_group_product:read', 'order_product:read', 'order_product_queue:read', 'order:read', 'order_details:read', 'order:write',  'product:write'])]
    private $queue;

    #[ApiFilter(filterClass: SearchFilter::class, properties: ['defaultOutInventory' => 'exact'])]
    #[ORM\JoinColumn(name: 'default_out_inventory_id', referencedColumnName: 'id', nullable: true)]
    #[ORM\ManyToOne(targetEntity: Inventory::class)]
    #[Groups(['product_inventory:read', 'product:read', 'orders-queue:read', 'product:write'])]
    private $defaultOutInventory;

    #[ApiFilter(filterClass: SearchFilter::class, properties: ['defaultInInventory' => 'exact'])]
    #[ORM\JoinColumn(name: 'default_in_inventory_id', referencedColumnName: 'id', nullable: true)]
    #[ORM\ManyToOne(targetEntity: Inventory::class)]
    #[Groups(['product_inventory:read', 'product:read', 'orders-queue:read', 'product:write'])]
    private $defaultInInventory;

    public function __construct()
    {
        $this->productFiles = new ArrayCollection();
        $this->productCategory = new ArrayCollection();
        $this->productPeople = new ArrayCollection();
    }

    public function getId()
    {
        return $this->id;
    }

    public function setId($id): self
    {
        $this->id = $id;
        return $this;
    }

    public function getProduct(): string
    {
        return $this->product;
    }

    public function setProduct(string $product): self
    {
        $this->product = $product;
        return $this;
    }

    public function getSku(): ?string
    {
        return $this->sku;
    }

    public function setSku(?string $sku): self
    {
        $this->sku = $sku;
        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): self
    {
        $this->type = $type;
        return $this;
    }

    public function getPrice(): float
    {
        return $this->price;
    }

    public function setPrice(float $price): self
    {
        $this->price = $price;
        return $this;
    }

    public function getProductCondition(): string
    {
        return $this->productCondition;
    }

    public function setProductCondition(string $productCondition): self
    {
        $this->productCondition = $productCondition;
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

    public function getCompany(): ?People
    {
        return $this->company;
    }

    public function setCompany(People $company): self
    {
        $this->company = $company;
        return $this;
    }

    public function getProductUnit(): ProductUnity
    {
        return $this->productUnit;
    }

    public function setProductUnit(ProductUnity $productUnit): self
    {
        $this->productUnit = $productUnit;
        return $this;
    }

    public function getDescription()
    {
        return $this->description;
    }

    public function setDescription($description): self
    {
        $this->description = $description;
        return $this;
    }

    public function getQueue()
    {
        return $this->queue;
    }

    public function setQueue($queue): self
    {
        $this->queue = $queue;
        return $this;
    }

    public function getProductFiles(): Collection
    {
        return $this->productFiles;
    }

    public function getProductCategory(): Collection
    {
        return $this->productCategory;
    }

    public function getProductPeople(): Collection
    {
        return $this->productPeople;
    }

    public function addProductPeople(ProductPeople $productPeople): self
    {
        if (!$this->productPeople->contains($productPeople)) {
            $this->productPeople[] = $productPeople;
            $productPeople->setProduct($this);
        }

        return $this;
    }

    public function removeProductPeople(ProductPeople $productPeople): self
    {
        if ($this->productPeople->removeElement($productPeople) && $productPeople->getProduct() === $this) {
            $productPeople->setProduct(null);
        }

        return $this;
    }

    public function getFeatured(): bool
    {
        return $this->featured;
    }

    public function setFeatured(bool $featured): self
    {
        $this->featured = $featured;
        return $this;
    }

    public function getDefaultOutInventory(): ?Inventory
    {
        return $this->defaultOutInventory;
    }

    public function setDefaultOutInventory(?Inventory $defaultOutInventory): self
    {
        $this->defaultOutInventory = $defaultOutInventory;
        return $this;
    }

    public function getDefaultInInventory(): ?Inventory
    {
        return $this->defaultInInventory;
    }

    public function setDefaultInInventory(?Inventory $defaultInInventory): self
    {
        $this->defaultInInventory = $defaultInInventory;
        return $this;
    }

    public function setExtraData($extraData): self
    {
        $this->extraData = $extraData;
        return $this;
    }

    public function getExtraData()
    {
        return $this->extraData;
    }

    public function getCostPrice(): ?float
    {
        return $this->costPrice === null ? null : (float) $this->costPrice;
    }

    public function isCostEstimated(): bool
    {
        return (bool) $this->costEstimated;
    }

    public function getCostSource(): ?string
    {
        return $this->costSource;
    }

    public function getCostUpdatedAt(): ?\DateTimeInterface
    {
        return $this->costUpdatedAt;
    }

    public function getPriceFloor(): ?float
    {
        return $this->priceFloor === null ? null : (float) $this->priceFloor;
    }

    public function getPriceFloorAt(): ?\DateTimeInterface
    {
        return $this->priceFloorAt;
    }

    public function getUseStock(): ?bool
    {
        return $this->useStock === null ? null : (bool) $this->useStock;
    }

    public function setUseStock(?bool $useStock): self
    {
        $this->useStock = $useStock;
        return $this;
    }

    public function getSellWithoutStock(): ?bool
    {
        return $this->sellWithoutStock === null ? null : (bool) $this->sellWithoutStock;
    }

    public function setSellWithoutStock(?bool $sellWithoutStock): self
    {
        $this->sellWithoutStock = $sellWithoutStock;
        return $this;
    }

    public function getShowOutOfStock(): ?bool
    {
        return $this->showOutOfStock === null ? null : (bool) $this->showOutOfStock;
    }

    public function setShowOutOfStock(?bool $showOutOfStock): self
    {
        $this->showOutOfStock = $showOutOfStock;
        return $this;
    }

    /**
     * Current unit cost: cost price of the preferred supplier (lowest priority, then cheapest)
     * (api-platform-products#27), else the product cost (real or estimated, api-platform-products#48).
     * Null when there is no cost at all.
     */
    #[Groups(['product:read'])]
    public function getCurrentCost(): ?float
    {
        $supplier = $this->getSupplierCost();
        if ($supplier !== null) {
            return $supplier;
        }
        $own = $this->getCostPrice();

        return $own !== null && $own > 0 ? $own : null;
    }

    /** True when the current cost is an estimate (no supplier cost and the product cost is flagged as estimated). */
    #[Groups(['product:read'])]
    public function getCurrentCostEstimated(): bool
    {
        return $this->getSupplierCost() === null && $this->getCurrentCost() !== null && $this->isCostEstimated();
    }

    /** supplier | the product cost_source (real_csv, estimated_ml_listing, estimated_product_price…) | null. */
    #[Groups(['product:read'])]
    public function getCurrentCostSource(): ?string
    {
        if ($this->getSupplierCost() !== null) {
            return 'supplier';
        }

        return $this->getCurrentCost() !== null ? ($this->costSource ?? ($this->isCostEstimated() ? 'estimated' : 'product')) : null;
    }

    private function getSupplierCost(): ?float
    {
        $best = null;
        foreach ($this->productPeople ?? [] as $productPeople) {
            if (!$productPeople instanceof ProductPeople) {
                continue;
            }
            $cost = (float) ($productPeople->getCostPrice() ?? 0);
            if ($cost <= 0) {
                continue;
            }
            $rank = [(int) $productPeople->getPriority(), $cost];
            if ($best === null || $rank < $best) {
                $best = $rank;
            }
        }

        return $best === null ? null : (float) $best[1];
    }

    /** Profit margin on the sale price: (price − cost) / price × 100. */
    #[Groups(['product:read'])]
    public function getProfitMarginPct(): ?float
    {
        return \ControleOnline\Service\AutoManage\AutoManageCalculator::marginPct((float) $this->price, $this->getCurrentCost());
    }

    /**
     * Minimal production-ordering projection used by the Tracking display.
     *
     * Category names are intentionally omitted: Tracking uses this only as an
     * internal stable rank and never renders catalog categories.
     */
    #[Groups(['tracking:read', 'order_conference:read'])]
    public function getTrackingCategory(): ?array
    {
        $rootCategories = [];

        foreach ($this->productCategory as $productCategory) {
            $category = $productCategory->getCategory();
            $visited = [];

            while ($category->getParent() instanceof Category) {
                $categoryId = (int) $category->getId();
                if (isset($visited[$categoryId])) {
                    break;
                }

                $visited[$categoryId] = true;
                $category = $category->getParent();
            }

            $rootCategoryId = (int) $category->getId();
            if ($rootCategoryId > 0) {
                $rootCategories[$rootCategoryId] = $category;
            }
        }

        if ($rootCategories === []) {
            return null;
        }

        uasort($rootCategories, static function (Category $left, Category $right): int {
            $leftOrder = $left->getSortOrder();
            $rightOrder = $right->getSortOrder();

            if ($leftOrder !== $rightOrder) {
                if ($leftOrder === null) {
                    return 1;
                }
                if ($rightOrder === null) {
                    return -1;
                }

                return $leftOrder <=> $rightOrder;
            }

            $nameComparison = strcasecmp((string) $left->getName(), (string) $right->getName());
            return $nameComparison !== 0
                ? $nameComparison
                : (int) $left->getId() <=> (int) $right->getId();
        });

        $rootCategory = reset($rootCategories);
        $rootCategoryId = (int) $rootCategory->getId();

        return [
            'id' => $rootCategoryId,
            'rank' => $rootCategory->getSortOrder(),
        ];
    }

    /**
     * Services must use a billing unit (monthly, hourly, daily, unit, session),
     * not a physical inventory unit (kg, ml, m).
     */
    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function validateServiceUnitCompatibility(): void
    {
        if ($this->type !== self::SERVICE_TYPE) {
            return;
        }

        if (!($this->productUnit instanceof ProductUnity)) {
            return;
        }

        if ($this->isCompatibleServiceUnit($this->productUnit)) {
            return;
        }

        $label = $this->productUnit->getDescription() ?: $this->productUnit->getProductUnit();

        throw new \InvalidArgumentException(
            sprintf(
                'Produtos do tipo service aceitam apenas unidades de cobranca compativeis com execucao unica ou recorrencia. Unidade "%s" e invalida.',
                $label
            )
        );
    }

    private function isCompatibleServiceUnit(ProductUnity $productUnit): bool
    {
        $normalized = $this->normalizeServiceUnitLabel(implode(' ', array_filter([
            $productUnit->getProductUnit(),
            $productUnit->getDescription(),
        ])));

        if ($normalized === '') {
            return false;
        }

        foreach (self::SERVICE_BILLING_PATTERNS as $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                return true;
            }
        }

        return false;
    }

    private function normalizeServiceUnitLabel(string $value): string
    {
        // Strip combining marks without requiring the intl Normalizer extension.
        $normalized = preg_replace('/[\x{0300}-\x{036f}]/u', '', $value) ?? $value;

        return strtolower(trim($normalized));
    }
}
