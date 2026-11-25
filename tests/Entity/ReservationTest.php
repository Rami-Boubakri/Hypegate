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

    public function testCanBeCancelledOnlyWhenConfirmedAndAllEventsAreUpcoming(): void
    {
        $now = new \DateTimeImmutable('2026-11-24 12:00:00');
        $future = (new Event())->setStartAt($now->modify('+2 days'));
        $past = (new Event())->setStartAt($now->modify('-1 hour'));

        $reservation = (new Reservation())
            ->setStatus(ReservationStatus::Confirmed)
            ->addItem($this->makeItem(25000, 1, $future));

        $this->assertTrue($reservation->canBeCancelled($now));

        $reservation->addItem($this->makeItem(10000, 1, $past));
        $this->assertFalse($reservation->canBeCancelled($now));
    }

    public function testCancelUpdatesStatusAndRejectsNonConfirmed(): void
    {
        $future = (new Event())->setStartAt(new \DateTimeImmutable('+2 days'));
        $reservation = (new Reservation())
            ->setStatus(ReservationStatus::Confirmed)
            ->addItem($this->makeItem(25000, 1, $future));

        $reservation->cancel();
        $this->assertSame(ReservationStatus::Cancelled, $reservation->getStatus());
        $this->assertFalse($reservation->canBeCancelled());

        $this->expectException(\LogicException::class);
        $reservation->cancel();
    }

    private function makeItem(int $unitPrice, int $quantity, ?Event $event = null): ReservationItem
    {
        return (new ReservationItem())
            ->setEvent($event ?? new Event())
            ->setUnitPrice($unitPrice)
            ->setQuantity($quantity);
    }
}