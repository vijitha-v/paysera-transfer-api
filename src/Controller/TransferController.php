<?php
declare(strict_types=1);

namespace App\Controller;

use App\Dto\CreateTransferRequest;
use App\Entity\Transfer;
use App\Service\TransferService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/transfers', name: 'api_transfers_')]
final class TransferController extends AbstractController
{
    public function __construct(
        private readonly TransferService $transferService,
        #[Autowire(service: 'limiter.transfers_per_account')]
        private readonly RateLimiterFactory $transferLimiter,
        private readonly LoggerInterface $logger,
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

        // Rate limit per source account — bounds DB load even under a bad client
        // or compromised API key. 10 transfers / minute / source.
        $limiter = $this->transferLimiter->create($dto->sourceAccountId);
        $limit = $limiter->consume(1);

        if (!$limit->isAccepted()) {
            $this->logger->warning('Transfer rate-limited.', [
                'source_account_id' => $dto->sourceAccountId,
                'retry_after' => $limit->getRetryAfter()->getTimestamp(),
            ]);

            $response = new JsonResponse(
                [
                    'type' => 'about:blank',
                    'title' => 'Too Many Requests',
                    'status' => Response::HTTP_TOO_MANY_REQUESTS,
                    'detail' => 'Transfer rate limit exceeded for this source account.',
                    'retry_after_seconds' => max(1, $limit->getRetryAfter()->getTimestamp() - time()),
                ],
                Response::HTTP_TOO_MANY_REQUESTS,
            );
            $response->headers->set('Content-Type', 'application/problem+json');
            $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));
            return $response;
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