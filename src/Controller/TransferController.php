<?php
declare(strict_types=1);

namespace App\Controller;

use App\Dto\CreateTransferRequest;
use App\Entity\Transfer;
use App\Exception\AccountNotFoundException;
use App\Service\TransferService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/transfers', name: 'api_transfers_')]
final class TransferController extends AbstractController
{
    public function __construct(
        private readonly TransferService $transferService,
    ) {
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(
        #[MapRequestPayload] CreateTransferRequest $dto,
        Request $request,
    ): JsonResponse {
        // Idempotency-Key is a HEADER, not a body field — that's Stripe/PayPal convention.
        $idempotencyKey = $request->headers->get('Idempotency-Key');

        if ($idempotencyKey === null || $idempotencyKey === '') {
            return new JsonResponse(
                ['error' => 'Idempotency-Key header is required.'],
                Response::HTTP_BAD_REQUEST,
            );
        }

        try {
            $transfer = $this->transferService->transfer(
                $dto->sourceAccountId,
                $dto->destinationAccountId,
                $dto->amountMinor,
                $dto->currency,
                $idempotencyKey,
            );
        } catch (AccountNotFoundException $e) {
            return new JsonResponse(
                ['error' => 'Account not found.', 'account_id' => $e->accountId],
                Response::HTTP_NOT_FOUND,
            );
        } catch (\DomainException $e) {
            // Covers insufficient funds, currency mismatch, self-transfer, etc.
            return new JsonResponse(
                ['error' => $e->getMessage()],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        return new JsonResponse(
            $this->serialize($transfer),
            Response::HTTP_CREATED,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(Transfer $transfer): array
    {
        return [
            'id' => $transfer->id(),
            'source_account_id' => $transfer->sourceAccountId(),
            'destination_account_id' => $transfer->destinationAccountId(),
            'amount_minor' => $transfer->amountMinor(),
            'currency' => $transfer->currency(),
            'status' => $transfer->status()->value,
            'idempotency_key' => $transfer->idempotencyKey(),
            'failure_reason' => $transfer->failureReason(),
            'created_at' => $transfer->createdAt()->format(\DateTimeInterface::ATOM),
            'completed_at' => $transfer->completedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }
}