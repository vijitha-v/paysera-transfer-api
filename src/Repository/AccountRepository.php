<?php
declare(strict_types=1);

namespace App\Repository;

use App\Entity\Account;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Account>
 */
class AccountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Account::class);
    }

    public function save(Account $account, bool $flush = false): void
    {
        $this->getEntityManager()->persist($account);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Lock and load multiple accounts in deterministic order to prevent deadlocks.
     *
     * Sorting IDs before issuing the locking SELECT means that whether a transfer
     * is A→B or B→A, both acquire locks in the same order. This eliminates the
     * classic cycle-of-waits deadlock between concurrent opposite transfers.
     *
     * @param list<string> $ids
     * @return array<string, Account> keyed by account id
     */
    public function findForUpdate(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $sorted = array_values(array_unique($ids));
        sort($sorted, SORT_STRING);

        $accounts = $this->createQueryBuilder('a')
            ->where('a.id IN (:ids)')
            ->orderBy('a.id', 'ASC')
            ->setParameter('ids', $sorted)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();

        $result = [];
        foreach ($accounts as $account) {
            $result[$account->id()] = $account;
        }

        return $result;
    }
}