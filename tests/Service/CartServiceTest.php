<?php

namespace App\Tests\Service;

use App\Entity\Event;
use App\Entity\TicketType;
use App\Repository\TicketTypeRepository;
use App\Service\CartService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Unit test: no database. The repository is replaced by a stub that
 * "knows" two bookable ticket types, and the session lives in memory.
 */
class CartServiceTest extends TestCase
{
    private Session $session;
    private CartService $cart;
    private TicketType $standard;
    private TicketType $free;

    protected function setUp(): void
    {
        $event = (new Event())->setTitle('Tunis Jazz Night');
        $this->standard = $this->makeTicketType(1, 'Standard', 25000, 100, $event);
        $this->free = $this->makeTicketType(2, 'Free pass', 0, 50, $event);

        $repository = $this->createStub(TicketTypeRepository::class);
        $repository->method('findBookableByIds')->willReturnCallback(
            fn (array $ids): array => array_intersect_key([1 => $this->standard, 2 => $this->free], array_flip($ids))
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
        $this->cart->add($this->standard, 2);
        $this->cart->add($this->free, 1);

        $this->assertSame(50000, $this->cart->getTotal());
        $this->assertSame(3, $this->cart->count());
        // Only ticket type ids and quantities are stored in the session.
        $this->assertSame([1 => 2, 2 => 1], $this->session->get('cart_tickets'));

        $items = $this->cart->getItems();
        $this->assertSame($this->standard, $items[0]['ticketType']);
        $this->assertSame('Tunis Jazz Night', $items[0]['event']->getTitle());
        $this->assertSame(100, $items[0]['ticketsLeft']);
    }

    public function testQuantityIsCappedAtTen(): void
    {
        $this->cart->add($this->standard, 8);
        $this->assertSame(10, $this->cart->add($this->standard, 5));
    }

    public function testSetQuantityAndRemoveOnlyWorkForItemsInCart(): void
    {
        $this->assertFalse($this->cart->setQuantity(1, 3));
        $this->assertFalse($this->cart->remove(1));

        $this->cart->add($this->standard, 1);
        $this->assertTrue($this->cart->setQuantity(1, 4));
        $this->assertSame(100000, $this->cart->getTotal());
        $this->assertTrue($this->cart->remove(1));
        $this->assertSame([], $this->cart->getItems());
    }

    public function testUnknownOrUnbookableTicketTypesAndJunkAreDropped(): void
    {
        // 99 is not returned by the repository (deleted, or its event is draft, cancelled or past).
        $this->session->set('cart_tickets', [1 => 1, 99 => 3, 'x' => 2, 2 => 'abc', 3 => -1]);

        $this->assertSame(1, $this->cart->count());
        $this->assertSame([1 => 1], $this->session->get('cart_tickets'));
    }

    public function testOldEventBasedCartIsDropped(): void
    {
        // Before ticket types the cart was "cart" => [eventId => quantity].
        // Those ids are event ids, not ticket type ids, so they are discarded.
        $this->session->set('cart', [1 => 2]);

        $this->assertSame(0, $this->cart->count());
        $this->assertFalse($this->session->has('cart'));
    }

    public function testSoldOutLineStaysVisibleWithZeroTicketsLeft(): void
    {
        $this->cart->add($this->standard, 2);
        $this->standard->setSold(100);

        $items = $this->cart->getItems();
        $this->assertCount(1, $items);
        $this->assertSame(0, $items[0]['ticketsLeft']);
    }

    public function testClear(): void
    {
        $this->cart->add($this->standard, 1);
        $this->cart->clear();
        $this->assertSame(0, $this->cart->count());
    }

    private function makeTicketType(int $id, string $name, int $price, int $quantity, Event $event): TicketType
    {
        $ticketType = (new TicketType())->setName($name)->setPrice($price)->setQuantity($quantity)->setEvent($event);
        (new \ReflectionProperty(TicketType::class, 'id'))->setValue($ticketType, $id);

        return $ticketType;
    }
}