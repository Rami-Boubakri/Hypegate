<?php

namespace App\Repository;

use App\Entity\Reservation;
use App\Entity\User;
use App\Enum\ReservationStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Reservation>
 */
class ReservationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Reservation::class);
    }

    /**
     * Reservations of ONE user, newest first, with items and events in the
     * same query. The user is always part of the WHERE clause, so this can
     * never return somebody else's booking.
     *
     * @return list<Reservation>
     */
    public function findForUser(User $user): array
    {
        return $this->createQueryBuilder('r')
            ->leftJoin('r.items', 'i')->addSelect('i')
            ->leftJoin('i.event', 'e')->addSelect('e')
            ->leftJoin('i.ticketType', 't')->addSelect('t')
            ->andWhere('r.user = :user')
            ->setParameter('user', $user)
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findOneByReferenceWithItems(string $reference): ?Reservation
    {
        return $this->createQueryBuilder('r')
            ->leftJoin('r.items', 'i')->addSelect('i')
            ->leftJoin('i.event', 'e')->addSelect('e')
            ->leftJoin('i.ticketType', 't')->addSelect('t')
            ->leftJoin('e.venue', 'v')->addSelect('v')
            ->andWhere('r.reference = :reference')
            ->setParameter('reference', $reference)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function referenceExists(string $reference): bool
    {
        return $this->count(['reference' => $reference]) > 0;
    }

    /**
     * @return list<array{day: string, revenue: int}>
     */
    public function findDailyConfirmedRevenue(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT DATE(created_at) AS day, SUM(total_amount) AS revenue
             FROM reservation
             WHERE status = :status
             GROUP BY DATE(created_at)
             ORDER BY day ASC',
            ['status' => ReservationStatus::Confirmed->value],
        );

        $revenueByDay = [];

        foreach ($rows as $row) {
            $revenueByDay[] = [
                'day' => $row['day'],
                'revenue' => (int) $row['revenue'],
            ];
        }

        return $revenueByDay;
    }

    /**
     * @return list<array{title: string, ticketsSold: int, venueCapacity: int}>
     */
    public function findConfirmedTicketSalesByEvent(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT e.title, SUM(i.quantity) AS tickets_sold, v.capacity AS venue_capacity
             FROM reservation_item i
             JOIN reservation r ON r.id = i.reservation_id
             JOIN event e ON e.id = i.event_id
             JOIN venue v ON v.id = e.venue_id
             WHERE r.status = :status
             GROUP BY e.id, e.title, v.capacity
             ORDER BY tickets_sold DESC, e.id ASC',
            ['status' => ReservationStatus::Confirmed->value],
        );

        $salesByEvent = [];

        foreach ($rows as $row) {
            $salesByEvent[] = [
                'title' => $row['title'],
                'ticketsSold' => (int) $row['tickets_sold'],
                'venueCapacity' => (int) $row['venue_capacity'],
            ];
        }

        return $salesByEvent;
    }
}