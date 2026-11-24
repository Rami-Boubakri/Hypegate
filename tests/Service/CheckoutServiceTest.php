<?php

namespace App\Tests\Service;

use App\Entity\Category;
use App\Entity\Event;
use App\Entity\Reservation;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\EventStatus;
use App\Enum\ReservationStatus;
use App\Exception\CheckoutException;
use App\Service\CheckoutService;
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

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->checkout = $container->get(CheckoutService::class);

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->user = (new User())
            ->setEmail('john.doe@example.com')
            ->setFirstName('John')
            ->setLastName('Doe')
            ->setPassword('not-a-real-hash')
            ->setIsVerified(true);
        $category = (new Category())->setName('Music')->setSlug('music');
        $venue = (new Venue())->setName('Small Room')->setAddress('1 Test Street')->setCity('Tunis')->setCapacity(5);
        $this->concert = $this->makeEvent('Test concert', 'test-concert', EventStatus::Published, 25000, $category, $venue);

        $this->em->persist($this->user);
        $this->em->persist($category);
        $this->em->persist($venue);
        $this->em->persist($this->concert);
        $this->em->flush();
    }

    public function testCheckoutCreatesConfirmedReservationWithPriceFromDatabase(): void
    {
        $reservation = $this->checkout->checkout($this->user, [$this->concert->getId() => 2]);

        $this->assertNotNull($reservation->getId());
        $this->assertMatchesRegularExpression('/^EVT-[A-HJ-NP-Z2-9]{6}$/', $reservation->getReference());
        $this->assertSame(ReservationStatus::Confirmed, $reservation->getStatus());
        $this->assertSame(50000, $reservation->getTotalAmount());
        $this->assertSame($this->user, $reservation->getUser());

        $item = $reservation->getItems()->first();
        $this->assertSame(25000, $item->getUnitPrice());
        $this->assertSame(2, $item->getQuantity());
    }

    public function testUnitPriceIsASnapshot(): void
    {
        $reservation = $this->checkout->checkout($this->user, [$this->concert->getId() => 1]);

        $this->concert->setPrice(99000);
        $this->em->flush();
        $this->em->clear();

        $reloaded = $this->em->getRepository(Reservation::class)->find($reservation->getId());
        $this->assertSame(25000, $reloaded->getItems()->first()->getUnitPrice());
        $this->assertSame(25000, $reloaded->getTotalAmount());
    }

    public function testOverCapacityIsRejectedAndNothingIsSaved(): void
    {
        try {
            $this->checkout->checkout($this->user, [$this->concert->getId() => 6]);
            $this->fail('Expected a CheckoutException.');
        } catch (CheckoutException $e) {
            $this->assertSame('Only 5 ticket(s) left for "Test concert".', $e->getMessage());
        }

        $this->assertSame(0, $this->em->getRepository(Reservation::class)->count([]));
    }

    public function testExactCapacityThenSoldOut(): void
    {
        $this->checkout->checkout($this->user, [$this->concert->getId() => 5]);

        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessage('Only 0 ticket(s) left');
        $this->checkout->checkout($this->user, [$this->concert->getId() => 1]);
    }

    public function testCancelledReservationsFreeTheirSeats(): void
    {
        $first = $this->checkout->checkout($this->user, [$this->concert->getId() => 5]);
        $first->setStatus(ReservationStatus::Cancelled);
        $this->em->flush();

        $second = $this->checkout->checkout($this->user, [$this->concert->getId() => 5]);
        $this->assertSame(ReservationStatus::Confirmed, $second->getStatus());
    }

    public function testDraftEventCannotBeBooked(): void
    {
        $draft = $this->makeEvent('Test draft', 'test-draft', EventStatus::Draft, 1000, $this->concert->getCategory(), $this->concert->getVenue());
        $this->em->persist($draft);
        $this->em->flush();

        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessage('no longer available');
        $this->checkout->checkout($this->user, [$draft->getId() => 1]);
    }

    public function testInvalidQuantitiesAreIgnored(): void
    {
        $this->expectException(CheckoutException::class);
        $this->expectExceptionMessage('Your cart is empty.');
        $this->checkout->checkout($this->user, [$this->concert->getId() => 0, 999 => 11]);
    }

    private function makeEvent(string $title, string $slug, EventStatus $status, int $price, Category $category, Venue $venue): Event
    {
        $start = new \DateTimeImmutable('+10 days');

        return (new Event())
            ->setTitle($title)
            ->setSlug($slug)
            ->setDescription('A fake event for tests.')
            ->setPrice($price)
            ->setPosterFilename('placeholder.jpg')
            ->setStartAt($start)
            ->setEndAt($start->modify('+3 hours'))
            ->setStatus($status)
            ->setCategory($category)
            ->setVenue($venue);
    }
}