<?php
declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class CreateTransferRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public readonly string $sourceAccountId = '',

        #[Assert\NotBlank]
        #[Assert\Uuid]
        public readonly string $destinationAccountId = '',

        #[Assert\NotBlank]
        #[Assert\Regex(pattern: '/^[1-9]\d*$/', message: 'Amount must be a positive integer (minor units).')]
        public readonly string $amountMinor = '',

        #[Assert\NotBlank]
        #[Assert\Regex(pattern: '/^[A-Z]{3}$/', message: 'Currency must be a 3-letter ISO 4217 code.')]
        public readonly string $currency = '',
    ) {
    }
}