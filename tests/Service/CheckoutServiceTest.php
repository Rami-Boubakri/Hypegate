<?php

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\Event;
use App\Entity\Reservation;
use App\Entity\TicketType;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\EventStatus;
use App\Enum\ReservationStatus;
use App\Exception\CheckoutException;
use App\Service\CheckoutService;
use App\Service\TicketStockService;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Integration test against the TEST database (hypegate_test).
 * Each test starts from empty tables and creates its own fake data.
 */
class CheckoutServiceTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private CheckoutService $checkout;
    private User $user;
    private Event $concert;
    private TicketType $standard;
    private TicketType $vip;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->checkout = $container->get(CheckoutService::class);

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
        $venue = (new Venue())->setName('Small Room')->setAddress('1 Test Street')->setCity('Tunis')->setCapacity(10);
        $this->concert = $this->makeEvent('Test concert', 'test-concert', EventStatus::Published, '+10 days', $category, $venue);
        $this->standard = $this->makeTicketType('Standard', 25000, 5, $this->concert);
        $this->vip = $this->makeTicketType('VIP', 80000, 2, $this->concert);

        $this->em->persist($this->user);
        $this->em->persist($category);
        $this->em->persist($venue);
        $this->em->persist($this->concert);
        $this->em->persist($this->standard);
        $this->em->persist($this->vip);
        $this->em->flush();
    }

    public function testCheckoutCreatesConfirmedReservationWithPriceFromTicketType(): void
    {
        $reservation = $this->checkout->checkout($this->user, [
            $this->standard->getId() => 2,
            $this->vip->getId() => 1,
        ]);

        $this->assertNotNull($reservation->getId());
        $this->assertMatchesRegularExpression('/^EVT-[A-HJ-NP-Z2-9]{6}$/', $reservation->getReference());
        $this->assertSame(ReservationStatus::Confirmed, $reservation->getStatus());
        $this->assertSame(130000, $reservation->getTotalAmount());
        $this->assertSame($this->user, $reservation->getUser());

        $item = $reservation->getItems()->first();
        $this->assertSame($this->standard, $item->getTicketType());
        $this->assertSame($this->concert, $item->getEvent());
        $this->assertSame(25000, $item->getUnitPrice());
        $this->assertSame(2, $item->getQuantity());
    }

    public function testCheckoutIncrementsSoldInTheDatabase(): void
    {
        $this->checkout->checkout($this->user, [$this->standard->getId() => 3, $this->vip->getId() => 2]);

        $this->assertSame([3, 2], $this->soldInDatabase());
    }

    public function testUnitPriceIsASnapshot(): void
    {
        $reservation = $this->checkout->checkout($this->user, [$this->standard->getId() => 1]);

        $this->standard->setPrice(99000);
        $this->em->flush();
        $this->em->clear();

        $reloaded = $this->em->getRepository(Reservation::class)->find($reservation->getId());
        $this->assertSame(25000, $reloaded->getItems()->first()->getUnitPrice());
        $this->assertSame(25000, $reloaded->getTotalAmount());
    }

    public function testMoreThanTicketsLeftIsRejectedAndNothingIsSaved(): void
    {
        try {
            $this->checkout->checkout($this->user, [$this->standard->getId() => 6]);
            $this->fail('Expected a CheckoutException.');
        } catch (CheckoutException $e) {
            $this->assertSame('Only 5 "Standard" ticket(s) left for "Test concert".', $e->getMessage());
        }

        $this->assertSame(0, $this->em->getRepository(Reservation::class)->count([]));
        $this->assertSame([0, 0], $this->soldInDatabase());
    }

    public function testExactQuantityThenSoldOut(): void
    {
        $this->checkout->checkout($this->user, [$this->standard->getId() => 5]);

        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessage('"Standard" tickets for "Test concert" are sold out.');
        $this->checkout->checkout($this->user, [$this->standard->getId() => 1]);
    }

    public function testOneBadLineCancelsTheWholeCheckout(): void
    {
        // Standard is fine, VIP only has 2: nothing at all must be saved.
        try {
            $this->checkout->checkout($this->user, [$this->standard->getId() => 2, $this->vip->getId() => 3]);
            $this->fail('Expected a CheckoutException.');
        } catch (CheckoutException $e) {
            $this->assertSame('Only 2 "VIP" ticket(s) left for "Test concert".', $e->getMessage());
        }

        $this->assertSame(0, $this->em->getRepository(Reservation::class)->count([]));
        $this->assertSame([0, 0], $this->soldInDatabase());
        // The in-memory ticket type was reloaded too: no phantom "sold" value.
        $this->assertSame(0, $this->standard->getSold());
    }

    public function testStockIsReadFromTheDatabaseNotFromMemory(): void
    {
        // Another buyer (another PHP process) took 4 Standard tickets. This
        // EntityManager still has sold = 0 in memory.
        $this->em->getConnection()->executeStatement('UPDATE ticket_type SET sold = 4 WHERE id = ?', [$this->standard->getId()]);
        $this->assertSame(0, $this->standard->getSold());

        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessage('Only 1 "Standard" ticket(s) left');
        $this->checkout->checkout($this->user, [$this->standard->getId() => 2]);
    }

    public function testTicketTypeRowsAreLockedDuringCheckout(): void
    {
        // A second connection plays "another checkout in progress": it holds
        // the lock on the Standard row and has not committed yet.
        $other = DriverManager::getConnection($this->em->getConnection()->getParams());
        $other->beginTransaction();
        $other->fetchOne('SELECT sold FROM ticket_type WHERE id = ? FOR UPDATE', [$this->standard->getId()]);

        $connection = $this->em->getConnection();
        $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $this->checkout->checkout($this->user, [$this->standard->getId() => 1]);
            $this->fail('Checkout should wait for the lock held by the other transaction.');
        } catch (LockWaitTimeoutException) {
            // Expected: our checkout had to wait for the other one.
        } finally {
            $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 50');
            $other->rollBack();
            $other->close();
        }

        $this->assertSame(0, $this->em->getRepository(Reservation::class)->count([]));

        // Once the other transaction is gone, the same checkout works.
        $reservation = $this->checkout->checkout($this->user, [$this->standard->getId() => 1]);
        $this->assertSame(ReservationStatus::Confirmed, $reservation->getStatus());
    }

    public function testCancelGivesTicketsBack(): void
    {
        $first = $this->checkout->checkout($this->user, [$this->standard->getId() => 5]);
        $this->assertSame([5, 0], $this->soldInDatabase());

        static::getContainer()->get(TicketStockService::class)->cancel($first);
        $this->assertSame(ReservationStatus::Cancelled, $first->getStatus());
        $this->assertSame([0, 0], $this->soldInDatabase());

        $second = $this->checkout->checkout($this->user, [$this->standard->getId() => 5]);
        $this->assertSame(ReservationStatus::Confirmed, $second->getStatus());
    }

    public function testDraftOrPastEventCannotBeBooked(): void
    {
        $draft = $this->makeEvent('Test draft', 'test-draft', EventStatus::Draft, '+10 days', $this->concert->getCategory(), $this->concert->getVenue());
        $past = $this->makeEvent('Test past', 'test-past', EventStatus::Published, '-2 days', $this->concert->getCategory(), $this->concert->getVenue());
        $draftTicket = $this->makeTicketType('Standard', 1000, 5, $draft);
        $pastTicket = $this->makeTicketType('Standard', 1000, 5, $past);
        foreach ([$draft, $past, $draftTicket, $pastTicket] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        foreach ([$draftTicket, $pastTicket] as $ticketType) {
            try {
                $this->checkout->checkout($this->user, [$ticketType->getId() => 1]);
                $this->fail('Expected a CheckoutException.');
            } catch (CheckoutException $e) {
                $this->assertStringContainsString('no longer available', $e->getMessage());
            }
        }
        $this->assertSame(0, $this->em->getRepository(Reservation::class)->count([]));
    }

    public function testDeletedTicketTypeCannotBeBooked(): void
    {
        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessage('no longer available');
        $this->checkout->checkout($this->user, [999999 => 1]);
    }

    public function testInvalidQuantitiesAreIgnored(): void
    {
        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessage('Your cart is empty.');
        $this->checkout->checkout($this->user, [$this->standard->getId() => 0, 999 => 11]);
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

    private function makeEvent(string $title, string $slug, EventStatus $status, string $startModifier, Category $category, Venue $venue): Event
    {
        $start = new \DateTimeImmutable($startModifier);

        return (new Event())
            ->setTitle($title)
            ->setSlug($slug)
            ->setDescription('A fake event for tests.')
            ->setPrice(25000)
            ->setPosterFilename('placeholder.jpg')
            ->setStartAt($start)
            ->setEndAt($start->modify('+3 hours'))
            ->setStatus($status)
            ->setCategory($category)
            ->setVenue($venue);
    }

    private function makeTicketType(string $name, int $price, int $quantity, Event $event): TicketType
    {
        $ticketType = (new TicketType())
            ->setName($name)
            ->setPrice($price)
            ->setQuantity($quantity);
        $event->addTicketType($ticketType);

        return $ticketType;
    }
}