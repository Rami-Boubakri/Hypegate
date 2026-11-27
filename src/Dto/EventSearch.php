<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

class EventSearch
{
    // Upper limits for the catalogue filters; bigger values are ignored.
    public const int MAX_PRICE_TND = 100000;
    public const int MAX_MIN_TICKETS = 10000;

    #[Assert\Length(max: 100)]
    private ?string $q = null;

    private ?string $category = null;

    private ?string $city = null;

    private ?\DateTimeImmutable $from = null;

    private ?\DateTimeImmutable $to = null;

    // Highest ticket price the visitor wants to pay, in TND (25.5 = 25.500 TND).
    // Ticket prices are stored in millimes; see getMaxPriceInMillimes().
    #[Assert\PositiveOrZero(message: 'The maximum price cannot be negative.')]
    #[Assert\LessThanOrEqual(value: self::MAX_PRICE_TND, message: 'The maximum price cannot be higher than {{ compared_value }} TND.')]
    private ?float $maxPrice = null;

    // Only events with at least this many tickets left (all ticket types together).
    #[Assert\Range(min: 1, max: self::MAX_MIN_TICKETS, notInRangeMessage: 'Please enter a number between {{ min }} and {{ max }}.')]
    private ?int $minTickets = null;

    // Hide events that are sold out (or have no ticket types yet).
    private bool $availableOnly = false;

    public function getQ(): ?string
    {
        return $this->q;
    }

    public function setQ(?string $q): static
    {
        $q = $q !== null ? trim($q) : null;
        $this->q = $q === '' ? null : $q;

        return $this;
    }

    public function getCategory(): ?string
    {
        return $this->category;
    }

    public function setCategory(?string $category): static
    {
        $category = $category !== null ? trim($category) : null;
        $this->category = $category === '' ? null : $category;

        return $this;
    }

    public function getCity(): ?string
    {
        return $this->city;
    }

    public function setCity(?string $city): static
    {
        $city = $city !== null ? trim($city) : null;
        $this->city = $city === '' ? null : $city;

        return $this;
    }

    public function getFrom(): ?\DateTimeImmutable
    {
        return $this->from;
    }

    public function setFrom(?\DateTimeImmutable $from): static
    {
        $this->from = $from;

        return $this;
    }

    public function getTo(): ?\DateTimeImmutable
    {
        return $this->to;
    }

    public function setTo(?\DateTimeImmutable $to): static
    {
        $this->to = $to;

        return $this;
    }

    public function getMaxPrice(): ?float
    {
        return $this->maxPrice;
    }

    public function setMaxPrice(?float $maxPrice): static
    {
        $this->maxPrice = $maxPrice;

        return $this;
    }

    /**
     * The max price converted to millimes (the unit of TicketType::$price),
     * or null when the filter is not used. 25.5 TND becomes 25500.
     */
    public function getMaxPriceInMillimes(): ?int
    {
        return $this->maxPrice !== null ? (int) round($this->maxPrice * 1000) : null;
    }

    public function getMinTickets(): ?int
    {
        return $this->minTickets;
    }

    public function setMinTickets(?int $minTickets): static
    {
        $this->minTickets = $minTickets;

        return $this;
    }

    public function isAvailableOnly(): bool
    {
        return $this->availableOnly;
    }

    public function setAvailableOnly(bool $availableOnly): static
    {
        $this->availableOnly = $availableOnly;

        return $this;
    }

    /**
     * Smallest number of tickets left an event needs to be listed, combining
     * "minTickets" and the "availableOnly" checkbox (which means at least 1).
     * Null means no availability filter.
     */
    public function getRequiredTicketsLeft(): ?int
    {
        if ($this->minTickets !== null) {
            return $this->minTickets;
        }

        return $this->availableOnly ? 1 : null;
    }
}