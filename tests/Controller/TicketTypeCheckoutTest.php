<?php

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\Event;
use App\Entity\Reservation;
use App\Entity\TicketType;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\EventStatus;
use App\Enum\ReservationStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Booking by ticket type through HTTP: event page, add to cart, stale cart
 * lines, sold out and checkout updating "sold" (hypegate_test database).
 */
class TicketTypeCheckoutTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $john;
    private Event $jazz;
    private Event $noTickets;
    private TicketType $standard;
    private TicketType $vip;
    private TicketType $soldOut;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->john = (new User())
            ->setEmail('john.doe@example.com')
            ->setFirstName('John')
            ->setLastName('Doe')
            ->setPassword('not-a-real-hash')
            ->setIsVerified(true);
        $category = (new Category())->setName('Music')->setSlug('music');
        $venue = (new Venue())->setName('Medina Hall')->setAddress('12 Avenue de la Kasbah')->setCity('Tunis')->setCapacity(100);
        $this->jazz = $this->makeEvent('Tunis Jazz Night', 'tunis-jazz-night', $category, $venue);
        $this->noTickets = $this->makeEvent('Indie Folk Evening', 'indie-folk-evening', $category, $venue);

        $this->standard = $this->makeTicketType('Standard', 25000, 50, 0, $this->jazz);
        $this->vip = $this->makeTicketType('VIP', 80000, 5, 2, $this->jazz);
        $this->soldOut = $this->makeTicketType('Early bird', 15000, 10, 10, $this->jazz);

        foreach ([$this->john, $category, $venue, $this->jazz, $this->noTickets, $this->standard, $this->vip, $this->soldOut] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        // Start the requests with an empty identity map, like a real request
        // (ticket types are then loaded in the mapped price order).
        $this->em->clear();
    }

    public function testEventPageListsTicketTypesWithTicketsLeftAndSoldOutBadge(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/events/tunis-jazz-night');
        $this->assertResponseIsSuccessful();

        $rows = $crawler->filter('table tbody tr');
        $this->assertCount(3, $rows);
        // Ordered by price: Early bird (15.000), Standard (25.000), VIP (80.000).
        $this->assertStringContainsString('Early bird', $rows->eq(0)->text());
        $this->assertStringContainsString('Sold out', $rows->eq(0)->text());
        $this->assertStringContainsString('Standard', $rows->eq(1)->text());
        $this->assertStringContainsString('25.000 TND', $rows->eq(1)->text());
        $this->assertStringContainsString('50', $rows->eq(1)->text());
        $this->assertStringContainsString('VIP', $rows->eq(2)->text());
        $this->assertStringContainsString('80.000 TND', $rows->eq(2)->text());
        $this->assertStringContainsString('3', $rows->eq(2)->text());

        // One add-to-cart form per ticket type that is not sold out.
        $this->assertCount(1, $crawler->filter(sprintf('form[action="/cart/add/%d"]', $this->standard->getId())));
        $this->assertCount(1, $crawler->filter(sprintf('form[action="/cart/add/%d"]', $this->vip->getId())));
        $this->assertCount(0, $crawler->filter(sprintf('form[action="/cart/add/%d"]', $this->soldOut->getId())));
        // The quantity field cannot go above the tickets left.
        $this->assertSame('3', $crawler->filter('#quantity-'.$this->vip->getId())->attr('max'));
    }

    public function testEventPageQuantityStepperMatchesCartMarkup(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/events/tunis-jazz-night');
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter(sprintf('form[action="/cart/add/%d"]', $this->standard->getId()));
        $this->assertCount(1, $form);
        $this->assertTrue($form->getNode(0)->hasAttribute('novalidate'));
        $this->assertSame('quantity', $form->attr('data-controller'));
        $this->assertSame('1', $form->attr('data-quantity-min-value'));
        $this->assertSame('10', $form->attr('data-quantity-max-value'));
        $this->assertSame('25000', $form->attr('data-quantity-price-value'));
        $this->assertCount(1, $form->filter('input.hg-stepper-input[data-quantity-target="input"]'));
        $this->assertCount(0, $form->filter('.hg-qty'));
        $this->assertCount(1, $form->filter('button.hg-stepper-btn[data-action="click->quantity#decrement"]'));
        $this->assertCount(1, $form->filter('button.hg-stepper-btn[data-action="click->quantity#increment"]'));
    }

    public function testEventWithoutTicketTypesIsNotBookable(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/events/indie-folk-evening');
        $this->assertResponseIsSuccessful();

        $this->assertStringContainsString('Tickets not available yet.', $crawler->text());
        $this->assertCount(0, $crawler->filter('form[action^="/cart/add/"]'));

        // A ticket type id that does not exist is a 404. Never reuse the event id
        // here: on a fresh database it can be equal to a real ticket type id.
        $missingId = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) + 1000 FROM ticket_type');
        $this->client->request('POST', '/cart/add/'.$missingId, ['_token' => 'x', 'quantity' => 1]);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testSoldOutTicketTypeCannotBeAdded(): void
    {
        $this->client->loginUser($this->john);
        $crawler = $this->client->request('GET', '/events/tunis-jazz-night');
        $token = $this->tokenForAction($crawler, '/cart/add/'.$this->vip->getId());

        // The last VIP tickets are sold while John is looking at the page.
        $this->em->getConnection()->executeStatement('UPDATE ticket_type SET sold = quantity WHERE id = ?', [$this->vip->getId()]);

        $this->client->request('POST', '/cart/add/'.$this->vip->getId(), ['_token' => $token, 'quantity' => 1]);
        $this->assertResponseRedirects('/events/tunis-jazz-night');
        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('"VIP" tickets for "Tunis Jazz Night" are sold out.', $crawler->filter('.flash-error')->text());

        $cart = $this->client->request('GET', '/cart');
        $this->assertStringContainsString('Your cart is empty.', $cart->text());
    }

    public function testCheckoutBooksTicketTypesAndIncrementsSold(): void
    {
        $this->client->loginUser($this->john);
        $this->addViaForm($this->standard, 2);
        $this->addViaForm($this->vip, 3);

        $cart = $this->client->request('GET', '/cart');
        $this->assertStringContainsString('Standard', $cart->text());
        $this->assertStringContainsString('VIP', $cart->text());
        // 2 x 25.000 + 3 x 80.000 = 290.000 TND
        $this->assertStringContainsString('290.000 TND', $cart->text());

        $this->client->request('POST', '/cart/checkout', ['_token' => $this->tokenForAction($cart, '/cart/checkout')]);
        $this->assertResponseRedirects('/reservations');

        $this->em->clear();
        $reservations = $this->em->getRepository(Reservation::class)->findAll();
        $this->assertCount(1, $reservations);
        $this->assertSame(ReservationStatus::Confirmed, $reservations[0]->getStatus());
        $this->assertSame(290000, $reservations[0]->getTotalAmount());
        $this->assertCount(2, $reservations[0]->getItems());
        foreach ($reservations[0]->getItems() as $item) {
            $this->assertNotNull($item->getTicketType());
            $this->assertSame($item->getTicketType()->getEvent()->getId(), $item->getEvent()->getId());
            $this->assertSame($item->getTicketType()->getPrice(), $item->getUnitPrice());
        }

        $this->assertSame(2, $this->em->getRepository(TicketType::class)->find($this->standard->getId())->getSold());
        $this->assertSame(5, $this->em->getRepository(TicketType::class)->find($this->vip->getId())->getSold());

        // The event page now shows VIP as sold out and 48 Standard left.
        $crawler = $this->client->request('GET', '/events/tunis-jazz-night');
        $this->assertStringContainsString('Sold out', $crawler->filter('table tbody tr')->eq(2)->text());
        $this->assertStringContainsString('48', $crawler->filter('table tbody tr')->eq(1)->text());

        // The reservation page shows the ticket type names.
        $show = $this->client->request('GET', '/reservations/'.$reservations[0]->getReference());
        $this->assertStringContainsString('VIP', $show->text());
        $this->assertStringContainsString('Standard', $show->text());
    }

    public function testSoldOutBetweenCartAndCheckoutIsRefusedAndNothingIsSaved(): void
    {
        $this->client->loginUser($this->john);
        $this->addViaForm($this->standard, 1);
        $this->addViaForm($this->vip, 2);
        $cart = $this->client->request('GET', '/cart');
        $checkoutToken = $this->tokenForAction($cart, '/cart/checkout');

        // Someone else buys the last VIP tickets.
        $this->em->getConnection()->executeStatement('UPDATE ticket_type SET sold = quantity WHERE id = ?', [$this->vip->getId()]);

        $cart = $this->client->request('GET', '/cart');
        $this->assertStringContainsString('Sold out', $cart->text());

        $this->client->request('POST', '/cart/checkout', ['_token' => $checkoutToken]);
        $this->assertResponseRedirects('/cart');
        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('"VIP" tickets for "Tunis Jazz Night" are sold out.', $crawler->filter('.flash-error')->text());

        // All or nothing: no reservation, and Standard was not taken either.
        $this->assertSame(0, $this->em->getRepository(Reservation::class)->count([]));
        $this->assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT sold FROM ticket_type WHERE id = ?', [$this->standard->getId()]));
    }

    public function testStaleCartLinesAreDroppedGracefully(): void
    {
        $this->client->loginUser($this->john);
        $this->addViaForm($this->standard, 1);
        $this->addViaForm($this->vip, 1);
        $cart = $this->client->request('GET', '/cart');
        $checkoutToken = $this->tokenForAction($cart, '/cart/checkout');

        // The admin deletes the VIP ticket type while it is in John's cart.
        $this->em->getConnection()->executeStatement('DELETE FROM ticket_type WHERE id = ?', [$this->vip->getId()]);

        // Checking out the stale cart is refused with a clear message.
        $this->client->request('POST', '/cart/checkout', ['_token' => $checkoutToken]);
        $this->assertResponseRedirects('/cart');
        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('A ticket in your cart is no longer available.', $crawler->text());
        $this->assertSame(0, $this->em->getRepository(Reservation::class)->count([]));

        // Showing the cart removed the deleted line: only Standard is left.
        $this->assertStringContainsString('Standard', $crawler->filter('[data-cart-items]')->text());
        $this->assertStringNotContainsString('VIP', $crawler->filter('[data-cart-items]')->text());

        // Then the event is unpublished: its tickets disappear from the cart too.
        $this->em->getConnection()->executeStatement('UPDATE event SET status = ? WHERE id = ?', [EventStatus::Draft->value, $this->jazz->getId()]);
        $cart = $this->client->request('GET', '/cart');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Your cart is empty.', $cart->text());
    }

    private function addViaForm(TicketType $ticketType, int $quantity): void
    {
        $crawler = $this->client->request('GET', '/events/'.$ticketType->getEvent()->getSlug());
        $this->client->request('POST', '/cart/add/'.$ticketType->getId(), [
            '_token' => $this->tokenForAction($crawler, '/cart/add/'.$ticketType->getId()),
            'quantity' => $quantity,
        ]);
        $this->assertResponseRedirects('/cart');
    }

    private function tokenForAction(Crawler $crawler, string $action): string
    {
        $node = $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $action));
        $this->assertGreaterThan(0, $node->count(), 'Expected CSRF input for action '.$action);

        return (string) $node->attr('value');
    }

    private function makeEvent(string $title, string $slug, Category $category, Venue $venue): Event
    {
        $start = new \DateTimeImmutable('+10 days');

        return (new Event())
            ->setTitle($title)
            ->setSlug($slug)
            ->setDescription('A test event.')
            ->setPrice(15000)
            ->setPosterFilename('placeholder.jpg')
            ->setStartAt($start)
            ->setEndAt($start->modify('+3 hours'))
            ->setStatus(EventStatus::Published)
            ->setCategory($category)
            ->setVenue($venue);
    }

    private function makeTicketType(string $name, int $price, int $quantity, int $sold, Event $event): TicketType
    {
        $ticketType = (new TicketType())
            ->setName($name)
            ->setPrice($price)
            ->setQuantity($quantity)
            ->setSold($sold);
        $event->addTicketType($ticketType);

        return $ticketType;
    }
}