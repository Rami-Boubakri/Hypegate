<?php

namespace App\Service;

use App\Entity\Reservation;
use App\Entity\ReservationItem;
use App\Entity\User;
use App\Enum\ReservationStatus;
use App\Exception\CheckoutException;
use App\Repository\EventRepository;
use App\Repository\ReservationItemRepository;
use App\Repository\ReservationRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Turns a cart into a confirmed Reservation.
 *
 * Anti-tampering: only event ids and quantities come from the cart. Prices,
 * status, dates and capacity are all read from the database here.
 * No overselling: everything happens in one transaction with the events
 * locked (SELECT ... FOR UPDATE) while seats are counted.
 */
class CheckoutService
{
    private const string REFERENCE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly EventRepository $eventRepository,
        private readonly ReservationItemRepository $itemRepository,
        private readonly ReservationRepository $reservationRepository,
    ) {
    }

    /**
     * @param array<int, int> $lines eventId => quantity (from CartService::getQuantities())
     *
     * @throws CheckoutException when the cart is empty, an event is no longer
     *                           available, or there are not enough seats left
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
            // 1. Lock the events (first statement of the transaction).
            $events = $this->eventRepository->findPublishedUpcomingByIdsForUpdate(array_keys($lines));

            $reservation = new Reservation();
            $reservation->setUser($user);
            $reservation->setStatus(ReservationStatus::Confirmed);
            $reservation->setReference($this->generateReference());

            foreach ($lines as $eventId => $quantity) {
                $event = $events[$eventId] ?? null;
                if (!$event) {
                    throw new CheckoutException('An event in your cart is no longer available. Please check your cart.');
                }

                // 2. Count seats while we hold the lock.
                $sold = $this->itemRepository->countConfirmedTickets($event);
                $left = (int) $event->getVenue()->getCapacity() - $sold;
                if ($quantity > $left) {
                    throw new CheckoutException(sprintf('Only %d ticket(s) left for "%s".', max(0, $left), $event->getTitle()));
                }

                // 3. Copy the price from the database (never from the cart).
                $item = new ReservationItem();
                $item->setEvent($event);
                $item->setQuantity($quantity);
                $item->setUnitPrice((int) $event->getPrice());
                $reservation->addItem($item);
            }

            $this->entityManager->persist($reservation);
            $this->entityManager->flush();
            // 4. COMMIT releases the locks.
            $connection->commit();
        } catch (\Throwable $e) {
            // Nothing is saved and the locks are released.
            $connection->rollBack();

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