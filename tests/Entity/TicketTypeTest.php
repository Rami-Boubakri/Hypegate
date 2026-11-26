<?php

namespace App\Tests\Entity;

use App\Entity\TicketType;
use PHPUnit\Framework\TestCase;

class TicketTypeTest extends TestCase
{
    public function testTicketsLeftAndSoldOut(): void
    {
        $ticketType = (new TicketType())->setName('VIP')->setQuantity(3)->setPrice(80000);

        $this->assertSame(3, $ticketType->getTicketsLeft());
        $this->assertFalse($ticketType->isSoldOut());

        $ticketType->reserve(3);
        $this->assertSame(3, $ticketType->getSold());
        $this->assertSame(0, $ticketType->getTicketsLeft());
        $this->assertTrue($ticketType->isSoldOut());
    }

    public function testReserveRefusesMoreThanWhatIsLeft(): void
    {
        $ticketType = (new TicketType())->setName('VIP')->setQuantity(2)->setSold(1)->setPrice(80000);

        $this->expectException(\LogicException::class);
        $ticketType->reserve(2);
    }

    public function testReleaseNeverGoesBelowZero(): void
    {
        $ticketType = (new TicketType())->setName('Standard')->setQuantity(10)->setSold(2)->setPrice(25000);

        $ticketType->release(1);
        $this->assertSame(1, $ticketType->getSold());

        $ticketType->release(5);
        $this->assertSame(0, $ticketType->getSold());
        $this->assertSame(10, $ticketType->getTicketsLeft());
    }

    public function testPriceIsAnIntegerInMillimes(): void
    {
        $ticketType = (new TicketType())->setPrice(25500);

        $this->assertSame(25500, $ticketType->getPrice());
    }
}