<?php

declare(strict_types=1);

namespace Tests\Unit\DrawsResults;

use App\Services\DrawsResults\DrawsHistoryService;
use App\Services\DrawsResults\History\HistoryLimits;
use App\Services\DrawsResults\History\HistoryPage;
use App\Services\DrawsResults\History\HistoryQuery;
use App\Services\DrawsResults\History\HistoryUnavailable;
use App\Services\DrawsResults\History\LotteryHistoryReader;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;

/**
 * One lottery's history fails alone, visibly, and without leaking why.
 */
final class DrawsHistoryServiceTest extends TestCase
{
    private function query(string $lottery = 'glo'): HistoryQuery
    {
        [$query] = HistoryQuery::parse(['lottery' => $lottery], new HistoryLimits(), new DateTimeImmutable('2026-11-24T10:00:00+07:00'));

        return $query;
    }

    private function logger(): AbstractLogger
    {
        return new class extends AbstractLogger
        {
            /** @var list<array{string, string, array<string, mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message, $context];
            }
        };
    }

    private function reader(string $key, ?\Closure $page = null): LotteryHistoryReader
    {
        return new class($key, $page) implements LotteryHistoryReader
        {
            public function __construct(private readonly string $key, private readonly ?\Closure $page) {}

            public function key(): string
            {
                return $this->key;
            }

            public function page(HistoryQuery $query, CarbonImmutable $now): HistoryPage
            {
                return $this->page !== null ? ($this->page)($query) : new HistoryPage($query, [['drawNo' => $this->key.'-1']], 1);
            }
        };
    }

    public function test_it_returns_the_page_of_the_requested_lottery(): void
    {
        $service = new DrawsHistoryService([
            'glo' => fn () => $this->reader('glo'),
            's88' => fn () => $this->reader('s88'),
        ], $this->logger());

        $page = $service->page($this->query('s88'));

        $this->assertSame('s88-1', $page->rows[0]['drawNo']);
        $this->assertSame('s88', $page->query->lottery);
    }

    public function test_a_lottery_without_a_reader_is_unavailable(): void
    {
        $service = new DrawsHistoryService(['glo' => fn () => $this->reader('glo')], $this->logger());

        $this->expectException(HistoryUnavailable::class);
        $service->page($this->query('pcso'));
    }

    public function test_a_reader_that_throws_becomes_unavailable_is_logged_and_does_not_leak_its_message(): void
    {
        $log = $this->logger();
        $service = new DrawsHistoryService([
            'glo' => fn () => $this->reader('glo', function (): never {
                throw new RuntimeException('SQLSTATE[HY000]: secret table name draws_results');
            }),
        ], $log);

        try {
            $service->page($this->query('glo'));
            $this->fail('expected HistoryUnavailable');
        } catch (HistoryUnavailable $e) {
            $this->assertStringNotContainsString('secret table', $e->getMessage(), 'the cause must not reach the caller');
            $this->assertInstanceOf(RuntimeException::class, $e->getPrevious(), 'but it is kept for the log');
        }

        $this->assertCount(1, $log->records);
        $this->assertSame('warning', $log->records[0][0]);
        $this->assertSame('draws_results.history_failed', $log->records[0][1]);
        $this->assertSame('glo', $log->records[0][2]['lottery']);
        $this->assertSame(RuntimeException::class, $log->records[0][2]['exception']);
    }

    public function test_a_lane_that_cannot_even_be_constructed_fails_alone(): void
    {
        $log = $this->logger();
        $service = new DrawsHistoryService([
            'glo' => function (): never {
                throw new RuntimeException('cannot resolve GloPublicResultService');
            },
            's88' => fn () => $this->reader('s88'),
        ], $log);

        $this->assertSame('s88-1', $service->page($this->query('s88'))->rows[0]['drawNo'], 'the other lottery still works');

        $this->expectException(HistoryUnavailable::class);
        $service->page($this->query('glo'));
    }
}
