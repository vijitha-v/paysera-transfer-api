<?php
declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class CreateAccountRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(min: 1, max: 255)]
        public readonly string $ownerName = '',

        #[Assert\NotBlank]
        #[Assert\Regex(pattern: '/^[A-Z]{3}$/', message: 'Currency must be a 3-letter ISO 4217 code (e.g. USD, EUR).')]
        public readonly string $currency = '',

        #[Assert\Regex(pattern: '/^\d+$/', message: 'Initial balance must be a non-negative integer (minor units).')]
        public readonly string $initialBalanceMinor = '0',
    ) {
    }
}