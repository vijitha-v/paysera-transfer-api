<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Account;
use App\Entity\Transfer;
use App\Exception\AccountNotFoundException;
use App\Service\TransferService;
use App\Tests\DatabaseTestCase;

final class TransferServiceTest extends DatabaseTestCase
{
    private TransferService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = static::getContainer()->get(TransferService::class);
    }

    public function testTransferMovesMoneyBetweenAccounts(): void
    {
        $alice = $this->createAccount('Alice', 'USD', '10000');
        $bob = $this->createAccount('Bob', 'USD', '5000');

        $transfer = $this->service->transfer(
            $alice->id(),
            $bob->id(),
            '3000',
            'USD',
            'test-happy-path',
        );

        $this->assertInstanceOf(Transfer::class, $transfer);
        $this->assertSame('completed', $transfer->status()->value);
        $this->assertSame('3000', $transfer->amountMinor());

        // Re-fetch from DB to verify changes were actually persisted, not just in memory
        $this->em->clear();
        $aliceAfter = $this->em->find(Account::class, $alice->id());
        $bobAfter = $this->em->find(Account::class, $bob->id());

        $this->assertSame('7000', $aliceAfter->balanceMinor());
        $this->assertSame('8000', $bobAfter->balanceMinor());
    }

    public function testIdempotencyReplayReturnsSameTransferAndDoesNotMoveMoneyTwice(): void
    {
        $alice = $this->createAccount('Alice', 'USD', '10000');
        $bob = $this->createAccount('Bob', 'USD', '0');

        $first = $this->service->transfer($alice->id(), $bob->id(), '1000', 'USD', 'replay-key');
        $second = $this->service->transfer($alice->id(), $bob->id(), '1000', 'USD', 'replay-key');

        $this->assertSame(
            $first->id(),
            $second->id(),
            'Idempotent replay must return the same transfer id',
        );

        $this->em->clear();
        $aliceAfter = $this->em->find(Account::class, $alice->id());
        $bobAfter = $this->em->find(Account::class, $bob->id());

        $this->assertSame('9000', $aliceAfter->balanceMinor(), 'Money must move only once');
        $this->assertSame('1000', $bobAfter->balanceMinor());
    }

    public function testInsufficientFundsThrowsAndRollsBack(): void
    {
        $alice = $this->createAccount('Alice', 'USD', '100');
        $bob = $this->createAccount('Bob', 'USD', '0');

        $aliceId = $alice->id();
        $bobId = $bob->id();

        try {
            $this->service->transfer($aliceId, $bobId, '99999', 'USD', 'too-much');
            $this->fail('Expected DomainException was not thrown.');
        } catch (\DomainException $e) {
            $this->assertMatchesRegularExpression('/[Ii]nsufficient funds/', $e->getMessage());
        }

        // Even though the exception bubbled up, balances must be unchanged (atomicity).
        $this->em->clear();
        $aliceAfter = $this->em->find(Account::class, $aliceId);
        $bobAfter = $this->em->find(Account::class, $bobId);
        $this->assertSame('100', $aliceAfter->balanceMinor(), 'Source balance must be preserved after rollback');
        $this->assertSame('0', $bobAfter->balanceMinor(), 'Destination balance must be preserved after rollback');
    }

    public function testUnknownSourceAccountThrowsAccountNotFound(): void
    {
        $bob = $this->createAccount('Bob', 'USD', '100');

        $this->expectException(AccountNotFoundException::class);

        $this->service->transfer(
            '00000000-0000-7000-8000-000000000000',
            $bob->id(),
            '10',
            'USD',
            'unknown-src',
        );
    }

    public function testCurrencyMismatchIsRejected(): void
    {
        $alice = $this->createAccount('Alice', 'USD', '10000');
        $euroBob = $this->createAccount('Euro Bob', 'EUR', '0');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageMatches('/[Cc]urrency mismatch/');

        $this->service->transfer($alice->id(), $euroBob->id(), '100', 'USD', 'cur-mismatch');
    }

    public function testCannotTransferToSameAccount(): void
    {
        $alice = $this->createAccount('Alice', 'USD', '10000');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageMatches('/[Ss]ource and destination/');

        $this->service->transfer($alice->id(), $alice->id(), '100', 'USD', 'self-transfer');
    }
}