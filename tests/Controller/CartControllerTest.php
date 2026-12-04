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
 * Functional tests for CartController HTTP routes, CSRF tokens, method rules,
 * quantity/price tampering and checkout authorization against hypegate_test.
 */
class CartControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $john;
    private User $unverifiedBob;
    private Event $jazz;
    private Event $meetup;
    private Event $draftEvent;
    private TicketType $jazzStandard;
    private TicketType $meetupFree;
    private TicketType $draftTicket;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);

        $connection = $this->em->getConnection();
        foreach (['reservation_item', 'reservation', 'ticket_type', 'event', 'venue', 'category', 'reset_password_request', '`user`'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }

        $this->john = $this->makeUser('john.doe@example.com', 'John', 'Doe', true);
        $this->unverifiedBob = $this->makeUser('bob.martin@example.com', 'Bob', 'Martin', false);

        $category = (new Category())->setName('Music')->setSlug('music');
        $venue = (new Venue())->setName('Medina Hall')->setAddress('12 Avenue de la Kasbah')->setCity('Tunis')->setCapacity(10);

        $this->jazz = $this->makeEvent('Tunis Jazz Night', 'tunis-jazz-night', 25000, '+10 days', EventStatus::Published, $category, $venue);
        $this->meetup = $this->makeEvent('Web Dev Meetup', 'web-dev-meetup', 0, '+12 days', EventStatus::Published, $category, $venue);
        $this->draftEvent = $this->makeEvent('Secret Draft', 'secret-draft', 10000, '+14 days', EventStatus::Draft, $category, $venue);

        $this->em->persist($this->john);
        $this->em->persist($this->unverifiedBob);
        $this->em->persist($category);
        $this->em->persist($venue);
        $this->em->persist($this->jazz);
        $this->em->persist($this->meetup);
        $this->em->persist($this->draftEvent);

        $this->jazzStandard = $this->makeTicketType('Standard', 25000, 10, $this->jazz);
        $this->meetupFree = $this->makeTicketType('Free pass', 0, 10, $this->meetup);
        $this->draftTicket = $this->makeTicketType('Standard', 10000, 10, $this->draftEvent);
        $this->em->persist($this->jazzStandard);
        $this->em->persist($this->meetupFree);
        $this->em->persist($this->draftTicket);
        $this->em->flush();
    }

    public function testAnonymousUserIsRedirectedToLoginOnCartAndMutations(): void
    {
        $jazzId = (int) $this->jazzStandard->getId();

        $this->client->request('GET', '/cart');
        $this->assertResponseRedirects('/login');

        foreach ([
            '/cart/add/'.$jazzId,
            '/cart/update/'.$jazzId,
            '/cart/remove/'.$jazzId,
            '/cart/clear',
            '/cart/checkout',
        ] as $path) {
            $this->client->request('POST', $path, ['_token' => 'x', 'quantity' => 1]);
            $this->assertResponseRedirects('/login');
        }
    }

    public function testGetOnPostOnlyCartRoutesReturns405(): void
    {
        $this->client->loginUser($this->john);
        $jazzId = (int) $this->jazzStandard->getId();

        foreach ([
            '/cart/add/'.$jazzId,
            '/cart/update/'.$jazzId,
            '/cart/remove/'.$jazzId,
            '/cart/clear',
            '/cart/checkout',
        ] as $path) {
            $this->client->request('GET', $path);
            $this->assertResponseStatusCodeSame(405);
        }

        $this->client->request('POST', '/cart');
        $this->assertResponseStatusCodeSame(405);
    }

    public function testAddRejectsMissingForgedAndCrossEventCsrfTokens(): void
    {
        $this->client->loginUser($this->john);
        $jazzId = (int) $this->jazzStandard->getId();
        $meetupId = (int) $this->meetupFree->getId();

        $eventCrawler = $this->client->request('GET', '/events/'.$this->jazz->getSlug());
        $this->assertResponseIsSuccessful();
        $jazzAddToken = $this->tokenForAction($eventCrawler, '/cart/add/'.$jazzId);

        // Missing token -> 403
        $this->client->request('POST', '/cart/add/'.$jazzId, ['quantity' => 2]);
        $this->assertResponseStatusCodeSame(403);

        // Forged token -> 403
        $this->client->request('POST', '/cart/add/'.$jazzId, ['_token' => 'forged', 'quantity' => 2]);
        $this->assertResponseStatusCodeSame(403);

        // Cross-ticket-type token reuse (jazz token sent to meetup) -> 403
        $this->client->request('POST', '/cart/add/'.$meetupId, ['_token' => $jazzAddToken, 'quantity' => 1]);
        $this->assertResponseStatusCodeSame(403);

        // Cart is still empty.
        $cartCrawler = $this->client->request('GET', '/cart');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Your cart is empty.', $cartCrawler->text());

        // Valid token succeeds.
        $this->client->request('POST', '/cart/add/'.$jazzId, ['_token' => $jazzAddToken, 'quantity' => 2]);
        $this->assertResponseRedirects('/cart');
        $cartCrawler = $this->client->followRedirect();
        $this->assertStringContainsString('50.000 TND', $cartCrawler->text());
    }

    public function testUpdateRemoveClearAndCheckoutEnforceCsrfTokens(): void
    {
        $this->client->loginUser($this->john);
        $jazzId = (int) $this->jazzStandard->getId();

        $this->addViaForm($this->jazzStandard, 2);

        $cartCrawler = $this->client->request('GET', '/cart');
        $updateToken = $this->tokenForAction($cartCrawler, '/cart/update/'.$jazzId);
        $removeToken = $this->tokenForAction($cartCrawler, '/cart/remove/'.$jazzId);
        $clearToken = $this->tokenForAction($cartCrawler, '/cart/clear');

        // Update rejects missing, forged, and wrong-action tokens.
        $this->client->request('POST', '/cart/update/'.$jazzId, ['quantity' => 5]);
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/cart/update/'.$jazzId, ['_token' => 'forged', 'quantity' => 5]);
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/cart/update/'.$jazzId, ['_token' => $removeToken, 'quantity' => 5]);
        $this->assertResponseStatusCodeSame(403);

        // Remove rejects missing, forged, and wrong-action tokens.
        $this->client->request('POST', '/cart/remove/'.$jazzId);
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/cart/remove/'.$jazzId, ['_token' => 'forged']);
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/cart/remove/'.$jazzId, ['_token' => $updateToken]);
        $this->assertResponseStatusCodeSame(403);

        // Clear rejects missing and forged tokens.
        $this->client->request('POST', '/cart/clear');
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/cart/clear', ['_token' => 'forged']);
        $this->assertResponseStatusCodeSame(403);

        // Checkout rejects missing and forged tokens.
        $this->client->request('POST', '/cart/checkout');
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/cart/checkout', ['_token' => 'forged']);
        $this->assertResponseStatusCodeSame(403);

        // Nothing changed in session or DB.
        $this->assertSame(0, $this->em->getRepository(Reservation::class)->count([]));
        $cartCrawler = $this->client->request('GET', '/cart');
        $this->assertStringContainsString('50.000 TND', $cartCrawler->text());

        // Valid update token works.
        $this->client->request('POST', '/cart/update/'.$jazzId, ['_token' => $updateToken, 'quantity' => 3]);
        $this->assertResponseRedirects('/cart');
        $cartCrawler = $this->client->followRedirect();
        $this->assertStringContainsString('75.000 TND', $cartCrawler->text());

        // Valid remove token works.
        $this->client->request('POST', '/cart/remove/'.$jazzId, ['_token' => $removeToken]);
        $this->assertResponseRedirects('/cart');
        $cartCrawler = $this->client->followRedirect();
        $this->assertStringContainsString('Your cart is empty.', $cartCrawler->text());

        // Re-add then clear with valid clear token.
        $this->addViaForm($this->jazzStandard, 1);
        $this->client->request('POST', '/cart/clear', ['_token' => $clearToken]);
        $this->assertResponseRedirects('/cart');
        $cartCrawler = $this->client->followRedirect();
        $this->assertStringContainsString('Your cart is empty.', $cartCrawler->text());
    }

    public function testQuantityAndPriceTamperingAreSafelyHandled(): void
    {
        $this->client->loginUser($this->john);
        $jazzId = (int) $this->jazzStandard->getId();

        // Ticket types of draft events and unknown ids return 404.
        $this->client->request('POST', '/cart/add/'.$this->draftTicket->getId(), ['_token' => 'x', 'quantity' => 1]);
        $this->assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/cart/add/999999', ['_token' => 'x', 'quantity' => 1]);
        $this->assertResponseStatusCodeSame(404);

        $eventCrawler = $this->client->request('GET', '/events/'.$this->jazz->getSlug());
        $addToken = $this->tokenForAction($eventCrawler, '/cart/add/'.$jazzId);

        // Invalid scalar quantities are rejected with flash error and redirect back to event.
        foreach (['0', '-1', 'abc', '11', '1.5', ''] as $badQty) {
            $this->client->request('POST', '/cart/add/'.$jazzId, ['_token' => $addToken, 'quantity' => $badQty]);
            $this->assertResponseRedirects('/events/'.$this->jazz->getSlug());
            $crawler = $this->client->followRedirect();
            $this->assertSelectorExists('.flash-error');
            $this->assertStringContainsString('Quantity must be a whole number between 1 and 10.', $crawler->text());
        }

        // Non-scalar array quantity returns 400 Bad Request.
        $this->client->request('POST', '/cart/add/'.$jazzId, ['_token' => $addToken, 'quantity' => ['1']]);
        $this->assertResponseStatusCodeSame(400);

        // Adding 6 then 7 (with forged price/total fields) caps at 10 and ignores forged prices.
        $this->client->request('POST', '/cart/add/'.$jazzId, [
            '_token' => $addToken,
            'quantity' => 6,
            'price' => 1,
            'subtotal' => 1,
        ]);
        $this->assertResponseRedirects('/cart');

        $this->client->request('POST', '/cart/add/'.$jazzId, ['_token' => $addToken, 'quantity' => 7]);
        $this->assertResponseRedirects('/cart');
        $cartCrawler = $this->client->followRedirect();
        $this->assertStringContainsString('You can book at most 10 tickets per ticket type.', $cartCrawler->text());
        $this->assertStringContainsString('250.000 TND', $cartCrawler->text());

        // Invalid quantities on update leave quantity at 10.
        $updateToken = $this->tokenForAction($cartCrawler, '/cart/update/'.$jazzId);
        foreach (['0', '-2', 'abc', '99'] as $badQty) {
            $this->client->request('POST', '/cart/update/'.$jazzId, ['_token' => $updateToken, 'quantity' => $badQty]);
            $this->assertResponseRedirects('/cart');
            $cartCrawler = $this->client->followRedirect();
            $this->assertSelectorExists('.flash-error');
            $this->assertStringContainsString('250.000 TND', $cartCrawler->text());
        }

        // Someone else bought 5 of the 10 Standard tickets, so checkout of 10 fails.
        $this->em->getConnection()->executeStatement('UPDATE ticket_type SET sold = 5 WHERE id = ?', [$jazzId]);

        $checkoutToken = $this->tokenForAction($cartCrawler, '/cart/checkout');
        $this->client->request('POST', '/cart/checkout', ['_token' => $checkoutToken, 'totalAmount' => 1]);
        $this->assertResponseRedirects('/cart');
        $cartCrawler = $this->client->followRedirect();
        $this->assertStringContainsString('Only 5 "Standard" ticket(s) left for "Tunis Jazz Night".', $cartCrawler->text());
        $this->assertStringContainsString('250.000 TND', $cartCrawler->text());
        $this->assertSame(0, $this->em->getRepository(Reservation::class)->count([]));
    }

    public function testCheckoutBlocksUnverifiedUserAndSucceedsForVerifiedUser(): void
    {
        // Unverified Bob: disabled button + forced POST with valid token is rejected.
        $this->client->loginUser($this->unverifiedBob);
        $this->addViaForm($this->jazzStandard, 1);

        $bobCart = $this->client->request('GET', '/cart');
        $this->assertSelectorExists('button[disabled]:contains("Confirm reservation")');
        $bobCheckoutToken = $this->tokenForAction($bobCart, '/cart/checkout');

        $this->client->request('POST', '/cart/checkout', ['_token' => $bobCheckoutToken]);
        $this->assertResponseRedirects('/cart');
        $bobCartAfter = $this->client->followRedirect();
        $this->assertStringContainsString('Please verify your email address before booking.', $bobCartAfter->text());
        $this->assertSame(0, $this->em->getRepository(Reservation::class)->count([]));
        $this->assertStringContainsString('25.000 TND', $bobCartAfter->text());

        // Log out Bob so John gets a fresh session, then verify John checks out cleanly.
        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->filter('form[action="/logout"]')->form());
        $this->client->loginUser($this->john);
        $this->addViaForm($this->jazzStandard, 2);

        $johnCart = $this->client->request('GET', '/cart');
        $johnCheckoutToken = $this->tokenForAction($johnCart, '/cart/checkout');

        $this->client->request('POST', '/cart/checkout', [
            '_token' => $johnCheckoutToken,
            'price' => 1,
            'totalAmount' => 1,
        ]);
        $this->assertResponseRedirects('/reservations');

        $reservations = $this->em->getRepository(Reservation::class)->findAll();
        $this->assertCount(1, $reservations);
        $this->assertSame(ReservationStatus::Confirmed, $reservations[0]->getStatus());
        $this->assertSame(50000, $reservations[0]->getTotalAmount());

        $emptyCart = $this->client->request('GET', '/cart');
        $this->assertStringContainsString('Your cart is empty.', $emptyCart->text());
    }

    public function testRemoveAndEmptyCartFormsUseConfirmController(): void
    {
        $this->client->loginUser($this->john);
        $this->addViaForm($this->jazzStandard, 2);
        $crawler = $this->client->request('GET', '/cart');
        $this->assertResponseIsSuccessful();

        $remove = $crawler->filter(sprintf('form[action="/cart/remove/%d"]', $this->jazzStandard->getId()));
        $this->assertCount(1, $remove);
        $this->assertSame('confirm', $remove->attr('data-controller'));
        $this->assertSame('submit->confirm#ask', $remove->attr('data-action'));
        $this->assertNotEmpty($remove->attr('data-confirm-message-value'));
        $this->assertSame('Yes, remove', $remove->attr('data-confirm-confirm-label-value'));

        $clear = $crawler->filter('form[action="/cart/clear"]');
        $this->assertCount(1, $clear);
        $this->assertSame('confirm', $clear->attr('data-controller'));
        $this->assertSame('submit->confirm#ask', $clear->attr('data-action'));
        $this->assertSame('Yes, empty cart', $clear->attr('data-confirm-confirm-label-value'));
    }

    private function addViaForm(TicketType $ticketType, int $quantity): void
    {
        $eventCrawler = $this->client->request('GET', '/events/'.$ticketType->getEvent()->getSlug());
        $token = $this->tokenForAction($eventCrawler, '/cart/add/'.$ticketType->getId());

        $this->client->request('POST', '/cart/add/'.$ticketType->getId(), [
            '_token' => $token,
            'quantity' => $quantity,
        ]);
        $this->assertResponseRedirects('/cart');
    }

    private function tokenForAction(Crawler $crawler, string $action): string
    {
        $selector = sprintf('form[action="%s"] input[name="_token"]', $action);
        $node = $crawler->filter($selector);
        $this->assertGreaterThan(0, $node->count(), 'Expected CSRF input for action '.$action);

        return (string) $node->attr('value');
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

    private function makeUser(string $email, string $firstName, string $lastName, bool $verified): User
    {
        return (new User())
            ->setEmail($email)
            ->setFirstName($firstName)
            ->setLastName($lastName)
            ->setPassword('not-a-real-hash')
            ->setIsVerified($verified);
    }

    private function makeEvent(
        string $title,
        string $slug,
        int $price,
        string $startModifier,
        EventStatus $status,
        Category $category,
        Venue $venue,
    ): Event {
        $start = new \DateTimeImmutable($startModifier);

        return (new Event())
            ->setTitle($title)
            ->setSlug($slug)
            ->setDescription('A test event.')
            ->setPrice($price)
            ->setPosterFilename('placeholder.jpg')
            ->setStartAt($start)
            ->setEndAt($start->modify('+3 hours'))
            ->setStatus($status)
            ->setCategory($category)
            ->setVenue($venue);
    }
}