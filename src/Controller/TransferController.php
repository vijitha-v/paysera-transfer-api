<?php
declare(strict_types=1);

namespace App\Controller;

use App\Dto\CreateTransferRequest;
use App\Entity\Transfer;
use App\Service\TransferService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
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
        $idempotencyKey = $request->headers->get('Idempotency-Key');
        if ($idempotencyKey === null || $idempotencyKey === '') {
            throw new BadRequestHttpException('Idempotency-Key header is required.');
        }

        $transfer = $this->transferService->transfer(
            $dto->sourceAccountId,
            $dto->destinationAccountId,
            $dto->amountMinor,
            $dto->currency,
            $idempotencyKey,
        );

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