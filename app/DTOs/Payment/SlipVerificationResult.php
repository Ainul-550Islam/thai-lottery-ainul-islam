<?php

declare(strict_types=1);

namespace App\DTOs\Payment;

use Carbon\CarbonImmutable;

final readonly class SlipVerificationResult
{
    /**
     * @param array<string, mixed> $rawSanitised
     * @param string $receiverAccountPattern The bank's printed receiving-account mask (e.g. "xxx-x-x6789-x"),
     *                                       reduced to mask-safe characters by ProviderAccountMask::patternOrEmpty().
     *                                       Used only to compare, position by position, against the operator's full
     *                                       account number; '' when the provider returned none or something unexpected.
     */
    public function __construct(
        public string $transRef,
        public string $amount,
        public string $currency,
        public CarbonImmutable $slipDateTime,
        public string $sendingBank,
        public string $receiverAccountMasked,
        public string $receiverName,
        public string $senderName,
        public array $rawSanitised = [],
        public bool $valid = true,
        public bool $duplicate = false,
        public string $receivingBank = '',
        public string $receiverAccountPattern = '',
    ) {}
}
