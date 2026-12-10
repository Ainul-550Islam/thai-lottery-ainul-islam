<?php

declare(strict_types=1);

namespace Tests\Unit\Player\Shell;

use App\Services\Player\Shell\SidebarPromoResolver;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class SidebarPromoResolverTest extends TestCase
{
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-04T10:00:00+07:00');
    }

    /** @return callable(string): ?string */
    private function url(): callable
    {
        return static fn (string $route): ?string => ['player.deposit' => '/deposit', 'member.rewards' => '/rewards'][$route] ?? null;
    }

    /** @return array<string, mixed> */
    private function promo(array $over = []): array
    {
        return array_merge(['title' => 'Welcome offer', 'subtitle' => 'on your first deposit', 'cta' => 'Claim Now', 'route' => 'player.deposit'], $over);
    }

    public function test_no_campaign_means_no_card(): void
    {
        foreach ([null, [], 'x', 5, [null], ['x']] as $items) {
            $this->assertNull(SidebarPromoResolver::resolve($items, $this->now(), $this->url()), var_export($items, true));
        }
    }

    public function test_a_valid_active_campaign_becomes_the_card_with_the_real_url(): void
    {
        $this->assertSame(
            ['title' => 'Welcome offer', 'subtitle' => 'on your first deposit', 'cta' => 'Claim Now', 'url' => '/deposit'],
            SidebarPromoResolver::resolve([$this->promo()], $this->now(), $this->url()),
        );
    }

    public function test_the_subtitle_is_optional(): void
    {
        $card = SidebarPromoResolver::resolve([$this->promo(['subtitle' => null])], $this->now(), $this->url());

        $this->assertSame('', $card['subtitle']);
    }

    public function test_the_window_is_start_inclusive_and_end_exclusive(): void
    {
        $start = '2026-12-04T10:00:00+07:00';

        $this->assertNotNull(SidebarPromoResolver::resolve([$this->promo(['starts_at' => $start])], $this->now(), $this->url()), 'now == starts_at');
        $this->assertNull(SidebarPromoResolver::resolve([$this->promo(['starts_at' => '2026-12-04T10:00:01+07:00'])], $this->now(), $this->url()), 'not started');
        $this->assertNull(SidebarPromoResolver::resolve([$this->promo(['ends_at' => $start])], $this->now(), $this->url()), 'now == ends_at');
        $this->assertNotNull(SidebarPromoResolver::resolve([$this->promo(['ends_at' => '2026-12-04T10:00:01+07:00'])], $this->now(), $this->url()), 'one second left');
    }

    public function test_offsets_are_respected(): void
    {
        $this->assertNotNull(SidebarPromoResolver::resolve([$this->promo(['starts_at' => '2026-12-04T03:00:00Z', 'ends_at' => '2026-12-04T04:00:00Z'])], $this->now(), $this->url()));
        $this->assertNull(SidebarPromoResolver::resolve([$this->promo(['ends_at' => '2026-12-04T02:59:59Z'])], $this->now(), $this->url()));
    }

    public function test_an_unreadable_date_never_switches_a_campaign_on(): void
    {
        $this->assertNull(SidebarPromoResolver::resolve([$this->promo(['starts_at' => 'next friday-ish'])], $this->now(), $this->url()));
        $this->assertNull(SidebarPromoResolver::resolve([$this->promo(['ends_at' => '31/31/2026'])], $this->now(), $this->url()));
    }

    public function test_a_route_that_does_not_exist_means_no_dead_button(): void
    {
        $this->assertNull(SidebarPromoResolver::resolve([$this->promo(['route' => 'no.such.route'])], $this->now(), $this->url()));
        $this->assertNull(SidebarPromoResolver::resolve([$this->promo()], $this->now(), static fn (string $r): ?string => ''));
    }

    public function test_the_first_valid_active_campaign_wins(): void
    {
        $items = [
            $this->promo(['title' => 'Expired', 'ends_at' => '2026-01-01T00:00:00+07:00']),
            $this->promo(['title' => 'Broken route', 'route' => 'nope']),
            $this->promo(['title' => 'Second']),
            $this->promo(['title' => 'Third', 'route' => 'member.rewards']),
        ];

        $this->assertSame('Second', SidebarPromoResolver::resolve($items, $this->now(), $this->url())['title']);
    }

    public function test_incomplete_or_oversized_campaigns_are_skipped(): void
    {
        foreach ([
            ['title' => ''], ['title' => '  '], ['title' => null], ['title' => str_repeat('x', 61)],
            ['cta' => ''], ['cta' => str_repeat('x', 31)], ['subtitle' => str_repeat('x', 81)], ['route' => ''], ['route' => null],
        ] as $over) {
            $this->assertNull(SidebarPromoResolver::resolve([$this->promo($over)], $this->now(), $this->url()), json_encode($over));
        }
    }

    public function test_the_limits_themselves_are_allowed(): void
    {
        $card = SidebarPromoResolver::resolve([$this->promo(['title' => str_repeat('t', 60), 'cta' => str_repeat('c', 30), 'subtitle' => str_repeat('s', 80)])], $this->now(), $this->url());

        $this->assertNotNull($card);
    }
}
