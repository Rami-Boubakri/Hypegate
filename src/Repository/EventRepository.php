<?php

namespace App\Repository;

use App\Dto\EventSearch;
use App\Entity\Event;
use App\Enum\EventStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Event>
 */
class EventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Event::class);
    }

    /**
     * Published events that have not yet ended, filtered and paginated.
     *
     * All user input is bound with setParameter() (never concatenated into DQL)
     * so this query is safe against SQL injection. LIKE wildcards in q are
     * escaped with addcslashes() so % and _ are treated as literal characters.
     *
     * @return Paginator<Event>
     */
    public function findPublishedBySearch(EventSearch $search, int $page, int $limit = 9): Paginator
    {
        $qb = $this->createQueryBuilder('e')
            ->innerJoin('e.category', 'c')->addSelect('c')
            ->innerJoin('e.venue', 'v')->addSelect('v')
            ->andWhere('e.status = :status')
            ->setParameter('status', EventStatus::Published)
            ->andWhere('e.endAt >= :now')
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('e.startAt', 'ASC')
            ->addOrderBy('e.id', 'ASC');

        $q = $search->getQ();
        if ($q !== null && $q !== '') {
            $escaped = addcslashes($q, '%_\\');
            $qb->andWhere('(LOWER(e.title) LIKE LOWER(:q) OR LOWER(e.description) LIKE LOWER(:q))')
                ->setParameter('q', '%'.$escaped.'%');
        }

        if ($search->getCategory()) {
            $qb->andWhere('c.slug = :categorySlug')
                ->setParameter('categorySlug', $search->getCategory());
        }

        if ($search->getCity()) {
            $qb->andWhere('v.city = :city')
                ->setParameter('city', $search->getCity());
        }

        if ($search->getFrom() instanceof \DateTimeImmutable) {
            $qb->andWhere('e.startAt >= :from')
                ->setParameter('from', $search->getFrom()->setTime(0, 0, 0));
        }

        if ($search->getTo() instanceof \DateTimeImmutable) {
            $qb->andWhere('e.startAt <= :to')
                ->setParameter('to', $search->getTo()->setTime(23, 59, 59));
        }

        $page = max(1, $page);
        $qb->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit);

        return new Paginator($qb->getQuery(), false);
    }

    public function findPublishedBySlug(string $slug): ?Event
    {
        return $this->createQueryBuilder('e')
            ->innerJoin('e.category', 'c')->addSelect('c')
            ->innerJoin('e.venue', 'v')->addSelect('v')
            ->andWhere('e.slug = :slug')
            ->andWhere('e.status = :status')
            ->setParameter('slug', $slug)
            ->setParameter('status', EventStatus::Published)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * One event that can be put in the cart: published and not yet ended.
     * Same visibility rule as the public catalogue list.
     */
    public function findPublishedUpcomingById(int $id): ?Event
    {
        return $this->createQueryBuilder('e')
            ->andWhere('e.id = :id')
            ->andWhere('e.status = :status')
            ->andWhere('e.endAt >= :now')
            ->setParameter('id', $id)
            ->setParameter('status', EventStatus::Published)
            ->setParameter('now', new \DateTimeImmutable())
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * All cart events in a single query (no N+1), with category and venue.
     * Ids that are unknown, unpublished or past are simply not returned.
     *
     * @param list<int> $ids
     *
     * @return array<int, Event> indexed by event id
     */
    public function findPublishedUpcomingByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->createQueryBuilder('e', 'e.id')
            ->innerJoin('e.category', 'c')->addSelect('c')
            ->innerJoin('e.venue', 'v')->addSelect('v')
            ->andWhere('e.id IN (:ids)')
            ->andWhere('e.status = :status')
            ->andWhere('e.endAt >= :now')
            ->setParameter('ids', $ids)
            ->setParameter('status', EventStatus::Published)
            ->setParameter('now', new \DateTimeImmutable())
            ->getQuery()
            ->getResult();
    }

    /**
     * Checkout only: loads the cart events with SELECT ... FOR UPDATE.
     *
     * Must be called inside a transaction. MySQL then locks these event rows
     * until COMMIT/ROLLBACK, so two checkouts for the same event run one
     * after the other and cannot both take the last seats. Rows are locked
     * in id order (ORDER BY e.id) so two carts never wait on each other in a
     * loop (deadlock). HINT_REFRESH re-reads status and price from the DB
     * even if Doctrine already had the event in memory.
     *
     * @param list<int> $ids
     *
     * @return array<int, Event> indexed by event id
     */
    public function findPublishedUpcomingByIdsForUpdate(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->createQueryBuilder('e', 'e.id')
            ->andWhere('e.id IN (:ids)')
            ->andWhere('e.status = :status')
            ->andWhere('e.endAt >= :now')
            ->setParameter('ids', $ids)
            ->setParameter('status', EventStatus::Published)
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('e.id', 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }
}