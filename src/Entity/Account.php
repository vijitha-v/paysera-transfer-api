<?php
declare(strict_types=1);

namespace App\Entity;

use App\Repository\AccountRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: AccountRepository::class)]
#[ORM\Table(name: 'accounts')]
class Account
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private string $id;

    #[ORM\Column(name: 'owner_name', type: 'string', length: 255)]
    private string $ownerName;

    /**
     * Balance in the smallest currency unit (e.g. cents for USD, paise for INR).
     * Stored as BIGINT but handled as string in PHP to avoid 32-bit int overflow.
     */
    #[ORM\Column(name: 'balance_minor', type: 'bigint', options: ['default' => 0])]
    private string $balanceMinor = '0';

    /** ISO 4217 currency code, e.g. "USD", "EUR", "INR". */
    #[ORM\Column(type: 'string', length: 3)]
    private string $currency;

    /**
     * Optimistic-locking version. Doctrine increments this on every UPDATE.
     * Defence-in-depth: even if the row lock fails for some reason, a version
     * mismatch will still prevent a lost update.
     */
    #[ORM\Version]
    #[ORM\Column(type: 'integer')]
    private int $version = 1;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $ownerName, string $currency, string $initialBalanceMinor = '0')
    {
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new \InvalidArgumentException(sprintf('Invalid ISO 4217 currency code "%s".', $currency));
        }
        if (!ctype_digit($initialBalanceMinor)) {
            throw new \InvalidArgumentException('Initial balance must be a non-negative integer string.');
        }

        $this->id = Uuid::v7()->toRfc4122();
        $this->ownerName = $ownerName;
        $this->currency = $currency;
        $this->balanceMinor = $initialBalanceMinor;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function id(): string
    {
        return $this->id;
    }

    public function ownerName(): string
    {
        return $this->ownerName;
    }

    public function balanceMinor(): string
    {
        return $this->balanceMinor;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Withdraw funds. Assumes the caller already holds a row-level lock on this
     * account (acquired via SELECT ... FOR UPDATE in the transfer service).
     *
     * @throws \DomainException on insufficient funds, currency mismatch, or non-positive amount
     */
    public function withdraw(string $amountMinor, string $currency): void
    {
        $this->assertCurrencyMatches($currency);
        $this->assertPositiveAmount($amountMinor);

        if (bccomp($this->balanceMinor, $amountMinor) < 0) {
            throw new \DomainException(sprintf(
                'Insufficient funds on account %s: available %s %s, requested %s %s.',
                $this->id, $this->balanceMinor, $this->currency, $amountMinor, $currency,
            ));
        }

        $this->balanceMinor = bcsub($this->balanceMinor, $amountMinor);
    }

    public function deposit(string $amountMinor, string $currency): void
    {
        $this->assertCurrencyMatches($currency);
        $this->assertPositiveAmount($amountMinor);

        $this->balanceMinor = bcadd($this->balanceMinor, $amountMinor);
    }

    private function assertCurrencyMatches(string $currency): void
    {
        if ($currency !== $this->currency) {
            throw new \DomainException(sprintf(
                'Currency mismatch on account %s: account is %s, operation is %s.',
                $this->id, $this->currency, $currency,
            ));
        }
    }

    private function assertPositiveAmount(string $amountMinor): void
    {
        if (!ctype_digit($amountMinor) || bccomp($amountMinor, '0') <= 0) {
            throw new \DomainException('Amount must be a positive integer.');
        }
    }
}