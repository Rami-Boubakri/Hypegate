<?php

namespace App\Tests\Entity;

use App\Entity\Event;
use App\Entity\Reservation;
use App\Entity\ReservationItem;
use App\Enum\ReservationStatus;
use PHPUnit\Framework\TestCase;

class ReservationTest extends TestCase
{
    public function testNewReservationDefaults(): void
    {
        $reservation = new Reservation();

        $this->assertSame(ReservationStatus::Pending, $reservation->getStatus());
        $this->assertSame(0, $reservation->getTotalAmount());
        $this->assertInstanceOf(\DateTimeImmutable::class, $reservation->getCreatedAt());
    }

    public function testTotalIsComputedFromItems(): void
    {
        $reservation = new Reservation();
        $jazz = $this->makeItem(25000, 2);
        $meetup = $this->makeItem(0, 1);
        $reservation->addItem($jazz)->addItem($meetup);

        $this->assertSame(50000, $reservation->getTotalAmount());
        $this->assertSame(3, $reservation->getTicketCount());
        $this->assertSame($reservation, $jazz->getReservation());

        $reservation->removeItem($jazz);
        $this->assertSame(0, $reservation->getTotalAmount());
    }

    public function testEachItemGetsARandomTicketCode(): void
    {
        $a = new ReservationItem();
        $b = new ReservationItem();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $a->getTicketCode());
        $this->assertNotSame($a->getTicketCode(), $b->getTicketCode());
    }

    private function makeItem(int $unitPrice, int $quantity): ReservationItem
    {
        return (new ReservationItem())
            ->setEvent(new Event())
            ->setUnitPrice($unitPrice)
            ->setQuantity($quantity);
    }
}