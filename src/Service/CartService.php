<?php

namespace App\Service;

use App\Entity\Event;
use App\Repository\EventRepository;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Session cart.
 *
 * The session only stores [eventId => quantity] as integers. Titles and
 * prices are never stored: they are always re-read from the database, so a
 * price cannot be tampered with and a price change is always applied.
 */
class CartService
{
    public const int MAX_QUANTITY = 10;

    private const string SESSION_KEY = 'cart';

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly EventRepository $eventRepository,
    ) {
    }

    /**
     * Adds $quantity tickets. The total for one event is capped at MAX_QUANTITY.
     *
     * @return int the new quantity for this event
     */
    public function add(Event $event, int $quantity): int
    {
        $cart = $this->getRawCart();
        $id = (int) $event->getId();

        $newQuantity = min(self::MAX_QUANTITY, ($cart[$id] ?? 0) + $quantity);
        $cart[$id] = $newQuantity;
        $this->saveRawCart($cart);

        return $newQuantity;
    }

    /**
     * Replaces the quantity of an event already in the cart.
     *
     * @return bool false if the event is not in the cart
     */
    public function setQuantity(int $eventId, int $quantity): bool
    {
        $cart = $this->getRawCart();
        if (!isset($cart[$eventId])) {
            return false;
        }

        $cart[$eventId] = max(1, min(self::MAX_QUANTITY, $quantity));
        $this->saveRawCart($cart);

        return true;
    }

    /**
     * @return bool false if the event was not in the cart
     */
    public function remove(int $eventId): bool
    {
        $cart = $this->getRawCart();
        if (!isset($cart[$eventId])) {
            return false;
        }

        unset($cart[$eventId]);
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
     * Events that were deleted, unpublished, cancelled or are now over are
     * silently dropped from the session.
     *
     * @return list<array{event: Event, quantity: int, subtotal: int}>
     */
    public function getItems(): array
    {
        $cart = $this->getRawCart();
        if ($cart === []) {
            return [];
        }

        // One query for every event in the cart.
        $events = $this->eventRepository->findPublishedUpcomingByIds(array_keys($cart));

        $items = [];
        $cleanCart = [];
        foreach ($cart as $id => $quantity) {
            if (!isset($events[$id])) {
                continue;
            }

            $event = $events[$id];
            $cleanCart[$id] = $quantity;
            $items[] = [
                'event' => $event,
                'quantity' => $quantity,
                // Price in millimes, always taken from the database.
                'subtotal' => (int) $event->getPrice() * $quantity,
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
     * Number of tickets (sum of quantities) of valid events.
     */
    public function count(): int
    {
        return array_sum(array_column($this->getItems(), 'quantity'));
    }

    /**
     * Raw cart (eventId => quantity) for the checkout. It contains no price:
     * CheckoutService re-reads everything from the database.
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
        $raw = $this->getSession()->get(self::SESSION_KEY, []);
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