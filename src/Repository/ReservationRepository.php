<?php

namespace App\Repository;

use App\Entity\Reservation;
use App\Entity\User;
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
}