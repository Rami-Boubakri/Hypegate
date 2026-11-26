<?php

namespace App\Service;

use App\Entity\Reservation;
use App\Entity\TicketType;
use App\Enum\ReservationStatus;
use App\Exception\CheckoutException;
use App\Repository\TicketTypeRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Status changes of an existing reservation that move ticket stock
 * (TicketType::$sold): cancelling gives tickets back, confirming a pending
 * reservation takes them.
 *
 * Each change runs in one transaction with the ticket type rows locked
 * (SELECT ... FOR UPDATE, same lock as CheckoutService), so a cancellation
 * and a checkout of the same ticket type can never overwrite each other's
 * "sold" value.
 */
class TicketStockService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TicketTypeRepository $ticketTypeRepository,
    ) {
    }

    /**
     * Confirmed -> Cancelled and "sold" goes down for each booked ticket type.
     *
     * @throws \LogicException if the reservation is not confirmed
     */
    public function cancel(Reservation $reservation): void
    {
        $this->inLockedTransaction($reservation, static function () use ($reservation): void {
            // Reservation::cancel() releases the tickets of each item.
            $reservation->cancel();
        });
    }

    /**
     * Pending -> Confirmed (admin only) and "sold" goes up for each booked
     * ticket type.
     *
     * @throws CheckoutException if an item has no ticket type (booked before
     *                           ticket types existed) or not enough tickets are left
     */
    public function confirm(Reservation $reservation): void
    {
        $this->inLockedTransaction($reservation, function (array $ticketTypes) use ($reservation): void {
            $problem = $this->findStockProblem($reservation, $ticketTypes);
            if ($problem !== null) {
                throw new CheckoutException($problem);
            }

            foreach ($reservation->getItems() as $item) {
                $item->getTicketType()?->reserve($item->getQuantity());
            }
            $reservation->setStatus(ReservationStatus::Confirmed);
        });
    }

    /**
     * Returns a message explaining why the reservation cannot be confirmed,
     * or null if every ticket type has enough tickets left.
     *
     * @param array<int, TicketType>|null $ticketTypes ticket types indexed by id, fresh from the
     *                                            database; null = use the items' own ticket types
     */
    public function findStockProblem(Reservation $reservation, ?array $ticketTypes = null): ?string
    {
        if ($ticketTypes === null) {
            $ticketTypes = [];
            foreach ($reservation->getItems() as $item) {
                if ($item->getTicketType()?->getId() !== null) {
                    $ticketTypes[(int) $item->getTicketType()->getId()] = $item->getTicketType();
                }
            }
        }

        $needed = [];
        foreach ($reservation->getItems() as $item) {
            $ticketType = $item->getTicketType();
            if ($ticketType === null) {
                return sprintf(
                    'An item for "%s" was booked before ticket types existed, so this reservation cannot be confirmed.',
                    $item->getEvent()?->getTitle(),
                );
            }
            $id = (int) $ticketType->getId();
            $needed[$id] = ($needed[$id] ?? 0) + $item->getQuantity();
        }

        foreach ($needed as $id => $quantity) {
            $ticketType = $ticketTypes[$id] ?? null;
            if ($ticketType === null) {
                return 'A ticket type of this reservation no longer exists.';
            }
            if ($quantity > $ticketType->getTicketsLeft()) {
                return sprintf(
                    'Not enough "%s" tickets left for "%s" (%d remaining).',
                    $ticketType->getName(),
                    $ticketType->getEvent()?->getTitle(),
                    $ticketType->getTicketsLeft(),
                );
            }
        }

        return null;
    }

    /**
     * @param callable(array<int, TicketType>): void $change
     */
    private function inLockedTransaction(Reservation $reservation, callable $change): void
    {
        $ids = [];
        foreach ($reservation->getItems() as $item) {
            if ($item->getTicketType()?->getId() !== null) {
                $ids[] = (int) $item->getTicketType()->getId();
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            // Lock and reload the ticket types: "sold" is now the real,
            // current value and nobody else can change it until COMMIT.
            $ticketTypes = $this->ticketTypeRepository->findByIdsForUpdate($ids);
            $change($ticketTypes);
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }
    }
}