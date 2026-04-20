<?php
declare(strict_types=1);

namespace App\Repository;

use App\Entity\Account;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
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
     * We load accounts one-by-one rather than with a single IN() query because
     * Doctrine's parameter type conversion for arrays of UUIDs is inconsistent
     * across versions. Two single-row locks produce identical deadlock-safety
     * guarantees as long as we acquire them in a deterministic (sorted) order.
     *
     * @param list<string> $ids
     * @return array<string, Account> keyed by account id (string form)
     */
    public function findForUpdate(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $sorted = array_values(array_unique($ids));
        sort($sorted, SORT_STRING);

        $em = $this->getEntityManager();
        $result = [];

        foreach ($sorted as $id) {
            $account = $em->find(
                Account::class,
                $id,
                LockMode::PESSIMISTIC_WRITE,
            );

            if ($account !== null) {
                $result[$account->id()] = $account;
            }
        }

        return $result;
    }
}