<?php

namespace App\Service;

use App\Entity\Event;
use App\Entity\TicketType;
use App\Repository\TicketTypeRepository;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Session cart.
 *
 * The session only stores [ticketTypeId => quantity] as integers. Names and
 * prices are never stored: they are always re-read from the database, so a
 * price cannot be tampered with and a price change is always applied.
 */
class CartService
{
    public const int MAX_QUANTITY = 10;

    // New key: the old "cart" key stored eventId => quantity. Reading it as
    // ticket type ids would put the wrong tickets in the cart, so old carts
    // are dropped instead (see getRawCart()).
    private const string SESSION_KEY = 'cart_tickets';
    private const string LEGACY_SESSION_KEY = 'cart';

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly TicketTypeRepository $ticketTypeRepository,
    ) {
    }

    /**
     * Adds $quantity tickets. The total for one ticket type is capped at MAX_QUANTITY.
     *
     * @return int the new quantity for this ticket type
     */
    public function add(TicketType $ticketType, int $quantity): int
    {
        $cart = $this->getRawCart();
        $id = (int) $ticketType->getId();

        $newQuantity = min(self::MAX_QUANTITY, ($cart[$id] ?? 0) + $quantity);
        $cart[$id] = $newQuantity;
        $this->saveRawCart($cart);

        return $newQuantity;
    }

    /**
     * Replaces the quantity of a ticket type already in the cart.
     *
     * @return bool false if the ticket type is not in the cart
     */
    public function setQuantity(int $ticketTypeId, int $quantity): bool
    {
        $cart = $this->getRawCart();
        if (!isset($cart[$ticketTypeId])) {
            return false;
        }

        $cart[$ticketTypeId] = max(1, min(self::MAX_QUANTITY, $quantity));
        $this->saveRawCart($cart);

        return true;
    }

    /**
     * @return bool false if the ticket type was not in the cart
     */
    public function remove(int $ticketTypeId): bool
    {
        $cart = $this->getRawCart();
        if (!isset($cart[$ticketTypeId])) {
            return false;
        }

        unset($cart[$ticketTypeId]);
        $this->saveRawCart($cart);

        return true;
    }

    public function clear(): void
    {
        $this->getSession()->remove(self::SESSION_KEY);
    }

    /**
     * Cart lines with fresh data from the database.
     *
     * Ticket types that were deleted, or whose event was unpublished,
     * cancelled or is now over, are silently dropped from the session.
     * Sold-out lines are kept (ticketsLeft = 0) so the user sees why the
     * checkout fails and can remove them.
     *
     * @return list<array{ticketType: TicketType, event: Event, quantity: int, subtotal: int, ticketsLeft: int}>
     */
    public function getItems(): array
    {
        $cart = $this->getRawCart();
        if ($cart === []) {
            return [];
        }

        // One query for every ticket type in the cart.
        $ticketTypes = $this->ticketTypeRepository->findBookableByIds(array_keys($cart));

        $items = [];
        $cleanCart = [];
        foreach ($cart as $id => $quantity) {
            if (!isset($ticketTypes[$id])) {
                continue;
            }

            $ticketType = $ticketTypes[$id];
            $cleanCart[$id] = $quantity;
            $items[] = [
                'ticketType' => $ticketType,
                'event' => $ticketType->getEvent(),
                'quantity' => $quantity,
                // Price in millimes, always taken from the database.
                'subtotal' => (int) $ticketType->getPrice() * $quantity,
                'ticketsLeft' => $ticketType->getTicketsLeft(),
            ];
        }

        if ($cleanCart !== $cart) {
            $this->saveRawCart($cleanCart);
        }

        return $items;
    }

    /**
     * Total in millimes.
     */
    public function getTotal(): int
    {
        return array_sum(array_column($this->getItems(), 'subtotal'));
    }

    /**
     * Number of tickets (sum of quantities) of valid ticket types.
     */
    public function count(): int
    {
        return array_sum(array_column($this->getItems(), 'quantity'));
    }

    /**
     * Raw cart (ticketTypeId => quantity) for the checkout. It contains no
     * price: CheckoutService re-reads everything from the database.
     *
     * @return array<int, int>
     */
    public function getQuantities(): array
    {
        return $this->getRawCart();
    }

    /**
     * Reads the cart from the session and keeps only valid int => int pairs.
     *
     * @return array<int, int>
     */
    private function getRawCart(): array
    {
        $session = $this->getSession();
        if ($session->has(self::LEGACY_SESSION_KEY)) {
            // Cart from before ticket types (eventId => quantity): drop it.
            $session->remove(self::LEGACY_SESSION_KEY);
        }

        $raw = $session->get(self::SESSION_KEY, []);
        if (!\is_array($raw)) {
            return [];
        }

        $cart = [];
        foreach ($raw as $id => $quantity) {
            if (\is_int($id) && $id > 0 && \is_int($quantity) && $quantity >= 1) {
                $cart[$id] = min(self::MAX_QUANTITY, $quantity);
            }
        }

        return $cart;
    }

    /**
     * @param array<int, int> $cart
     */
    private function saveRawCart(array $cart): void
    {
        $this->getSession()->set(self::SESSION_KEY, $cart);
    }

    private function getSession(): SessionInterface
    {
        return $this->requestStack->getSession();
    }
}