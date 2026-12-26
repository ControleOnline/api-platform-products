<?php
namespace ControleOnline\Entity;

use Symfony\Component\Serializer\Attribute\Groups;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\OrderFilter;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use ControleOnline\Entity\People;
use ControleOnline\Repository\InventoryRepository;


#[ORM\Table(name: 'inventory')]
#[ORM\Index(name: 'people_id', columns: ['people_id'])]
#[ORM\Entity(repositoryClass: InventoryRepository::class)]
#[ApiResource(
    formats: ['jsonld', 'json', 'html', 'jsonhal', 'csv' => 'text/csv'],
    normalizationContext: ['groups' => ['inventory:read']],
    denormalizationContext: ['groups' => ['inventory:write']],
    operations: [
        new GetCollection(security: "is_granted('PUBLIC_ACCESS')"),
        new Get(security: "is_granted('PUBLIC_ACCESS')"),
        new Post(securityPostDenormalize: "is_granted('ROLE_HUMAN')"),
        new Put(
            security: "is_granted('ROLE_HUMAN')",
            denormalizationContext: ['groups' => ['inventory:write']]
        ),
        new Delete(security: "is_granted('ROLE_HUMAN')")
    ]
)]
#[ApiFilter(OrderFilter::class, properties: ['inventory', 'type'])]
#[ApiFilter(SearchFilter::class, properties: [
    'id' => 'exact',
    'inventory' => 'partial',
    'type' => 'exact',
    'people' => 'exact'
])]
class Inventory
{
    /** Marketplace warehouse (e.g. Mercado Livre Full): the channel counts it, it is never own stock (api-platform-products#27). */
    public const TYPE_FULFILLMENT = 'fulfillment';

    /**
     * Stock that belongs to a dropshipping supplier (api-platform-integration#533): the supplier ships it, so it is
     * never own stock and never Full. `supplier` points to the supplier people.
     */
    public const TYPE_DROPSHIPPING = 'dropshipping';

    #[ORM\Column(name: 'id', type: 'integer', nullable: false)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[Groups(['inventory:read', 'inventory:write'])]
    private $id;

    #[ORM\Column(name: 'inventory', type: 'string', length: 255, nullable: false)]
    #[Groups(['inventory:read', 'inventory:write'])]
    private $inventory;

    #[ORM\Column(name: 'type', type: 'string', length: 50, nullable: false)]
    #[Groups(['inventory:read', 'inventory:write'])]
    private $type;

    #[ORM\ManyToOne(targetEntity: People::class)]
    #[ORM\JoinColumn(name: 'people_id', referencedColumnName: 'id', nullable: false)]
    #[Groups(['inventory:read', 'inventory:write'])]
    private $people;

    /** Dropshipping supplier that owns this stock (only for type dropshipping). */
    #[ORM\ManyToOne(targetEntity: People::class)]
    #[ORM\JoinColumn(name: 'supplier_id', referencedColumnName: 'id', nullable: true)]
    #[Groups(['inventory:read', 'inventory:write'])]
    private $supplier;

    /**
     * Showcases (marketplaces/channels) that sell from this warehouse.
     *
     * @var Collection<int, ProductShowcase>
     */
    #[ORM\ManyToMany(targetEntity: ProductShowcase::class, mappedBy: 'inventories')]
    #[Groups(['inventory:read'])]
    private Collection $showcases;


    public function __construct()
    {
        $this->showcases = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): self
    {
        $this->id = $id;
        return $this;
    }

    public function getInventory(): ?string
    {
        return $this->inventory;
    }

    public function setInventory(string $inventory): self
    {
        $this->inventory = $inventory;
        return $this;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(string $type): self
    {
        $this->type = $type;
        return $this;
    }

    public function getPeople(): ?People
    {
        return $this->people;
    }

    public function setPeople(People $people): self
    {
        $this->people = $people;
        return $this;
    }

    public function getSupplier(): ?People
    {
        return $this->supplier;
    }

    public function setSupplier(?People $supplier): self
    {
        $this->supplier = $supplier;
        return $this;
    }

    public function isDropshipping(): bool
    {
        return \ControleOnline\Service\AutoManage\AutoManageCalculator::isDropshippingInventory($this->type);
    }

    /** @return Collection<int, ProductShowcase> */
    public function getShowcases(): Collection
    {
        return $this->showcases;
    }

    public function isFulfillment(): bool
    {
        return \ControleOnline\Service\AutoManage\AutoManageCalculator::isFulfillmentInventory($this->type, $this->inventory);
    }
}
