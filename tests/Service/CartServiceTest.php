<?php

namespace App\Tests\Service;

use App\Entity\Event;
use App\Repository\EventRepository;
use App\Service\CartService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Unit test: no database. The repository is replaced by a stub that
 * "knows" two published events, and the session lives in memory.
 */
class CartServiceTest extends TestCase
{
    private Session $session;
    private CartService $cart;
    private Event $jazz;
    private Event $meetup;

    protected function setUp(): void
    {
        $this->jazz = $this->makeEvent(1, 25000);
        $this->meetup = $this->makeEvent(2, 0);

        $repository = $this->createStub(EventRepository::class);
        $repository->method('findPublishedUpcomingByIds')->willReturnCallback(
            fn (array $ids): array => array_intersect_key([1 => $this->jazz, 2 => $this->meetup], array_flip($ids))
        );

        $this->session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($this->session);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $this->cart = new CartService($requestStack, $repository);
    }

    public function testAddComputesSubtotalAndTotalFromDatabasePrice(): void
    {
        $this->cart->add($this->jazz, 2);
        $this->cart->add($this->meetup, 1);

        $this->assertSame(50000, $this->cart->getTotal());
        $this->assertSame(3, $this->cart->count());
        // Only ids and quantities are stored in the session.
        $this->assertSame([1 => 2, 2 => 1], $this->session->get('cart'));
    }

    public function testQuantityIsCappedAtTen(): void
    {
        $this->cart->add($this->jazz, 8);
        $this->assertSame(10, $this->cart->add($this->jazz, 5));
    }

    public function testSetQuantityAndRemoveOnlyWorkForItemsInCart(): void
    {
        $this->assertFalse($this->cart->setQuantity(1, 3));
        $this->assertFalse($this->cart->remove(1));

        $this->cart->add($this->jazz, 1);
        $this->assertTrue($this->cart->setQuantity(1, 4));
        $this->assertSame(100000, $this->cart->getTotal());
        $this->assertTrue($this->cart->remove(1));
        $this->assertSame([], $this->cart->getItems());
    }

    public function testUnknownOrUnpublishedEventsAndJunkAreDropped(): void
    {
        // 99 is not returned by the repository (deleted, draft, cancelled or past).
        $this->session->set('cart', [1 => 1, 99 => 3, 'x' => 2, 2 => 'abc', 3 => -1]);

        $this->assertSame(1, $this->cart->count());
        $this->assertSame([1 => 1], $this->session->get('cart'));
    }

    public function testClear(): void
    {
        $this->cart->add($this->jazz, 1);
        $this->cart->clear();
        $this->assertSame(0, $this->cart->count());
    }

    private function makeEvent(int $id, int $price): Event
    {
        $event = (new Event())->setTitle('Event '.$id)->setPrice($price);
        (new \ReflectionProperty(Event::class, 'id'))->setValue($event, $id);

        return $event;
    }
}