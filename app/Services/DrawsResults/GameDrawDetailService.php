<?php

declare(strict_types=1);

namespace App\Services\DrawsResults;

use App\Enums\DrawStatus;
use App\Models\Draw;
use App\Services\DrawsResults\Support\DigitGameResultSource;
use App\Services\DrawsResults\Support\RowFactory;
use App\Services\LotteryGames\GameRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;

/**
 * The detail page of one published Speed 88 / Lao-Hanoi 4D draw.
 *
 * Until now these draws linked nowhere: GLO has player.draws.detail and PCSO has its
 * public result page, but the digit games had neither. This is the page they were
 * missing.
 *
 * A RESULT PAGE EXISTS ONLY FOR A PUBLISHED RESULT
 * find() answers null - the controller's 404 - unless the draw exists, belongs to this
 * game, has a published result status AND a published import that backs it with digits
 * (the same `published`-only rule as the public feed). A draw that has not happened, a
 * draw whose result is only staged and a draw number that does not exist are
 * indistinguishable to the caller: nothing is confirmed that the public feed would not
 * confirm.
 *
 * The draw is matched on draw_code OR draw_number, exactly as the ingestion service
 * matches it.
 */
final class GameDrawDetailService
{
    public function __construct(
        private readonly GameRegistry $registry,
        private readonly DigitGameResultSource $results,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $key, string $drawNo): ?array
    {
        $lottery = (array) $this->config->get('draws_results.lotteries.'.$key, []);
        $code = trim((string) ($lottery['game_code'] ?? ''));

        if ($code === '' || ($lottery['enabled'] ?? true) !== true || ! $this->registry->declares($code)) {
            return null;
        }

        $drawNo = trim($drawNo);

        if ($drawNo === '') {
            return null;
        }

        $draw = Draw::query()
            ->where('game_type', $code)
            ->where(static function (Builder $query) use ($drawNo): void {
                $query->where('draw_code', $drawNo)->orWhere('draw_number', $drawNo);
            })
            ->first();

        if (! $draw instanceof Draw || $draw->scheduled_at === null || ! $this->isPublished($draw)) {
            return null;
        }

        $result = $this->resultOf($code, $draw);

        if ($result === null) {
            return null;
        }

        $timezone = (string) $this->config->get('draws_results.timezone', 'Asia/Bangkok');
        $moment = RowFactory::moment($draw->scheduled_at, $timezone);
        $published = RowFactory::moment($result['publishedAt'], $timezone);

        return [
            'lottery' => $key,
            'label' => (string) ($lottery['label'] ?? strtoupper($key)),
            'drawNo' => (string) $draw->draw_number,
            'at' => $moment['at'],
            'date' => $moment['date'],
            'balls' => str_split($result['digits']),
            'sample' => RowFactory::isSampleSource($result['source']),
            'publishedAt' => $published['at'],
            'previous' => $this->neighbour($code, $key, $draw, false, $timezone),
            'next' => $this->neighbour($code, $key, $draw, true, $timezone),
        ];
    }

    private function isPublished(Draw $draw): bool
    {
        $status = $draw->status instanceof \BackedEnum ? $draw->status->value : (string) $draw->status;

        return in_array($status, [DrawStatus::ResultPublished->value, DrawStatus::Completed->value], true);
    }

    /**
     * @return array{digits: string, source: string, publishedAt: string|null, importId: int}|null
     */
    private function resultOf(string $code, Draw $draw): ?array
    {
        $keys = [(string) $draw->draw_number];
        $drawCode = $draw->getAttributes()['draw_code'] ?? null;

        if (is_string($drawCode) && $drawCode !== '') {
            $keys[] = $drawCode;
        }

        $published = $this->results->publishedFor($code, $keys);

        return $published[(string) $draw->draw_number] ?? (is_string($drawCode) ? ($published[$drawCode] ?? null) : null);
    }

    /**
     * The previous / next PUBLISHED draw of the same game that also has a published
     * result, so the link never leads to a 404.
     *
     * @return array{drawNo: string, at: string|null, url: string|null}|null
     */
    private function neighbour(string $code, string $key, Draw $draw, bool $after, string $timezone): ?array
    {
        $query = Draw::query()
            ->where('game_type', $code)
            ->whereIn('status', [DrawStatus::ResultPublished->value, DrawStatus::Completed->value])
            ->where('id', '!=', $draw->getKey());

        if ($after) {
            $query->where('scheduled_at', '>=', $draw->scheduled_at)
                ->where('scheduled_at', '<=', CarbonImmutable::now())
                ->orderBy('scheduled_at')->orderBy('id');
        } else {
            $query->where('scheduled_at', '<=', $draw->scheduled_at)
                ->orderByDesc('scheduled_at')->orderByDesc('id');
        }

        // A handful of candidates: the nearest one whose published import carries digits.
        $candidates = $query->limit(5)->get();

        foreach ($candidates as $candidate) {
            // A same-time draw on the wrong side of the tie must not link back to us.
            if ($candidate->scheduled_at !== null && $candidate->scheduled_at->equalTo($draw->scheduled_at)
                && (($after && $candidate->getKey() < $draw->getKey()) || (! $after && $candidate->getKey() > $draw->getKey()))) {
                continue;
            }

            if ($this->resultOf($code, $candidate) === null) {
                continue;
            }

            return [
                'drawNo' => (string) $candidate->draw_number,
                'at' => RowFactory::moment($candidate->scheduled_at, $timezone)['at'],
                'url' => Route::has('player.draws-results.game-draw')
                    ? route('player.draws-results.game-draw', ['game' => $key, 'draw' => (string) $candidate->draw_number])
                    : null,
            ];
        }

        return null;
    }
}
