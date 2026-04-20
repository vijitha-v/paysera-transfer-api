<?php
declare(strict_types=1);

namespace App\Controller;

use App\Dto\CreateAccountRequest;
use App\Entity\Account;
use App\Repository\AccountRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/accounts', name: 'api_accounts_')]
final class AccountController extends AbstractController
{
    public function __construct(
        private readonly AccountRepository $accounts,
    ) {
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(
        #[MapRequestPayload] CreateAccountRequest $request,
    ): JsonResponse {
        $account = new Account(
            $request->ownerName,
            $request->currency,
            $request->initialBalanceMinor,
        );

        $this->accounts->save($account, flush: true);

        return new JsonResponse(
            $this->serialize($account),
            Response::HTTP_CREATED,
        );
    }

    #[Route('/{id}', name: 'get', methods: ['GET'], requirements: ['id' => '[0-9a-f-]{36}'])]
   public function get(string $id): JsonResponse
    {
        try {
            $uuid = \Symfony\Component\Uid\Uuid::fromString($id);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(
                ['error' => 'Invalid account ID format.'],
                Response::HTTP_BAD_REQUEST,
            );
        }

        $account = $this->accounts->find($uuid);
        if ($account === null) {
            return new JsonResponse(
                ['error' => 'Account not found.', 'id' => $id],
                Response::HTTP_NOT_FOUND,
            );
        }

        return new JsonResponse($this->serialize($account));
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(Account $account): array
    {
        return [
            'id' => $account->id(),
            'owner_name' => $account->ownerName(),
            'balance_minor' => $account->balanceMinor(),
            'currency' => $account->currency(),
            'version' => $account->version(),
            'created_at' => $account->createdAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}