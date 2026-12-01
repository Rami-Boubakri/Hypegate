<?php

namespace App\Entity;

use App\Enum\ReservationStatus;
use App\Repository\ReservationRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ReservationRepository::class)]
#[ORM\Index(name: 'idx_reservation_created_at', columns: ['created_at'])]
#[UniqueEntity(fields: ['reference'])]
class Reservation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    // Random public code such as EVT-8F3K2Q. Used in URLs instead of the id.
    #[ORM\Column(length: 12, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 12)]
    private ?string $reference = null;

    #[ORM\Column(enumType: ReservationStatus::class)]
    private ReservationStatus $status = ReservationStatus::Pending;

    // Sum of the items in millimes (same unit as Event::$price).
    // Computed server-side, never read from the request.
    #[ORM\Column]
    #[Assert\PositiveOrZero]
    private int $totalAmount = 0;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    private ?User $user = null;

    /**
     * @var Collection<int, ReservationItem>
     */
    #[ORM\OneToMany(targetEntity: ReservationItem::class, mappedBy: 'reservation', cascade: ['persist'], orphanRemoval: true)]
    #[Assert\Count(min: 1)]
    #[Assert\Valid]
    private Collection $items;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->items = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function setReference(string $reference): static
    {
        $this->reference = $reference;

        return $this;
    }

    public function getStatus(): ReservationStatus
    {
        return $this->status;
    }

    public function setStatus(ReservationStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getTotalAmount(): int
    {
        return $this->totalAmount;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(User $user): static
    {
        $this->user = $user;

        return $this;
    }

    /**
     * @return Collection<int, ReservationItem>
     */
    public function getItems(): Collection
    {
        return $this->items;
    }

    public function addItem(ReservationItem $item): static
    {
        if (!$this->items->contains($item)) {
            $this->items->add($item);
            $item->setReservation($this);
        }
        $this->recalculateTotal();

        return $this;
    }

    public function removeItem(ReservationItem $item): static
    {
        $this->items->removeElement($item);
        $this->recalculateTotal();

        return $this;
    }

    public function getTicketCount(): int
    {
        $count = 0;
        foreach ($this->items as $item) {
            $count += $item->getQuantity();
        }

        return $count;
    }

    public function canBeCancelled(?\DateTimeImmutable $now = null): bool
    {
        if ($this->status !== ReservationStatus::Confirmed || $this->items->isEmpty()) {
            return false;
        }

        $now ??= new \DateTimeImmutable();
        foreach ($this->items as $item) {
            $event = $item->getEvent();
            if ($event === null || $event->getStartAt() === null || $event->getStartAt() <= $now) {
                return false;
            }
        }

        return true;
    }

    public function cancel(): static
    {
        if ($this->status !== ReservationStatus::Confirmed) {
            throw new \LogicException('Only confirmed reservations can be cancelled.');
        }

        $this->status = ReservationStatus::Cancelled;

        // Give the tickets back so they can be sold again. Items booked
        // before ticket types existed have no ticket type and are skipped.
        foreach ($this->items as $item) {
            $item->getTicketType()?->release($item->getQuantity());
        }

        return $this;
    }

    /**
     * The total is always derived from the items (quantity x unit price
     * snapshot), so there is no setter that could be fed a forged amount.
     */
    private function recalculateTotal(): void
    {
        $total = 0;
        foreach ($this->items as $item) {
            $total += $item->getSubtotal();
        }
        $this->totalAmount = $total;
    }
}