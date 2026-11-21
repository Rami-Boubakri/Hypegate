<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

class EventSearch
{
    #[Assert\Length(max: 100)]
    private ?string $q = null;

    private ?string $category = null;

    private ?string $city = null;

    private ?\DateTimeImmutable $from = null;

    private ?\DateTimeImmutable $to = null;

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
}