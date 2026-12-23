<?php

declare(strict_types=1);

namespace Fuzzphony\Tests\Fixtures\EasyAdmin\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ea_item')]
class Item
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public ?int $id = null;

    /** @var Collection<int, Tag> */
    #[ORM\ManyToMany(targetEntity: Tag::class)]
    #[ORM\JoinTable(name: 'ea_item_tag')]
    public Collection $tags;

    /** @var Collection<int, Review> */
    #[ORM\OneToMany(targetEntity: Review::class, mappedBy: 'item', cascade: ['persist', 'remove'])]
    public Collection $reviews;

    public function __construct(
        #[ORM\Column]
        public string $productName,
        #[ORM\Column]
        public string $sku,
        #[ORM\Column]
        public string $secretNote = '',
        #[ORM\Column]
        public int $price = 0,
        #[ORM\ManyToOne]
        public ?Family $family = null,
        #[ORM\Column(type: 'text', nullable: true)]
        public ?string $details = null,
        #[ORM\Column(nullable: true)]
        public ?string $brand = null,
        #[ORM\Column]
        public bool $active = true,
        #[ORM\Column]
        public string $status = 'live',
        #[ORM\Column]
        public bool $deleted = false,
        #[ORM\Column]
        public string $purchaseNote = '',
        #[ORM\Column(nullable: true)]
        public ?\DateTimeImmutable $addedAt = null,
    ) {
        $this->tags = new ArrayCollection();
        $this->reviews = new ArrayCollection();
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->productName;
    }
}
