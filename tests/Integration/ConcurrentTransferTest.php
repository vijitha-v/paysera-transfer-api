<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Account;
use App\Service\TransferService;
use App\Tests\DatabaseTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Concurrency smoke test — spawns multiple PHP processes that all transfer
 * between the same two accounts simultaneously and verifies money is conserved.
 *
 * This test requires pcntl (present in our Docker image). If running on
 * Windows/Mac hosts without pcntl, the test is skipped.
 *
 * WHY THIS TEST MATTERS:
 *   - Proves the sorted-lock-order strategy in AccountRepository::findForUpdate
 *     actually prevents deadlocks between opposing transfers (A→B and B→A).
 *   - Proves the pessimistic `SELECT ... FOR UPDATE` lock prevents lost updates.
 *   - Proves the transfer is atomic: no partial state visible.
 *
 * The invariant we assert: sum(balances) before == sum(balances) after.
 * If even one transfer half-applied (debit without credit), this fails.
 */
final class ConcurrentTransferTest extends DatabaseTestCase
{
    private const WORKERS = 8;
    private const TRANSFERS_PER_WORKER = 15;
    private const AMOUNT_MINOR = '10';
    private const INITIAL_BALANCE_MINOR = '100000'; // $1000, plenty of room for movement

    protected function setUp(): void
    {
        if (!extension_loaded('pcntl')) {
            $this->markTestSkipped('pcntl extension required for concurrency test.');
        }

        parent::setUp();
    }

    public function testMoneyIsConservedAcrossConcurrentTransfers(): void
    {
        // Two accounts that will shuffle money between each other.
        $alice = $this->createAccount('Alice', 'USD', self::INITIAL_BALANCE_MINOR);
        $bob = $this->createAccount('Bob', 'USD', self::INITIAL_BALANCE_MINOR);

        $aliceId = $alice->id();
        $bobId = $bob->id();

        $initialTotal = bcadd($alice->balanceMinor(), $bob->balanceMinor());

        // Close the parent's DB connection — forked children must open their own.
        $this->em->getConnection()->close();
        $this->em->close();

        $childPids = [];
        for ($w = 0; $w < self::WORKERS; $w++) {
            $pid = pcntl_fork();

            if ($pid === -1) {
                $this->fail('Failed to fork worker process '.$w);
            }

            if ($pid === 0) {
                // --- Child process ---
                // Each worker alternates direction: even workers do A→B, odd do B→A.
                // Running both directions simultaneously is what stresses the
                // deadlock-prevention (sorted lock order). If the order were wrong,
                // half the workers would deadlock.
                $direction = ($w % 2 === 0);
                $this->runWorker($w, $aliceId, $bobId, $direction);
                exit(0);
            }

            $childPids[] = $pid;
        }

        // --- Parent: wait for every worker to finish ---
        $failures = 0;
        foreach ($childPids as $pid) {
            pcntl_waitpid($pid, $status);
            if (pcntl_wexitstatus($status) !== 0) {
                $failures++;
            }
        }

        // Reboot the kernel so we have a fresh DB connection in the parent.
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $aliceAfter = $em->find(Account::class, $aliceId);
        $bobAfter = $em->find(Account::class, $bobId);

        $this->assertNotNull($aliceAfter);
        $this->assertNotNull($bobAfter);

        $finalTotal = bcadd($aliceAfter->balanceMinor(), $bobAfter->balanceMinor());

        $this->assertSame(
            $initialTotal,
            $finalTotal,
            sprintf(
                'MONEY CONSERVATION VIOLATED. Initial total=%s, final total=%s. '
                .'This means at least one transfer half-applied (race condition).',
                $initialTotal, $finalTotal,
            ),
        );

        $this->assertSame(0, $failures, sprintf('%d worker(s) exited with failure.', $failures));

        // Sanity: neither balance went negative.
        $this->assertGreaterThanOrEqual(
            0,
            (int) $aliceAfter->balanceMinor(),
            'Alice went negative — insufficient-funds check failed under concurrency.',
        );
        $this->assertGreaterThanOrEqual(
            0,
            (int) $bobAfter->balanceMinor(),
            'Bob went negative — insufficient-funds check failed under concurrency.',
        );
    }

    /**
     * Runs inside a forked worker process. Must open its own kernel + DB connection.
     */
    private function runWorker(int $workerId, string $aliceId, string $bobId, bool $aliceToBob): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();

        $service = static::getContainer()->get(TransferService::class);

        $src = $aliceToBob ? $aliceId : $bobId;
        $dst = $aliceToBob ? $bobId : $aliceId;

        for ($i = 0; $i < self::TRANSFERS_PER_WORKER; $i++) {
            $key = sprintf('concurrent-w%d-i%d-%d', $workerId, $i, random_int(1, PHP_INT_MAX));
            try {
                $service->transfer($src, $dst, self::AMOUNT_MINOR, 'USD', $key);
            } catch (\DomainException $e) {
                // Insufficient funds is acceptable under contention; skip and continue.
                // The test only asserts conservation, not that every transfer succeeded.
                continue;
            }
        }
    }
}