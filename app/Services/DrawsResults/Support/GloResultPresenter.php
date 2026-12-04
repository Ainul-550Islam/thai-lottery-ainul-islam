<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\Support;

use App\Enums\GloSourceState;
use App\Models\Draw;
use App\Models\DrawResult;
use App\Services\Lottery\GloPrizeCatalogue;
use App\Services\Lottery\GloPublicResultService;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Route;

/**
 * Turns one GLO draw (and its result) into what the pages may show - the SAME
 * decision for the overview rows and the history rows.
 *
 * VERIFIED OR NOT SHOWN
 * GloPublicResultService::sourceStateFor() is the platform's own public-visibility
 * decision (the one the public /api/v1/glo/results endpoints make): UNAVAILABLE means
 * the result has no verified provenance (or is a fixture in production) and must
 * never be shown. `verified` is false then, `first` and `twoDigit` are null, and the
 * caller decides whether to skip the row (overview) or show it as "pending" (history,
 * like GloPublicResultService::history() does with has_result = false).
 *
 * THE JACKPOT
 * The official first prize from the prize catalogue (config('glo.prizes.first.amount')),
 * the published prize structure - not a figure computed from sales. It can be switched
 * off in config('draws_results.lotteries.glo.glo_first_prize_as_jackpot').
 */
final class GloResultPresenter
{
    private ?string $jackpot = null;

    private bool $jackpotRead = false;

    public function __construct(
        private readonly GloPublicResultService $publicResults,
        private readonly GloPrizeCatalogue $catalogue,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @return array{drawNo: string, moment: array{at: string|null, date: string|null}, verified: bool, first: string|null, twoDigit: string|null, sample: bool, url: string|null}
     */
    public function present(Draw $draw, ?DrawResult $result, string $timezone): array
    {
        $state = $this->publicResults->sourceStateFor($result, $draw);
        $verified = $result instanceof DrawResult && $state !== GloSourceState::Unavailable->value;
        $balls = $verified ? RowFactory::balls($result->first_prize) : null;

        return [
            'drawNo' => (string) $draw->draw_number,
            'moment' => RowFactory::moment($draw->scheduled_at, $timezone),
            'verified' => $balls !== null,
            'first' => $balls !== null ? implode('', $balls) : null,
            'twoDigit' => $balls !== null && $result instanceof DrawResult ? RowFactory::twoDigit($result->getAttribute('two_digit_back')) : null,
            'sample' => $balls !== null && $state === GloSourceState::FixtureOnly->value,
            'url' => Route::has('player.draws.detail') ? route('player.draws.detail', ['id' => $draw->getKey()]) : null,
        ];
    }

    /**
     * The official first prize as a decimal string, or null (see the class docblock).
     */
    public function jackpot(): ?string
    {
        if ($this->jackpotRead) {
            return $this->jackpot;
        }

        $this->jackpotRead = true;

        if (! (bool) $this->config->get('draws_results.lotteries.glo.glo_first_prize_as_jackpot', true)) {
            return $this->jackpot = null;
        }

        foreach ($this->catalogue->prizes() as $prize) {
            if (($prize['tier'] ?? null) === 'first') {
                return $this->jackpot = RowFactory::amount($prize['amount'] ?? null);
            }
        }

        return $this->jackpot = null;
    }
}
