<?php

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\Event;
use App\Entity\Reservation;
use App\Entity\ReservationItem;
use App\Entity\TicketType;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\EventStatus;
use App\Enum\ReservationStatus;
use App\Service\CheckoutService;
use App\Service\TicketQrGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Functional tests for reservation detail, QR tickets, IDOR protection and
 * cancellation against the TEST database (hypegate_test).
 */
class ReservationControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $john;
    private User $jane;
    private User $admin;
    private Category $category;
    private Venue $venue;
    private Event $concert;
    private TicketType $standard;
    private Reservation $johnBooking;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->john = $this->makeUser('john.doe@example.com', 'John', 'Doe');
        $this->jane = $this->makeUser('jane.doe@example.com', 'Jane', 'Doe');
        $this->admin = $this->makeUser('admin@example.com', 'Admin', 'User', ['ROLE_ADMIN']);

        $this->category = (new Category())->setName('Music')->setSlug('music');
        $this->venue = (new Venue())->setName('Medina Concert Hall')->setAddress('12 Avenue de la Kasbah')->setCity('Tunis')->setCapacity(2);
        $this->concert = $this->makeEvent('Tunis Jazz Night', 'tunis-jazz-night', 25000, '+10 days', $this->category, $this->venue);

        $this->em->persist($this->john);
        $this->em->persist($this->jane);
        $this->em->persist($this->admin);
        $this->em->persist($this->category);
        $this->em->persist($this->venue);
        $this->em->persist($this->concert);

        // 2 Standard tickets, both already sold to John.
        $this->standard = (new TicketType())->setName('Standard')->setPrice(25000)->setQuantity(2)->setSold(2);
        $this->concert->addTicketType($this->standard);
        $this->em->persist($this->standard);

        $this->johnBooking = $this->makeReservation($this->john, 'EVT-JOHN24', $this->standard, 2);
        $this->em->persist($this->johnBooking);
        $this->em->flush();
    }

    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $this->client->request('GET', '/reservations/EVT-JOHN24');
        $this->assertResponseRedirects('/login');

        $this->client->request('POST', '/reservations/EVT-JOHN24/cancel', ['_token' => 'x']);
        $this->assertResponseRedirects('/login');
    }

    public function testOwnerCanViewDetailAndCancelButton(): void
    {
        $this->client->loginUser($this->john);
        $indexCrawler = $this->client->request('GET', '/reservations');
        $this->assertResponseIsSuccessful();
        $this->assertGreaterThan(0, $indexCrawler->filter('a[href="/reservations/EVT-JOHN24"]')->count());

        $crawler = $this->client->request('GET', '/reservations/EVT-JOHN24');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Reservation EVT-JOHN24');
        $this->assertStringContainsString('Medina Concert Hall, Tunis', $crawler->text());
        $this->assertStringContainsString($this->johnBooking->getItems()->first()->getTicketCode(), $crawler->text());
        $this->assertSelectorExists('button:contains("Cancel reservation")');
        $this->assertCount(1, $crawler->filter('img[src^="data:image/svg+xml;base64,"]'));
    }

    public function testOwnerSeesOneQrCodePerTicketItemEncodingOnlyTicketCode(): void
    {
        $secondEvent = $this->makeEvent('Indie Folk Evening', 'indie-folk-evening', 15000, '+12 days', $this->category, $this->venue);
        $this->em->persist($secondEvent);

        $multiBooking = (new Reservation())
            ->setUser($this->john)
            ->setReference('EVT-MULTI2')
            ->setStatus(ReservationStatus::Confirmed)
            ->addItem((new ReservationItem())->setEvent($this->concert)->setQuantity(1)->setUnitPrice(25000))
            ->addItem((new ReservationItem())->setEvent($secondEvent)->setQuantity(2)->setUnitPrice(15000));
        $this->em->persist($multiBooking);
        $this->em->flush();

        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/reservations/EVT-MULTI2');
        $this->assertResponseIsSuccessful();

        $qrImages = $crawler->filter('img[src^="data:image/svg+xml;base64,"]');
        $this->assertCount(2, $qrImages);

        $qrGenerator = static::getContainer()->get(TicketQrGenerator::class);
        $expectedCodes = [];
        foreach ($multiBooking->getItems() as $item) {
            $expectedCodes[$item->getTicketCode()] = $qrGenerator->generateDataUri($item->getTicketCode());
        }

        $actualSrcs = [];
        foreach ($qrImages as $index => $node) {
            $src = $node->getAttribute('src');
            $alt = $node->getAttribute('alt');
            $actualSrcs[] = $src;
            $item = $multiBooking->getItems()->get($index);
            $this->assertNotNull($item);
            $this->assertStringContainsString($item->getTicketCode(), $alt);
            $this->assertSame($expectedCodes[$item->getTicketCode()], $src);
        }

        $this->assertCount(2, array_unique($actualSrcs));
    }

    public function testOtherUserGets404OnDetailAndCancel(): void
    {
        $this->client->loginUser($this->jane);

        $this->client->request('GET', '/reservations/EVT-JOHN24');
        $this->assertResponseStatusCodeSame(404);
        $this->assertSelectorNotExists('img[src^="data:image/svg+xml;base64,"]');

        $this->client->request('POST', '/reservations/EVT-JOHN24/cancel', ['_token' => 'forged']);
        $this->assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/reservations/EVT-UNKNOWN');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testAdminCanViewDetailAndQrWithoutCancelButton(): void
    {
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/reservations/EVT-JOHN24');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Reservation EVT-JOHN24');
        $this->assertSelectorNotExists('button:contains("Cancel reservation")');
        $this->assertCount(1, $crawler->filter('img[src^="data:image/svg+xml;base64,"]'));
    }

    public function testCancelledReservationHidesQrCodes(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/reservations/EVT-JOHN24');
        $token = $crawler->filter('form input[name="_token"]')->attr('value');

        $this->client->request('POST', '/reservations/EVT-JOHN24/cancel', ['_token' => $token]);
        $this->assertResponseRedirects('/reservations/EVT-JOHN24');

        $afterCrawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $afterCrawler->filter('img[src^="data:image/svg+xml"]'));
        $this->assertStringNotContainsString('data:image/svg+xml;base64,', (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('Ticket cancelled', $afterCrawler->text());
    }

    public function testPendingReservationHidesQrCodes(): void
    {
        $pendingBooking = (new Reservation())
            ->setUser($this->john)
            ->setReference('EVT-PEND01')
            ->setStatus(ReservationStatus::Pending)
            ->addItem((new ReservationItem())->setEvent($this->concert)->setQuantity(1)->setUnitPrice(25000));
        $this->em->persist($pendingBooking);
        $this->em->flush();

        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/reservations/EVT-PEND01');
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('img[src^="data:image/svg+xml"]'));
        $this->assertStringNotContainsString('data:image/svg+xml;base64,', (string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('Available once confirmed', $crawler->text());
    }

    public function testOwnerCanCancelWithValidCsrfAndFreesSeats(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/reservations/EVT-JOHN24');
        $token = $crawler->filter('form input[name="_token"]')->attr('value');

        $this->client->request('POST', '/reservations/EVT-JOHN24/cancel', ['_token' => $token]);
        $this->assertResponseRedirects('/reservations/EVT-JOHN24');

        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash-success', 'Reservation EVT-JOHN24 has been cancelled');
        $this->assertSelectorNotExists('button:contains("Cancel reservation")');

        $this->em->clear();
        $reloaded = $this->em->getRepository(Reservation::class)->find($this->johnBooking->getId());
        $this->assertSame(ReservationStatus::Cancelled, $reloaded->getStatus());
        // The 2 Standard tickets went back on sale.
        $this->assertSame(0, $this->em->getRepository(TicketType::class)->find($this->standard->getId())->getSold());

        // Both tickets can be booked again by someone else.
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $checkout = static::getContainer()->get(CheckoutService::class);
        $janeUser = $em->getRepository(User::class)->find($this->jane->getId());
        $newBooking = $checkout->checkout($janeUser, [$this->standard->getId() => 2]);
        $this->assertSame(ReservationStatus::Confirmed, $newBooking->getStatus());

        // Cancelling a second time with the session token is denied by the Voter (403).
        $this->client->request('POST', '/reservations/EVT-JOHN24/cancel', ['_token' => $token]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testCancelRejectsBadOrMissingCsrfAndGetRequests(): void
    {
        $this->client->loginUser($this->john);

        $this->client->request('GET', '/reservations/EVT-JOHN24/cancel');
        $this->assertResponseStatusCodeSame(405);

        $this->client->request('POST', '/reservations/EVT-JOHN24/cancel', ['_token' => 'forged']);
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/reservations/EVT-JOHN24/cancel');
        $this->assertResponseStatusCodeSame(403);

        $this->em->clear();
        $reloaded = $this->em->getRepository(Reservation::class)->find($this->johnBooking->getId());
        $this->assertSame(ReservationStatus::Confirmed, $reloaded->getStatus());
    }

    public function testPastEventCannotBeCancelled(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/reservations/EVT-JOHN24');
        $token = $crawler->filter('form input[name="_token"]')->attr('value');

        // Move the event start time into the past before the POST arrives.
        $concert = $this->em->getRepository(Event::class)->find($this->concert->getId());
        $concert->setStartAt(new \DateTimeImmutable('-1 hour'));
        $this->em->flush();

        $this->client->request('GET', '/reservations/EVT-JOHN24');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('button:contains("Cancel reservation")');

        $this->client->request('POST', '/reservations/EVT-JOHN24/cancel', ['_token' => $token]);
        $this->assertResponseStatusCodeSame(403);

        $this->em->clear();
        $reloaded = $this->em->getRepository(Reservation::class)->find($this->johnBooking->getId());
        $this->assertSame(ReservationStatus::Confirmed, $reloaded->getStatus());
        // A refused cancellation does not touch the stock.
        $this->assertSame(2, $this->em->getRepository(TicketType::class)->find($this->standard->getId())->getSold());
    }

    /**
     * @param list<string> $roles
     */
    private function makeUser(string $email, string $firstName, string $lastName, array $roles = []): User
    {
        return (new User())
            ->setEmail($email)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setPassword('not-a-real-hash')
            ->setRoles($roles)
            ->setIsVerified(true);
    }

    private function makeEvent(string $title, string $slug, int $price, string $startModifier, Category $category, Venue $venue): Event
    {
        $start = new \DateTimeImmutable($startModifier);

        return (new Event())
            ->setTitle($title)
            ->setSlug($slug)
            ->setDescription('A test event.')
            ->setPrice($price)
            ->setPosterFilename('placeholder.jpg')
            ->setStartAt($start)
            ->setEndAt($start->modify('+3 hours'))
            ->setStatus(EventStatus::Published)
            ->setCategory($category)
            ->setVenue($venue);
    }

    private function makeReservation(User $user, string $reference, TicketType $ticketType, int $quantity): Reservation
    {
        $item = (new ReservationItem())
            ->setEvent($ticketType->getEvent())
            ->setTicketType($ticketType)
            ->setQuantity($quantity)
            ->setUnitPrice($ticketType->getPrice());

        return (new Reservation())
            ->setUser($user)
            ->setReference($reference)
            ->setStatus(ReservationStatus::Confirmed)
            ->addItem($item);
    }
}