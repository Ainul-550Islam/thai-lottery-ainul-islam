<?php

declare(strict_types=1);

namespace App\Exceptions\Wallet;

use Throwable;

/**
 * A reversal was requested after the conversion's reversal window closed.
 *
 * The code has no WalletConversionRejectionReason counterpart, so rejectionReason()
 * is null (the base class allows that); the failure is still a stable, translatable
 * 422 identified by ERROR_CODE.
 */
final class ConversionReversalWindowExpiredException extends ConversionException
{
    public const ERROR_CODE = 'reversal_window_expired';

    public function __construct(
        string $conversionReference = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            $conversionReference !== ''
                ? sprintf('Reversal window has expired for conversion [%s].', $conversionReference)
                : 'Reversal window has expired for this conversion.',
            self::ERROR_CODE,
            array_filter(['conversion_reference' => $conversionReference]),
            $previous,
        );
    }

    public function httpStatus(): int
    {
        return 422;
    }
}
