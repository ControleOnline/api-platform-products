<?php

namespace ControleOnline\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * "Avise-me quando chegar" (api-platform-products#75): a customer asked to be told when an out-of-stock product
 * is sellable again. Created by the public storefront; notified_at is set by products:stock-alert:notify.
 */
#[ORM\Table(name: 'product_stock_alert')]
#[ORM\Index(name: 'product_stock_alert_pending', columns: ['product_id', 'notified_at'])]
#[ORM\Entity]
class ProductStockAlert
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: People::class)]
    #[ORM\JoinColumn(name: 'company_id', referencedColumnName: 'id', nullable: false)]
    private People $company;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(name: 'product_id', referencedColumnName: 'id', nullable: false)]
    private Product $product;

    #[ORM\ManyToOne(targetEntity: ProductShowcase::class)]
    #[ORM\JoinColumn(name: 'showcase_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?ProductShowcase $showcase = null;

    #[ORM\ManyToOne(targetEntity: People::class)]
    #[ORM\JoinColumn(name: 'people_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?People $people = null;

    #[ORM\Column(name: 'name', type: 'string', length: 120, nullable: true)]
    private ?string $name = null;

    #[ORM\Column(name: 'email', type: 'string', length: 190, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(name: 'phone', type: 'string', length: 40, nullable: true)]
    private ?string $phone = null;

    #[ORM\Column(name: 'created_at', type: 'datetime', nullable: false)]
    private \DateTimeInterface $createdAt;

    #[ORM\Column(name: 'notified_at', type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $notifiedAt = null;

    public function __construct(People $company, Product $product)
    {
        $this->company = $company;
        $this->product = $product;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getCompany(): People { return $this->company; }
    public function getProduct(): Product { return $this->product; }
    public function getShowcase(): ?ProductShowcase { return $this->showcase; }
    public function setShowcase(?ProductShowcase $showcase): self { $this->showcase = $showcase; return $this; }
    public function getPeople(): ?People { return $this->people; }
    public function setPeople(?People $people): self { $this->people = $people; return $this; }
    public function getName(): ?string { return $this->name; }
    public function setName(?string $name): self { $this->name = $name; return $this; }
    public function getEmail(): ?string { return $this->email; }
    public function setEmail(?string $email): self { $this->email = $email; return $this; }
    public function getPhone(): ?string { return $this->phone; }
    public function setPhone(?string $phone): self { $this->phone = $phone; return $this; }
    public function getCreatedAt(): \DateTimeInterface { return $this->createdAt; }
    public function getNotifiedAt(): ?\DateTimeInterface { return $this->notifiedAt; }
    public function markNotified(): self { $this->notifiedAt = new \DateTimeImmutable(); return $this; }
}
