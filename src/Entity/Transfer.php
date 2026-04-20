<?php
declare(strict_types=1);

namespace App\Entity;

use App\Enum\TransferStatus;
use App\Repository\TransferRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: TransferRepository::class)]
#[ORM\Table(name: 'transfers')]
#[ORM\Index(name: 'idx_transfers_source', columns: ['source_account_id'])]
#[ORM\Index(name: 'idx_transfers_destination', columns: ['destination_account_id'])]
#[ORM\Index(name: 'idx_transfers_created_at', columns: ['created_at'])]
#[ORM\UniqueConstraint(name: 'uniq_transfers_idempotency_key', columns: ['idempotency_key'])]
class Transfer
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private string $id;

    #[ORM\Column(name: 'source_account_id', type: 'uuid')]
    private string $sourceAccountId;

    #[ORM\Column(name: 'destination_account_id', type: 'uuid')]
    private string $destinationAccountId;

    #[ORM\Column(name: 'amount_minor', type: 'bigint')]
    private string $amountMinor;

    #[ORM\Column(type: 'string', length: 3)]
    private string $currency;

    #[ORM\Column(type: 'string', length: 16, enumType: TransferStatus::class)]
    private TransferStatus $status;

    /**
     * Client-supplied key used to safely retry requests. The UNIQUE constraint
     * on this column is the whole idempotency mechanism: a duplicate INSERT
     * fails, we catch the exception, and return the original transfer.
     */
    #[ORM\Column(name: 'idempotency_key', type: 'string', length: 255)]
    private string $idempotencyKey;

    #[ORM\Column(name: 'failure_reason', type: 'string', length: 255, nullable: true)]
    private ?string $failureReason = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'completed_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $completedAt = null;

    public function __construct(
        string $sourceAccountId,
        string $destinationAccountId,
        string $amountMinor,
        string $currency,
        string $idempotencyKey,
    ) {
        if ($sourceAccountId === $destinationAccountId) {
            throw new \DomainException('Source and destination accounts must differ.');
        }
        if (!ctype_digit($amountMinor) || bccomp($amountMinor, '0') <= 0) {
            throw new \DomainException('Transfer amount must be a positive integer.');
        }
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new \InvalidArgumentException(sprintf('Invalid ISO 4217 currency "%s".', $currency));
        }
        if ($idempotencyKey === '') {
            throw new \InvalidArgumentException('Idempotency key must not be empty.');
        }

        $this->id = Uuid::v7()->toRfc4122();
        $this->sourceAccountId = $sourceAccountId;
        $this->destinationAccountId = $destinationAccountId;
        $this->amountMinor = $amountMinor;
        $this->currency = $currency;
        $this->idempotencyKey = $idempotencyKey;
        $this->status = TransferStatus::Pending;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function markCompleted(): void
    {
        if ($this->status !== TransferStatus::Pending) {
            throw new \DomainException(sprintf(
                'Cannot complete transfer in state "%s".', $this->status->value,
            ));
        }
        $this->status = TransferStatus::Completed;
        $this->completedAt = new \DateTimeImmutable();
    }

    public function markFailed(string $reason): void
    {
        if ($this->status !== TransferStatus::Pending) {
            throw new \DomainException(sprintf(
                'Cannot fail transfer in state "%s".', $this->status->value,
            ));
        }
        $this->status = TransferStatus::Failed;
        $this->failureReason = $reason;
        $this->completedAt = new \DateTimeImmutable();
    }

    public function id(): string { return $this->id; }
    public function sourceAccountId(): string { return $this->sourceAccountId; }
    public function destinationAccountId(): string { return $this->destinationAccountId; }
    public function amountMinor(): string { return $this->amountMinor; }
    public function currency(): string { return $this->currency; }
    public function status(): TransferStatus { return $this->status; }
    public function idempotencyKey(): string { return $this->idempotencyKey; }
    public function failureReason(): ?string { return $this->failureReason; }
    public function createdAt(): \DateTimeImmutable { return $this->createdAt; }
    public function completedAt(): ?\DateTimeImmutable { return $this->completedAt; }
}