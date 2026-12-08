<?php

declare(strict_types=1);

namespace App\Exceptions\Wallet;

use Throwable;

/**
 * The quote a member (or a retry) refers to does not exist.
 *
 * The code is the WalletConversionRejectionReason::QuoteNotFound backing value, so
 * rejectionReason() resolves it back to the enum. Most refusals in this lane are
 * 422; a missing quote is a 404, because the resource itself is absent.
 */
final class ConversionQuoteNotFoundException extends ConversionException
{
    public const ERROR_CODE = 'quote_not_found';

    public function __construct(
        string $quoteReference = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            $quoteReference !== ''
                ? sprintf('Conversion quote [%s] was not found.', $quoteReference)
                : 'Conversion quote was not found.',
            self::ERROR_CODE,
            array_filter(['quote_reference' => $quoteReference]),
            $previous,
        );
    }

    public function httpStatus(): int
    {
        return 404;
    }
}
