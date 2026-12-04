<?php

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\Event;
use App\Entity\Reservation;
use App\Entity\ReservationItem;
use App\Entity\TicketType;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\EventStatus;
use App\Enum\ReservationStatus;
use App\Exception\CheckoutException;
use App\Service\TicketStockService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Integration tests for TicketStockService (cancel gives tickets back, confirm
 * takes them) against the test database, with fake data only.
 * The checkout-then-cancel round trip is also checked in CheckoutServiceTest.
 */
class TicketStockServiceTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private TicketStockService $stock;
    private User $user;
    private Event $concert;
    private TicketType $standard;
    private TicketType $vip;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->stock = $container->get(TicketStockService::class);

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->user = (new User())
            ->setEmail('john.doe@example.com')
            ->setFirstName('John')
            ->setLastName('Doe')
            ->setPassword('not-a-real-hash')
            ->setIsVerified(true);
        $category = (new Category())->setName('Music')->setSlug('music');
        $venue = (new Venue())->setName('Small Room')->setAddress('1 Test Street')->setCity('Tunis')->setCapacity(20);
        $start = new \DateTimeImmutable('+10 days');
        $this->concert = (new Event())
            ->setTitle('Test concert')
            ->setSlug('test-concert')
            ->setDescription('A fake event for tests.')
            ->setPrice(25000)
            ->setPosterFilename('placeholder.jpg')
            ->setStartAt($start)
            ->setEndAt($start->modify('+3 hours'))
            ->setStatus(EventStatus::Published)
            ->setCategory($category)
            ->setVenue($venue);
        $this->standard = (new TicketType())->setName('Standard')->setPrice(25000)->setQuantity(5);
        $this->vip = (new TicketType())->setName('VIP')->setPrice(80000)->setQuantity(3);
        $this->concert->addTicketType($this->standard);
        $this->concert->addTicketType($this->vip);

        foreach ([$this->user, $category, $venue, $this->concert, $this->standard, $this->vip] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
    }

    public function testCancelReleasesTheTicketsOfEveryItem(): void
    {
        $this->standard->setSold(4);
        $this->vip->setSold(2);
        $reservation = $this->makeReservation(ReservationStatus::Confirmed, [[$this->standard, 3], [$this->vip, 1]]);

        $this->stock->cancel($reservation);

        $this->assertSame(ReservationStatus::Cancelled, $reservation->getStatus());
        $this->assertSame([1, 1], $this->soldInDatabase());
        $this->assertSame(ReservationStatus::Cancelled->value, $this->statusInDatabase($reservation));
        $this->assertFalse($this->em->getConnection()->isTransactionActive());
    }

    public function testCancelUsesTheCurrentDatabaseValueOfSold(): void
    {
        $reservation = $this->makeReservation(ReservationStatus::Confirmed, [[$this->standard, 2]]);
        $this->standard->setSold(2);
        $this->em->flush();

        // Another buyer took 3 more Standard tickets in another process.
        $this->em->getConnection()->executeStatement('UPDATE ticket_type SET sold = 5 WHERE id = ?', [$this->standard->getId()]);
        $this->assertSame(2, $this->standard->getSold());

        $this->stock->cancel($reservation);

        // 5 (database) - 2 (released) = 3: the other buyer's tickets are not lost.
        $this->assertSame([3, 0], $this->soldInDatabase());
    }

    public function testCancelNeverMakesSoldNegative(): void
    {
        $reservation = $this->makeReservation(ReservationStatus::Confirmed, [[$this->standard, 3]]);
        $this->standard->setSold(1);
        $this->em->flush();

        $this->stock->cancel($reservation);

        $this->assertSame([0, 0], $this->soldInDatabase());
    }

    public function testCancelRefusesAReservationThatIsNotConfirmedAndChangesNothing(): void
    {
        $this->standard->setSold(2);

        foreach ([ReservationStatus::Pending, ReservationStatus::Cancelled] as $status) {
            $reservation = $this->makeReservation($status, [[$this->standard, 2]]);

            try {
                $this->stock->cancel($reservation);
                $this->fail('Expected a LogicException for a '.$status->value.' reservation.');
            } catch (\LogicException $e) {
                $this->assertSame('Only confirmed reservations can be cancelled.', $e->getMessage());
            }

            $this->assertSame($status, $reservation->getStatus());
            $this->assertSame([2, 0], $this->soldInDatabase());
            $this->assertFalse($this->em->getConnection()->isTransactionActive(), 'The failed change is rolled back.');
        }
    }

    public function testCancellingTwiceDoesNotReleaseTwice(): void
    {
        $this->standard->setSold(4);
        $reservation = $this->makeReservation(ReservationStatus::Confirmed, [[$this->standard, 2]]);

        $this->stock->cancel($reservation);
        $this->assertSame([2, 0], $this->soldInDatabase());

        $this->expectException(\LogicException::class);
        try {
            $this->stock->cancel($reservation);
        } finally {
            $this->assertSame([2, 0], $this->soldInDatabase());
        }
    }

    public function testCancelSkipsItemsBookedBeforeTicketTypesExisted(): void
    {
        $reservation = $this->makeReservation(ReservationStatus::Confirmed, []);
        $reservation->addItem((new ReservationItem())->setEvent($this->concert)->setQuantity(2)->setUnitPrice(25000));
        $this->em->flush();

        $this->stock->cancel($reservation);

        $this->assertSame(ReservationStatus::Cancelled, $reservation->getStatus());
        $this->assertSame([0, 0], $this->soldInDatabase());
    }

    public function testConfirmTakesTheTicketsAndConfirmsThePendingReservation(): void
    {
        $this->standard->setSold(1);
        $reservation = $this->makeReservation(ReservationStatus::Pending, [[$this->standard, 2], [$this->vip, 3]]);

        $this->stock->confirm($reservation);

        $this->assertSame(ReservationStatus::Confirmed, $reservation->getStatus());
        $this->assertSame([3, 3], $this->soldInDatabase());
        $this->assertSame(ReservationStatus::Confirmed->value, $this->statusInDatabase($reservation));
        $this->assertFalse($this->em->getConnection()->isTransactionActive());
    }

    public function testConfirmRefusesWhenNotEnoughTicketsAreLeftAndChangesNothing(): void
    {
        $this->standard->setSold(4);
        $reservation = $this->makeReservation(ReservationStatus::Pending, [[$this->vip, 1], [$this->standard, 2]]);

        try {
            $this->stock->confirm($reservation);
            $this->fail('Expected a CheckoutException.');
        } catch (CheckoutException $e) {
            $this->assertSame('Not enough "Standard" tickets left for "Test concert" (1 remaining).', $e->getMessage());
        }

        $this->assertSame(ReservationStatus::Pending, $reservation->getStatus());
        $this->assertSame([4, 0], $this->soldInDatabase(), 'No partial change: the VIP line was not taken either.');
        $this->assertFalse($this->em->getConnection()->isTransactionActive());
    }

    public function testConfirmAddsUpSeveralItemsOfTheSameTicketType(): void
    {
        // 3 + 3 = 6 Standard tickets needed, only 5 exist: each line alone would fit.
        $reservation = $this->makeReservation(ReservationStatus::Pending, [[$this->standard, 3], [$this->standard, 3]]);

        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessage('Not enough "Standard" tickets left for "Test concert" (5 remaining).');
        $this->stock->confirm($reservation);
    }

    public function testConfirmRefusesItemsBookedBeforeTicketTypesExisted(): void
    {
        $reservation = $this->makeReservation(ReservationStatus::Pending, []);
        $reservation->addItem((new ReservationItem())->setEvent($this->concert)->setQuantity(1)->setUnitPrice(25000));
        $this->em->flush();

        try {
            $this->stock->confirm($reservation);
            $this->fail('Expected a CheckoutException.');
        } catch (CheckoutException $e) {
            $this->assertStringContainsString('"Test concert" was booked before ticket types existed', $e->getMessage());
        }

        $this->assertSame(ReservationStatus::Pending, $reservation->getStatus());
    }

    public function testFindStockProblemReturnsNullWhenEverythingFits(): void
    {
        $this->standard->setSold(3);
        $reservation = $this->makeReservation(ReservationStatus::Pending, [[$this->standard, 2], [$this->vip, 3]]);

        $this->assertNull($this->stock->findStockProblem($reservation));
    }

    public function testFindStockProblemUsesTheTicketTypesItIsGiven(): void
    {
        $reservation = $this->makeReservation(ReservationStatus::Pending, [[$this->standard, 2]]);

        // No ticket types given for this id: the type was deleted meanwhile.
        $this->assertSame(
            'A ticket type of this reservation no longer exists.',
            $this->stock->findStockProblem($reservation, []),
        );

        // Fresh values from the database win over what the item holds in memory.
        $fresh = (clone $this->standard);
        $fresh->setSold(4);
        $this->assertSame(
            'Not enough "Standard" tickets left for "Test concert" (1 remaining).',
            $this->stock->findStockProblem($reservation, [(int) $this->standard->getId() => $fresh]),
        );
    }

    /**
     * @param list<array{TicketType, int}> $lines
     */
    private function makeReservation(ReservationStatus $status, array $lines): Reservation
    {
        static $counter = 0;
        ++$counter;

        $reservation = (new Reservation())
            ->setUser($this->user)
            ->setReference(sprintf('EVT-TST%03d', $counter))
            ->setStatus($status);
        foreach ($lines as [$ticketType, $quantity]) {
            $reservation->addItem(
                (new ReservationItem())
                    ->setEvent($this->concert)
                    ->setTicketType($ticketType)
                    ->setQuantity($quantity)
                    ->setUnitPrice((int) $ticketType->getPrice())
            );
        }

        $this->em->persist($reservation);
        $this->em->flush();

        return $reservation;
    }

    /**
     * @return array{int, int} sold for [Standard, VIP], read with plain SQL
     */
    private function soldInDatabase(): array
    {
        $connection = $this->em->getConnection();

        return [
            (int) $connection->fetchOne('SELECT sold FROM ticket_type WHERE id = ?', [$this->standard->getId()]),
            (int) $connection->fetchOne('SELECT sold FROM ticket_type WHERE id = ?', [$this->vip->getId()]),
        ];
    }

    private function statusInDatabase(Reservation $reservation): string
    {
        return (string) $this->em->getConnection()->fetchOne('SELECT status FROM reservation WHERE id = ?', [$reservation->getId()]);
    }
}
