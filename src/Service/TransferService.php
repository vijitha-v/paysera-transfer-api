<?php
declare(strict_types=1);

namespace App\Service;

use App\Entity\Account;
use App\Entity\Transfer;
use App\Repository\AccountRepository;
use App\Repository\TransferRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Orchestrates a single money transfer between two accounts.
 *
 * Guarantees (in this order of importance):
 *   1. ATOMICITY        — a transfer either fully applies to both accounts
 *                         or doesn't apply at all. A DB transaction + row
 *                         locks deliver this.
 *   2. NO NEGATIVE BALANCE — Account::withdraw() raises InsufficientFunds
 *                            before any balance mutation. The transaction is
 *                            rolled back on exception.
 *   3. NO DEADLOCKS     — AccountRepository::findForUpdate sorts IDs before
 *                         issuing SELECT ... FOR UPDATE, so concurrent A→B
 *                         and B→A always acquire locks in the same order.
 *   4. IDEMPOTENCY      — each transfer carries a client-supplied
 *                         Idempotency-Key. A UNIQUE constraint on that
 *                         column makes duplicate INSERTs fail; we catch the
 *                         exception and return the original transfer instead
 *                         of processing twice.
 */
final class TransferService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccountRepository $accounts,
        private readonly TransferRepository $transfers,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws \App\Exception\AccountNotFoundException
     * @throws \DomainException on insufficient funds, currency mismatch, self-transfer
     */
    public function transfer(
        string $sourceAccountId,
        string $destinationAccountId,
        string $amountMinor,
        string $currency,
        string $idempotencyKey,
    ): Transfer {
        // FAST PATH: if this idempotency key was already processed, return the
        // existing transfer without locking anything. Safe because the
        // transfers row is written after a successful commit; finding a row
        // here means the original transfer fully succeeded.
        $existing = $this->transfers->findByIdempotencyKey($idempotencyKey);
        if ($existing !== null) {
            $this->logger->info('Idempotency replay: returning existing transfer.', [
                'idempotency_key' => $idempotencyKey,
                'transfer_id' => $existing->id(),
            ]);

            return $existing;
        }

        $this->em->beginTransaction();

        try {
            // Lock both accounts in deterministic (sorted) order to prevent
            // deadlocks between opposing transfers. findForUpdate acquires
            // PESSIMISTIC_WRITE locks (SELECT ... FOR UPDATE).
            $accounts = $this->accounts->findForUpdate([$sourceAccountId, $destinationAccountId]);

            $source = $accounts[$sourceAccountId] ?? null;
            $destination = $accounts[$destinationAccountId] ?? null;

            if ($source === null) {
                throw new \App\Exception\AccountNotFoundException($sourceAccountId);
            }
            if ($destination === null) {
                throw new \App\Exception\AccountNotFoundException($destinationAccountId);
            }

            // Domain rules — each throws a DomainException that we catch-all below.
            $source->withdraw($amountMinor, $currency);
            $destination->deposit($amountMinor, $currency);

            $transfer = new Transfer(
                $sourceAccountId,
                $destinationAccountId,
                $amountMinor,
                $currency,
                $idempotencyKey,
            );
            $transfer->markCompleted();
            $this->transfers->save($transfer);

            $this->em->flush();
            $this->em->commit();

            $this->logger->info('Transfer completed.', [
                'transfer_id' => $transfer->id(),
                'source' => $sourceAccountId,
                'destination' => $destinationAccountId,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
            ]);

            return $transfer;
        } catch (UniqueConstraintViolationException $e) {
            // Two concurrent requests with the same idempotency key reached
            // the INSERT stage simultaneously. One wins, we lose — the winner's
            // transfer is now committed, so we just return it.
            $this->em->rollback();

            $existing = $this->transfers->findByIdempotencyKey($idempotencyKey);
            if ($existing !== null) {
                $this->logger->info('Idempotency race resolved by unique constraint.', [
                    'idempotency_key' => $idempotencyKey,
                    'transfer_id' => $existing->id(),
                ]);

                return $existing;
            }

            // Extremely unlikely: constraint fired but row isn't there. Re-throw.
            throw $e;
        } catch (\Throwable $e) {
            if ($this->em->getConnection()->isTransactionActive()) {
                $this->em->rollback();
            }

            $this->logger->warning('Transfer failed.', [
                'idempotency_key' => $idempotencyKey,
                'source' => $sourceAccountId,
                'destination' => $destinationAccountId,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}