<?php
declare(strict_types=1);

namespace App\EventListener;

use App\Exception\AccountNotFoundException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Centralised exception → JSON response mapping for /api routes.
 *
 * Emits RFC 7807 (application/problem+json) bodies so clients always see a
 * consistent error shape regardless of which layer raised the exception.
 */
#[AsEventListener(event: 'kernel.exception')]
final class ApiExceptionListener
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly bool $debug,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $request = $event->getRequest();

        // Only intercept /api routes. Non-API errors fall through to Symfony defaults.
        if (!str_starts_with($request->getPathInfo(), '/api')) {
            return;
        }

        $exception = $event->getThrowable();
        [$status, $title, $detail, $extra] = $this->mapException($exception);

        $payload = array_filter([
            'type' => 'about:blank',
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
            ...$extra,
        ], static fn ($v) => $v !== null);

        if ($this->debug && $status >= 500) {
            $payload['exception'] = $exception::class;
            $payload['trace'] = array_slice(explode("\n", $exception->getTraceAsString()), 0, 5);
        }

        if ($status >= 500) {
            $this->logger->error('API error: '.$exception->getMessage(), ['exception' => $exception]);
        } else {
            $this->logger->warning('API client error: '.$exception->getMessage(), [
                'status' => $status,
                'path' => $request->getPathInfo(),
            ]);
        }

        $response = new JsonResponse($payload, $status);
        $response->headers->set('Content-Type', 'application/problem+json');
        $event->setResponse($response);
    }

    /**
     * @return array{0:int, 1:string, 2:?string, 3:array<string, mixed>}
     */
    private function mapException(\Throwable $e): array
    {
        // AccountNotFoundException must be checked BEFORE DomainException if it extends
        // it; it doesn't here (extends RuntimeException), but keep this order to be explicit.
        if ($e instanceof AccountNotFoundException) {
            return [
                Response::HTTP_NOT_FOUND,
                'Account Not Found',
                $e->getMessage(),
                ['account_id' => $e->accountId],
            ];
        }

        if ($e instanceof \DomainException) {
            return [
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'Unprocessable Entity',
                $e->getMessage(),
                [],
            ];
        }

        // MapRequestPayload wraps ValidationFailedException inside an HttpException.
        // Unwrap to extract the violations.
        $validationException = $e instanceof ValidationFailedException
            ? $e
            : ($e->getPrevious() instanceof ValidationFailedException ? $e->getPrevious() : null);

        if ($validationException !== null) {
            $violations = [];
            foreach ($validationException->getViolations() as $v) {
                $violations[] = [
                    'property' => $v->getPropertyPath(),
                    'message' => $v->getMessage(),
                ];
            }

            return [
                Response::HTTP_BAD_REQUEST,
                'Validation Failed',
                'The request payload is invalid.',
                ['violations' => $violations],
            ];
        }

        if ($e instanceof HttpExceptionInterface) {
            return [
                $e->getStatusCode(),
                Response::$statusTexts[$e->getStatusCode()] ?? 'HTTP Error',
                $e->getMessage() ?: null,
                [],
            ];
        }

        return [
            Response::HTTP_INTERNAL_SERVER_ERROR,
            'Internal Server Error',
            $this->debug ? $e->getMessage() : 'An unexpected error occurred.',
            [],
        ];
    }
}