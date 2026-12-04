<?php

namespace App\Entity;

use App\Repository\VenueRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ORM\Entity(repositoryClass: VenueRepository::class)]
#[ORM\Index(name: 'idx_venue_city', columns: ['city'])]
class Venue
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 150)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 150)]
    private ?string $name = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private ?string $address = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    private ?string $city = null;

    #[ORM\Column]
    #[Assert\NotNull(message: 'Please enter the venue capacity.')]
    #[Assert\Positive]
    private ?int $capacity = null;

    /**
     * @var Collection<int, Event>
     */
    #[ORM\OneToMany(targetEntity: Event::class, mappedBy: 'venue')]
    private Collection $events;

    public function __construct()
    {
        $this->events = new ArrayCollection();
    }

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

    public function getAddress(): ?string
    {
        return $this->address;
    }

    public function setAddress(string $address): static
    {
        $this->address = $address;

        return $this;
    }

    public function getCity(): ?string
    {
        return $this->city;
    }

    public function setCity(string $city): static
    {
        $this->city = $city;

        return $this;
    }

    public function getCapacity(): ?int
    {
        return $this->capacity;
    }

    // Nullable on purpose: an emptied form field must end as a validation
    // error (NotNull below), not as a TypeError (HTTP 500) in the setter.
    public function setCapacity(?int $capacity): static
    {
        $this->capacity = $capacity;

        return $this;
    }

    /**
     * @return Collection<int, Event>
     */
    public function getEvents(): Collection
    {
        return $this->events;
    }

    public function addEvent(Event $event): static
    {
        if (!$this->events->contains($event)) {
            $this->events->add($event);
            $event->setVenue($this);
        }

        return $this;
    }

    public function removeEvent(Event $event): static
    {
        if ($this->events->removeElement($event) && $event->getVenue() === $this) {
            $event->setVenue(null);
        }

        return $this;
    }

    #[Assert\Callback]
    public function validateCapacityForEvents(ExecutionContextInterface $context): void
    {
        if ($this->capacity === null || $this->capacity <= 0) {
            return;
        }

        foreach ($this->events as $event) {
            $totalQuantity = 0;

            foreach ($event->getTicketTypes() as $ticketType) {
                $totalQuantity += $ticketType->getQuantity() ?? 0;
            }

            if ($totalQuantity > $this->capacity) {
                $context->buildViolation('Capacity must be at least {{ minimum }} for "{{ event }}".')
                    ->setParameter('{{ minimum }}', (string) $totalQuantity)
                    ->setParameter('{{ event }}', $event->getTitle() ?? 'this event')
                    ->atPath('capacity')
                    ->addViolation();

                return;
            }
        }
    }
}