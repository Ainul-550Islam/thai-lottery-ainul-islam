<?php

declare(strict_types=1);

namespace Tests\Unit\Payment\Slip;

use App\Services\Payment\Slip\ProviderAccountMask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pure-function tests for the positional mask match added in merged-backend-files
 * (ProviderAccountMask::patternOrEmpty / fitsAccountNumber). No framework boot, no database.
 *
 * The rule under test: a bank's printed mask fits the operator's FULL account number only when
 * the cell count equals the digit count, every visible digit sits on the same position as the
 * account's digit, and at least four digits are visible. Nothing is ever read as a "suffix".
 */
final class ProviderAccountMaskTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function fits(): array
    {
        return [
            'kbank style, four visible digits in place' => ['xxx-x-x6789-x', '1234567890', true],
            'account number written with separators' => ['xxx-x-x6789-x', '123 456 7890', true],
            'upper-case mask characters' => ['XXX-X-X6789-X', '1234567890', true],
            'star mask characters' => ['***-*-*6789-*', '1234567890', true],
            'visible digits at both ends' => ['123-x-xxxx-x0', '1234567890', true],
            'one visible digit is wrong' => ['xxx-x-x6788-x', '1234567890', false],
            'only three digits visible' => ['xxx-x-xx789-x', '1234567890', false],
            'mask is shorter than the account' => ['xxx-x-x6789', '1234567890', false],
            'mask is longer than the account' => ['xxx-x-x6789-xx', '1234567890', false],
            'account too short to be a bank account' => ['xxx-x-x6789-x', '12345', false],
            'free text is never accepted' => ['xxx-x-x6789-x; DROP', '1234567890', false],
            'empty mask' => ['', '1234567890', false],
            'empty account' => ['xxx-x-x6789-x', '', false],
        ];
    }

    #[Test]
    #[DataProvider('fits')]
    public function it_matches_the_printed_mask_position_by_position(string $mask, string $account, bool $expected): void
    {
        $this->assertSame($expected, ProviderAccountMask::fitsAccountNumber($mask, $account));
    }

    #[Test]
    public function a_mask_that_would_only_match_as_a_suffix_does_not_match(): void
    {
        // Visible digits 6789 are NOT the last four digits of 1234567890; a suffix reading would
        // wrongly compare them with 7890. The positional rule says yes (positions 5-8), the suffix
        // rule would say no. This pins the reason the new method exists.
        $this->assertTrue(ProviderAccountMask::fitsAccountNumber('xxx-x-x6789-x', '1234567890'));
        $this->assertFalse(ProviderAccountMask::fitsAccountNumber('xxx-x-x7890', '1234567890'));
    }

    #[Test]
    public function pattern_or_empty_keeps_only_mask_safe_text(): void
    {
        $this->assertSame('xxx-x-x6789-x', ProviderAccountMask::patternOrEmpty('  xxx-x-x6789-x  '));
        $this->assertSame('', ProviderAccountMask::patternOrEmpty(''));
        $this->assertSame('', ProviderAccountMask::patternOrEmpty('xxx<script>'));
        $this->assertSame('', ProviderAccountMask::patternOrEmpty('xxx-x-x6789-x; DROP'));
        $this->assertSame('', ProviderAccountMask::patternOrEmpty(str_repeat('x', 41)), 'over 40 characters is refused');
        $this->assertSame(str_repeat('x', 40), ProviderAccountMask::patternOrEmpty(str_repeat('x', 40)));
    }
}
