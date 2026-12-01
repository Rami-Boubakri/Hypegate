<?php

namespace App\Repository;

use App\Entity\TicketType;
use App\Enum\EventStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TicketType>
 */
class TicketTypeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TicketType::class);
    }

    /**
     * One ticket type that can be put in the cart: its event is published
     * and has not ended (same rule as the public catalogue).
     */
    public function findBookableById(int $id): ?TicketType
    {
        return $this->createBookableQueryBuilder()
            ->andWhere('t.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * All cart ticket types in one query (no N+1), with their event, venue
     * and category. Unknown ids, or ticket types whose event is draft,
     * cancelled or over, are simply not returned.
     *
     * @param list<int> $ids
     *
     * @return array<int, TicketType> indexed by ticket type id
     */
    public function findBookableByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->createBookableQueryBuilder('t.id')
            ->andWhere('t.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * Checkout and cancellation only: loads ticket types with
     * SELECT ... FOR UPDATE.
     *
     * Must be called inside a transaction. MySQL then locks these rows until
     * COMMIT/ROLLBACK, so two buyers of the same ticket type run one after
     * the other and cannot both take the last tickets. Rows are locked in id
     * order (ORDER BY t.id) so two transactions never wait on each other in
     * a loop (deadlock). The event is NOT joined, so event rows are not
     * locked. HINT_REFRESH re-reads quantity, sold and price from the
     * database even if Doctrine already had the ticket type in memory.
     *
     * @param list<int> $ids
     *
     * @return array<int, TicketType> indexed by ticket type id
     */
    public function findByIdsForUpdate(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->createQueryBuilder('t', 't.id')
            ->andWhere('t.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('t.id', 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    private function createBookableQueryBuilder(?string $indexBy = null): QueryBuilder
    {
        return $this->createQueryBuilder('t', $indexBy)
            ->innerJoin('t.event', 'e')->addSelect('e')
            ->innerJoin('e.venue', 'v')->addSelect('v')
            ->innerJoin('e.category', 'c')->addSelect('c')
            ->andWhere('e.status = :status')
            ->andWhere('e.endAt >= :now')
            ->setParameter('status', EventStatus::Published)
            ->setParameter('now', new \DateTimeImmutable());
    }
}