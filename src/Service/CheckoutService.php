<?php

namespace App\Service;

use App\Entity\Reservation;
use App\Entity\ReservationItem;
use App\Entity\User;
use App\Enum\EventStatus;
use App\Enum\ReservationStatus;
use App\Exception\CheckoutException;
use App\Repository\ReservationRepository;
use App\Repository\TicketTypeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Turns a cart into a confirmed Reservation.
 *
 * Anti-tampering: only ticket type ids and quantities come from the cart.
 * Prices, status, dates and stock are all read from the database here.
 * No overselling: everything happens in one transaction with the ticket
 * types locked (SELECT ... FOR UPDATE) while "sold" is checked and updated.
 * All or nothing: if one line fails, nothing is saved and no stock moves.
 */
class CheckoutService
{
    private const string REFERENCE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TicketTypeRepository $ticketTypeRepository,
        private readonly ReservationRepository $reservationRepository,
    ) {
    }

    /**
     * @param array<int, int> $lines ticketTypeId => quantity (from CartService::getQuantities())
     *
     * @throws CheckoutException when the cart is empty, a ticket type is no
     *                           longer available, or there are not enough
     *                           tickets left
     */
    public function checkout(User $user, array $lines): Reservation
    {
        $lines = array_filter(
            $lines,
            fn ($quantity, $id) => \is_int($id) && \is_int($quantity) && $quantity >= 1 && $quantity <= CartService::MAX_QUANTITY,
            \ARRAY_FILTER_USE_BOTH,
        );
        if ($lines === []) {
            throw new CheckoutException('Your cart is empty.');
        }
        ksort($lines);

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            // 1. Lock the ticket types, in id order (first statement of the transaction).
            $ticketTypes = $this->ticketTypeRepository->findByIdsForUpdate(array_keys($lines));
            $now = new \DateTimeImmutable();

            $reservation = new Reservation();
            $reservation->setUser($user);
            $reservation->setStatus(ReservationStatus::Confirmed);
            $reservation->setReference($this->generateReference());

            foreach ($lines as $ticketTypeId => $quantity) {
                $ticketType = $ticketTypes[$ticketTypeId] ?? null;
                $event = $ticketType?->getEvent();

                // 2. Same visibility rule as the catalogue and the cart:
                //    published and not ended.
                if (
                    $ticketType === null
                    || $event === null
                    || $event->getStatus() !== EventStatus::Published
                    || $event->getEndAt() === null
                    || $event->getEndAt() < $now
                ) {
                    throw new CheckoutException('A ticket in your cart is no longer available. Please check your cart.');
                }

                // 3. Check the stock while we hold the lock.
                $left = $ticketType->getTicketsLeft();
                if ($left === 0) {
                    throw new CheckoutException(sprintf('"%s" tickets for "%s" are sold out.', $ticketType->getName(), $event->getTitle()));
                }
                if ($quantity > $left) {
                    throw new CheckoutException(sprintf('Only %d "%s" ticket(s) left for "%s".', $left, $ticketType->getName(), $event->getTitle()));
                }
                $ticketType->reserve($quantity);

                // 4. Copy the price from the database (never from the cart).
                $item = new ReservationItem();
                $item->setEvent($event);
                $item->setTicketType($ticketType);
                $item->setQuantity($quantity);
                $item->setUnitPrice((int) $ticketType->getPrice());
                $reservation->addItem($item);
            }

            $this->entityManager->persist($reservation);
            $this->entityManager->flush();
            // 5. COMMIT saves the reservation and the new "sold" values together
            //    and releases the locks.
            $connection->commit();
        } catch (\Throwable $e) {
            // Nothing is saved and the locks are released.
            $connection->rollBack();
            // The in-memory ticket types may hold "sold" values that were
            // never saved: reload them so nothing stale is reused later.
            foreach ($ticketTypes ?? [] as $ticketType) {
                if ($this->entityManager->isOpen() && $this->entityManager->contains($ticketType)) {
                    $this->entityManager->refresh($ticketType);
                }
            }

            throw $e;
        }

        return $reservation;
    }

    /**
     * EVT- + 6 characters from an alphabet without 0/O/1/I (32^6 ≈ 1 billion codes).
     */
    private function generateReference(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 6; ++$i) {
                $code .= self::REFERENCE_ALPHABET[random_int(0, \strlen(self::REFERENCE_ALPHABET) - 1)];
            }
            $reference = 'EVT-'.$code;
        } while ($this->reservationRepository->referenceExists($reference));

        return $reference;
    }
}