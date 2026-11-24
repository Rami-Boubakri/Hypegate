<?php

namespace App\Repository;

use App\Entity\Event;
use App\Entity\ReservationItem;
use App\Enum\ReservationStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ReservationItem>
 */
class ReservationItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ReservationItem::class);
    }

    /**
     * Tickets already sold for an event: sum of quantities of items whose
     * reservation is confirmed. Cancelled reservations free their seats.
     */
    public function countConfirmedTickets(Event $event): int
    {
        return (int) $this->createQueryBuilder('i')
            ->select('COALESCE(SUM(i.quantity), 0)')
            ->innerJoin('i.reservation', 'r')
            ->andWhere('i.event = :event')
            ->andWhere('r.status = :status')
            ->setParameter('event', $event)
            ->setParameter('status', ReservationStatus::Confirmed)
            ->getQuery()
            ->getSingleScalarResult();
    }
}