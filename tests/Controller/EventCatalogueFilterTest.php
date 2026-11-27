<?php

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\Event;
use App\Entity\TicketType;
use App\Entity\Venue;
use App\Enum\EventStatus;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Public catalogue filters on /events: max price, tickets left, hide sold out,
 * combined with the existing search filters and pagination (hypegate_test database).
 */
class EventCatalogueFilterTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Category $music;
    private Category $theatre;
    private Venue $tunis;
    private Venue $sousse;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->music = (new Category())->setName('Music')->setSlug('music');
        $this->theatre = (new Category())->setName('Theatre')->setSlug('theatre');
        $this->tunis = (new Venue())->setName('Medina Hall')->setAddress('12 Avenue de la Kasbah')->setCity('Tunis')->setCapacity(500);
        $this->sousse = (new Venue())->setName('Port Arena')->setAddress('3 Rue du Port')->setCity('Sousse')->setCapacity(500);
        foreach ([$this->music, $this->theatre, $this->tunis, $this->sousse] as $entity) {
            $this->em->persist($entity);
        }

        // Cheapest 25.000 TND, 50 + 3 = 53 tickets left.
        $jazz = $this->makeEvent('Tunis Jazz Night', $this->music, $this->tunis, '+5 days');
        $this->makeTicketType('Standard', 25000, 50, 0, $jazz);
        $this->makeTicketType('VIP', 80000, 5, 2, $jazz);

        // Cheapest 10.000 TND, only 2 tickets left.
        $comedy = $this->makeEvent('Budget Comedy Show', $this->theatre, $this->tunis, '+6 days');
        $this->makeTicketType('Standard', 10000, 20, 18, $comedy);

        // Cheap but sold out.
        $rock = $this->makeEvent('Sold Out Rock Concert', $this->music, $this->sousse, '+7 days');
        $this->makeTicketType('General admission', 15000, 10, 10, $rock);

        // No ticket types yet: cannot be booked.
        $this->makeEvent('Indie Folk Evening', $this->music, $this->tunis, '+8 days');

        // Free tickets.
        $poetry = $this->makeEvent('Free Poetry Reading', $this->theatre, $this->sousse, '+9 days');
        $this->makeTicketType('Free entry', 0, 30, 0, $poetry);

        // Never listed, even when every filter matches: a draft, a cancelled
        // event and an event that already ended.
        $draft = $this->makeEvent('Secret Draft Gig', $this->music, $this->tunis, '+5 days', EventStatus::Draft);
        $this->makeTicketType('Standard', 5000, 100, 0, $draft);
        $cancelled = $this->makeEvent('Cancelled Opera', $this->theatre, $this->tunis, '+5 days', EventStatus::Cancelled);
        $this->makeTicketType('Standard', 5000, 100, 0, $cancelled);
        $past = $this->makeEvent('Past Festival', $this->music, $this->tunis, '-10 days');
        $this->makeTicketType('Standard', 5000, 100, 0, $past);

        $this->em->flush();
        $this->em->clear();
    }

    public function testCatalogueCardsShowFromPriceAndTicketsLeft(): void
    {
        $crawler = $this->client->request('GET', '/events');
        $this->assertResponseIsSuccessful();

        $this->assertSame(
            ['Tunis Jazz Night', 'Budget Comedy Show', 'Sold Out Rock Concert', 'Indie Folk Evening', 'Free Poetry Reading'],
            $this->titles($crawler),
        );
        $this->assertStringContainsString('From 25.000 TND', $this->card($crawler, 'Tunis Jazz Night'));
        $this->assertStringContainsString('53 tickets left', $this->card($crawler, 'Tunis Jazz Night'));
        $this->assertStringContainsString('From 10.000 TND', $this->card($crawler, 'Budget Comedy Show'));
        $this->assertStringContainsString('2 tickets left', $this->card($crawler, 'Budget Comedy Show'));
        $this->assertStringContainsString('Sold out', $this->card($crawler, 'Sold Out Rock Concert'));
        $this->assertStringContainsString('Tickets not available yet', $this->card($crawler, 'Indie Folk Evening'));
        $this->assertStringContainsString('Free tickets', $this->card($crawler, 'Free Poetry Reading'));
    }

    public function testMaxPriceKeepsEventsWithAnAffordableTicket(): void
    {
        $crawler = $this->client->request('GET', '/events?maxPrice=20');
        $this->assertResponseIsSuccessful();

        // Jazz (cheapest 25) and Folk (no tickets) are out; the 5 TND draft,
        // cancelled and past events stay hidden.
        $this->assertSame(['Budget Comedy Show', 'Sold Out Rock Concert', 'Free Poetry Reading'], $this->titles($crawler));
    }

    public function testMaxPriceIsInTndAndInclusive(): void
    {
        // 24.999 TND = 24999 millimes: the 25.000 TND Jazz ticket is too expensive.
        $crawler = $this->client->request('GET', '/events?maxPrice=24.999');
        $this->assertNotContains('Tunis Jazz Night', $this->titles($crawler));

        // Exactly 25 TND is allowed.
        $crawler = $this->client->request('GET', '/events?maxPrice=25');
        $this->assertContains('Tunis Jazz Night', $this->titles($crawler));
    }

    public function testMaxPriceZeroShowsOnlyFreeEvents(): void
    {
        $crawler = $this->client->request('GET', '/events?maxPrice=0');

        $this->assertSame(['Free Poetry Reading'], $this->titles($crawler));
    }

    public function testAvailableOnlyHidesSoldOutAndUnbookableEvents(): void
    {
        $crawler = $this->client->request('GET', '/events?availableOnly=1');
        $this->assertResponseIsSuccessful();

        $this->assertSame(['Tunis Jazz Night', 'Budget Comedy Show', 'Free Poetry Reading'], $this->titles($crawler));
    }

    public function testMinTicketsCountsTicketsLeftAcrossTicketTypes(): void
    {
        // Jazz has 53 left (50 Standard + 3 VIP), Comedy only 2.
        $crawler = $this->client->request('GET', '/events?minTickets=3');
        $this->assertSame(['Tunis Jazz Night', 'Free Poetry Reading'], $this->titles($crawler));

        $crawler = $this->client->request('GET', '/events?minTickets=2');
        $this->assertSame(['Tunis Jazz Night', 'Budget Comedy Show', 'Free Poetry Reading'], $this->titles($crawler));

        // 53 is the exact number left for Jazz.
        $crawler = $this->client->request('GET', '/events?minTickets=53');
        $this->assertSame(['Tunis Jazz Night'], $this->titles($crawler));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidFilterProvider(): iterable
    {
        yield 'price not a number' => ['maxPrice=abc'];
        yield 'negative price' => ['maxPrice=-5'];
        yield 'price too high' => ['maxPrice=999999999'];
        yield 'price as array' => ['maxPrice[]=10'];
        yield 'price with SQL' => ['maxPrice='.rawurlencode("1 OR 1=1")];
        yield 'tickets not a number' => ['minTickets=abc'];
        yield 'zero tickets' => ['minTickets=0'];
        yield 'negative tickets' => ['minTickets=-1'];
        yield 'decimal tickets' => ['minTickets=2.5'];
        yield 'tickets too high' => ['minTickets=99999999'];
        yield 'tickets with SQL' => ['minTickets='.rawurlencode("1; DROP TABLE event")];
    }

    #[DataProvider('invalidFilterProvider')]
    public function testInvalidFilterValuesAreIgnored(string $query): void
    {
        $crawler = $this->client->request('GET', '/events?'.$query);

        // Never a 422 or 500: the bad filter is dropped and every listed event shows.
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(5, $this->titles($crawler));
    }

    public function testInvalidFilterDoesNotDropTheValidOnes(): void
    {
        $crawler = $this->client->request('GET', '/events?maxPrice=abc&minTickets=3&category=theatre');

        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(['Free Poetry Reading'], $this->titles($crawler));
    }

    public function testNewFiltersCombineWithExistingFilters(): void
    {
        $crawler = $this->client->request('GET', '/events?category=music&maxPrice=30&availableOnly=1');
        $this->assertSame(['Tunis Jazz Night'], $this->titles($crawler));

        $crawler = $this->client->request('GET', '/events?city=Sousse&maxPrice=20');
        $this->assertSame(['Sold Out Rock Concert', 'Free Poetry Reading'], $this->titles($crawler));

        $crawler = $this->client->request('GET', '/events?q=comedy&minTickets=1');
        $this->assertSame(['Budget Comedy Show'], $this->titles($crawler));

        $crawler = $this->client->request('GET', '/events?city=Sousse&availableOnly=1&maxPrice=10');
        $this->assertSame(['Free Poetry Reading'], $this->titles($crawler));
    }

    public function testUnpublishedAndEndedEventsStayHiddenWithFilters(): void
    {
        // Only the draft, cancelled and past events have 5.000 TND tickets.
        $crawler = $this->client->request('GET', '/events?maxPrice=5&minTickets=100');

        $this->assertResponseIsSuccessful();
        $this->assertSame([], $this->titles($crawler));
        $this->assertStringContainsString('No events found.', $crawler->text());
    }

    public function testFormKeepsSubmittedFilterValues(): void
    {
        $crawler = $this->client->request('GET', '/events?maxPrice=20&minTickets=2&availableOnly=1');

        $this->assertSame(20.0, (float) $crawler->filter('input[name="maxPrice"]')->attr('value'));
        $this->assertSame('2', $crawler->filter('input[name="minTickets"]')->attr('value'));
        $this->assertNotNull($crawler->filter('input[name="availableOnly"]')->attr('checked'));

        // An ignored value is shown back with an error message, like a bad
        // date, but it does not filter the list.
        $crawler = $this->client->request('GET', '/events?minTickets=-1&maxPrice=abc');
        $this->assertStringContainsString('Please enter a number between 1 and 10000.', $crawler->text());
        $this->assertStringContainsString('Please enter a valid price.', $crawler->text());
        $this->assertCount(5, $this->titles($crawler));
        $this->assertNull($crawler->filter('input[name="availableOnly"]')->attr('checked'));
    }

    public function testPaginationKeepsTheFilters(): void
    {
        // 10 more cheap events with tickets: 10 + Comedy + Poetry = 12 under 12 TND.
        // setUp() cleared the entity manager, so load the category and venue again.
        $music = $this->em->getRepository(Category::class)->findOneBy(['slug' => 'music']);
        $tunis = $this->em->getRepository(Venue::class)->findOneBy(['city' => 'Tunis']);
        for ($i = 1; $i <= 10; ++$i) {
            $event = $this->makeEvent(sprintf('Cheap Show %02d', $i), $music, $tunis, sprintf('+%d days', 20 + $i));
            $this->makeTicketType('Standard', 12000, 10, 0, $event);
        }
        $this->em->flush();
        $this->em->clear();

        $crawler = $this->client->request('GET', '/events?maxPrice=12&availableOnly=1');
        $this->assertStringContainsString('12 events found.', $crawler->text());
        $this->assertCount(9, $this->titles($crawler));

        $next = $crawler->selectLink('Next')->link()->getUri();
        $this->assertStringContainsString('maxPrice=12', $next);
        $this->assertStringContainsString('availableOnly=1', $next);
        $this->assertStringContainsString('page=2', $next);

        $crawler = $this->client->request('GET', $next);
        $this->assertCount(3, $this->titles($crawler));
        $this->assertNotContains('Tunis Jazz Night', $this->titles($crawler));
    }

    /**
     * @return list<string>
     */
    private function titles(Crawler $crawler): array
    {
        return $crawler->filter('#main-content ul li > a')->each(static fn (Crawler $link): string => $link->text());
    }

    private function card(Crawler $crawler, string $title): string
    {
        return $crawler->filter('#main-content ul li')->reduce(
            static fn (Crawler $li): bool => $li->filter('a')->count() > 0 && $li->filter('a')->text() === $title,
        )->text();
    }

    /**
     * The catalogue is ordered by start date, so each event gets its own
     * $startsIn to keep the expected order in the assertions predictable.
     */
    private function makeEvent(string $title, Category $category, Venue $venue, string $startsIn, EventStatus $status = EventStatus::Published): Event
    {
        $start = new \DateTimeImmutable($startsIn);

        $event = (new Event())
            ->setTitle($title)
            ->setSlug(strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $title), '-')))
            ->setDescription('A test event.')
            ->setPrice(15000)
            ->setPosterFilename('placeholder.jpg')
            ->setStartAt($start)
            ->setEndAt($start->modify('+3 hours'))
            ->setStatus($status)
            ->setCategory($category)
            ->setVenue($venue);
        $this->em->persist($event);

        return $event;
    }

    private function makeTicketType(string $name, int $price, int $quantity, int $sold, Event $event): TicketType
    {
        $ticketType = (new TicketType())
            ->setName($name)
            ->setPrice($price)
            ->setQuantity($quantity)
            ->setSold($sold);
        $event->addTicketType($ticketType);
        $this->em->persist($ticketType);

        return $ticketType;
    }
}