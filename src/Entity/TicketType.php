<?php

namespace App\Entity;

use App\Repository\TicketTypeRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: TicketTypeRepository::class)]
class TicketType
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 50)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 50)]
    private ?string $name = null;

    #[ORM\Column]
    #[Assert\NotNull(message: 'Please enter a quantity.')]
    #[Assert\Positive]
    private ?int $quantity = null;

    #[ORM\Column]
    #[Assert\PositiveOrZero]
    #[Assert\LessThanOrEqual(
        propertyPath: 'quantity',
        message: 'The number of sold tickets cannot exceed the quantity.',
    )]
    private int $sold = 0;

    #[ORM\ManyToOne(inversedBy: 'ticketTypes')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    private ?Event $event = null;

    // Price of one ticket in millimes (25000 = 25.000 TND), the same unit as
    // Event::$price and ReservationItem::$unitPrice. Zero means a free ticket.
    #[ORM\Column]
    #[Assert\NotNull(message: 'Please enter a price.')]
    #[Assert\PositiveOrZero]
    private ?int $price = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getQuantity(): ?int
    {
        return $this->quantity;
    }

    // Nullable on purpose: an emptied form field must end as a validation
    // error (NotNull below), not as a TypeError (HTTP 500) in the setter.
    public function setQuantity(?int $quantity): static
    {
        $this->quantity = $quantity;

        return $this;
    }

    public function getSold(): int
    {
        return $this->sold;
    }

    public function setSold(int $sold): static
    {
        $this->sold = $sold;

        return $this;
    }

    public function getEvent(): ?Event
    {
        return $this->event;
    }

    public function setEvent(?Event $event): static
    {
        $this->event = $event;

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

    /**
     * Tickets that can still be sold (never negative).
     */
    public function getTicketsLeft(): int
    {
        return max(0, ($this->quantity ?? 0) - $this->sold);
    }

    public function isSoldOut(): bool
    {
        return $this->getTicketsLeft() === 0;
    }

    /**
     * Takes $quantity tickets from the stock. Call it only while the row is
     * locked (SELECT ... FOR UPDATE) so two buyers cannot take the same seat.
     *
     * @throws \LogicException if there are not enough tickets left
     */
    public function reserve(int $quantity): static
    {
        if ($quantity < 1 || $quantity > $this->getTicketsLeft()) {
            throw new \LogicException(sprintf('Cannot reserve %d ticket(s): only %d left.', $quantity, $this->getTicketsLeft()));
        }

        $this->sold += $quantity;

        return $this;
    }

    /**
     * Gives $quantity tickets back to the stock (cancellation). The counter
     * never goes below zero, even if the data was edited by hand.
     */
    public function release(int $quantity): static
    {
        $this->sold = max(0, $this->sold - max(0, $quantity));

        return $this;
    }
}