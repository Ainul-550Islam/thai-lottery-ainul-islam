<?php

declare(strict_types=1);

namespace App\Services\Payment\Slip;

/** Never turn four visible middle digits into a claimed account suffix. */
final class ProviderAccountMask
{
    public static function lastFourIfExposed(string $account): string
    {
        // Separators are formatting only. Any mask character inside or after the
        // final four digits leaves the true suffix unknown, so matching must fail.
        if (preg_match('/([0-9](?:[ .-]?[0-9]){3})[ \t]*\z/D', $account, $matches) !== 1) {
            return '';
        }
        $lastFour = preg_replace('/[^0-9]/', '', $matches[1]);

        return is_string($lastFour) && strlen($lastFour) === 4 ? '••••'.$lastFour : '';
    }

    /**
     * The bank's printed account mask, exactly as the provider returned it, but only when it is
     * made of the characters a mask can legitimately contain (digits, the usual mask characters
     * and formatting separators) and is short. Anything else returns '' so no free text from a
     * provider response is ever carried into the matching or stored with the verification.
     *
     * (Added.) The value is never turned into a claimed suffix; it is only handed to
     * fitsAccountNumber() below, which compares it position by position.
     */
    public static function patternOrEmpty(string $account): string
    {
        $account = trim($account);
        if ($account === '' || mb_strlen($account, 'UTF-8') > 40) {
            return '';
        }

        return preg_match('/\A[0-9xX*#•●○ .-]+\z/u', $account) === 1 ? $account : '';
    }

    /**
     * (Added.) Does the bank's printed mask fit the FULL account number the operator receives
     * money on?
     *
     * Thai banks print the receiving account on a slip with some digits hidden, and most of them
     * hide a digit AFTER the visible ones: KBank prints a ten-digit account as "xxx-x-x6789-x". Those
     * four visible digits are not the last four digits of the account, which is exactly why
     * lastFourIfExposed() refuses to treat them as a suffix, and why a deployment whose bank masks
     * like that could never match a slip with the suffix rule alone.
     *
     * With the operator's own full account number in hand the question can be answered without
     * guessing: strip the formatting separators, require the same number of cells as the
     * account has digits, and require every VISIBLE digit to equal the digit at the same position
     * of the account. Hidden cells are skipped. At least four digits must be visible, which is the
     * same strength as the four-digit suffix rule; a mask that shows fewer, has a different length,
     * or contains anything unexpected never matches.
     */
    public static function fitsAccountNumber(string $pattern, string $accountNumber): bool
    {
        $expected = preg_replace('/\D+/', '', $accountNumber);
        if (! is_string($expected) || strlen($expected) < 8 || strlen($expected) > 20) {
            return false;
        }

        $clean = self::patternOrEmpty($pattern);
        if ($clean === '') {
            return false;
        }

        $compact = preg_replace('/[ .-]+/u', '', $clean);
        $cells = is_string($compact) ? preg_split('//u', $compact, -1, PREG_SPLIT_NO_EMPTY) : false;
        if (! is_array($cells) || count($cells) !== strlen($expected)) {
            return false;
        }

        $visible = 0;
        foreach ($cells as $position => $cell) {
            if (ctype_digit($cell)) {
                if ($cell !== $expected[$position]) {
                    return false;
                }
                $visible++;
            }
        }

        return $visible >= 4;
    }
}
