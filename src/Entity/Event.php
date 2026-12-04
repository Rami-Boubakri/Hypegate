<?php

namespace App\Entity;

use App\Enum\EventStatus;
use App\Repository\EventRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ORM\Entity(repositoryClass: EventRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['slug'], message: 'This event slug is already in use.')]
class Event
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 200)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 200)]
    private ?string $title = null;

    #[ORM\Column(length: 220, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 220)]
    private ?string $slug = null;

    #[ORM\Column(type: Types::TEXT)]
    #[Assert\NotBlank]
    private ?string $description = null;

    // Price in millimes. Zero represents a free event.
    #[ORM\Column]
    #[Assert\NotNull(message: 'Please enter a price.')]
    #[Assert\PositiveOrZero]
    private ?int $price = null;

    #[ORM\Column(length: 255)]
    #[Assert\Length(max: 255)]
    private ?string $posterFilename = null;

    #[ORM\Column]
    #[Assert\NotNull(message: 'Please choose a start date.')]
    private ?\DateTimeImmutable $startAt = null;

    #[ORM\Column]
    #[Assert\NotNull(message: 'Please choose an end date.')]
    #[Assert\GreaterThan(
        propertyPath: 'startAt',
        message: 'The event must end after it starts.',
    )]
    private ?\DateTimeImmutable $endAt = null;

    #[ORM\Column(type: Types::STRING, enumType: EventStatus::class)]
    private EventStatus $status = EventStatus::Draft;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\ManyToOne(inversedBy: 'events')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    private ?Category $category = null;

    #[ORM\ManyToOne(inversedBy: 'events')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    private ?Venue $venue = null;

    /**
     * @var Collection<int, TicketType>
     */
    #[ORM\OneToMany(targetEntity: TicketType::class, mappedBy: 'event')]
    #[ORM\OrderBy(['price' => 'ASC', 'id' => 'ASC'])]
    private Collection $ticketTypes;

    public function __construct()
    {
        $this->ticketTypes = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getPrice(): ?int
    {
        return $this->price;
    }

    // Nullable on purpose: an emptied form field must end as a validation
    // error (NotNull below), not as a TypeError (HTTP 500) in the setter.
    public function setPrice(?int $price): static
    {
        $this->price = $price;

        return $this;
    }

    public function getPosterFilename(): ?string
    {
        return $this->posterFilename;
    }

    /**
     * A poster is required, so null never clears it. EasyAdmin sends null when
     * an event is saved without a new upload and the current file is missing
     * on disk; the stored filename is kept instead of failing with a 500.
     */
    public function setPosterFilename(?string $posterFilename): static
    {
        if (null === $posterFilename || '' === $posterFilename) {
            return $this;
        }

        $this->posterFilename = $posterFilename;

        return $this;
    }

    public function getStartAt(): ?\DateTimeImmutable
    {
        return $this->startAt;
    }

    // Nullable on purpose: an emptied form field must end as a validation
    // error (NotNull below), not as a TypeError (HTTP 500) in the setter.
    public function setStartAt(?\DateTimeImmutable $startAt): static
    {
        $this->startAt = $startAt;

        return $this;
    }

    public function getEndAt(): ?\DateTimeImmutable
    {
        return $this->endAt;
    }

    // Nullable on purpose: an emptied form field must end as a validation
    // error (NotNull below), not as a TypeError (HTTP 500) in the setter.
    public function setEndAt(?\DateTimeImmutable $endAt): static
    {
        $this->endAt = $endAt;

        return $this;
    }

    public function getStatus(): EventStatus
    {
        return $this->status;
    }

    public function setStatus(EventStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getCategory(): ?Category
    {
        return $this->category;
    }

    public function setCategory(?Category $category): static
    {
        $this->category = $category;

        return $this;
    }

    public function getVenue(): ?Venue
    {
        return $this->venue;
    }

    public function setVenue(?Venue $venue): static
    {
        $this->venue = $venue;

        return $this;
    }

    #[ORM\PrePersist]
    public function initializeTimestamps(): void
    {
        $now = new \DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    #[ORM\PreUpdate]
    public function refreshUpdatedAt(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * @return Collection<int, TicketType>
     */
    public function getTicketTypes(): Collection
    {
        return $this->ticketTypes;
    }

    public function addTicketType(TicketType $ticketType): static
    {
        if (!$this->ticketTypes->contains($ticketType)) {
            $this->ticketTypes->add($ticketType);
            $ticketType->setEvent($this);
        }

        return $this;
    }

    public function removeTicketType(TicketType $ticketType): static
    {
        if ($this->ticketTypes->removeElement($ticketType)) {
            // set the owning side to null (unless already changed)
            if ($ticketType->getEvent() === $this) {
                $ticketType->setEvent(null);
            }
        }

        return $this;
    }

    /**
     * Price of the cheapest ticket type in millimes ("From 25.000 TND" on the
     * catalogue), or null when the event has no ticket types yet.
     */
    public function getLowestTicketPrice(): ?int
    {
        $lowest = null;
        foreach ($this->ticketTypes as $ticketType) {
            $price = $ticketType->getPrice();
            if ($price !== null && ($lowest === null || $price < $lowest)) {
                $lowest = $price;
            }
        }

        return $lowest;
    }

    /**
     * Tickets that can still be sold, all ticket types together.
     */
    public function getTicketsLeft(): int
    {
        $left = 0;
        foreach ($this->ticketTypes as $ticketType) {
            $left += $ticketType->getTicketsLeft();
        }

        return $left;
    }

    /**
     * True when the event has ticket types but none of them has a ticket left.
     * An event without ticket types is "not available yet", not sold out.
     */
    public function isSoldOut(): bool
    {
        return !$this->ticketTypes->isEmpty() && $this->getTicketsLeft() === 0;
    }


    #[Assert\Callback]
    public function validateTicketCapacity(ExecutionContextInterface $context): void
    {
        $capacity = $this->venue?->getCapacity();

        if ($capacity === null) {
            return;
        }

        $totalQuantity = 0;

        foreach ($this->ticketTypes as $ticketType) {
            $totalQuantity += $ticketType->getQuantity() ?? 0;
        }

        if ($totalQuantity > $capacity) {
            $context->buildViolation('The total ticket quantity cannot exceed the venue capacity.')
                ->atPath('ticketTypes')
                ->addViolation();
        }
    }
}