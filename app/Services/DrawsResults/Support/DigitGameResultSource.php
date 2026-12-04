<?php

declare(strict_types=1);

namespace App\Services\DrawsResults\Support;

use App\Models\GameResultImport;

/**
 * The published result of a digit-game draw, looked up by draw number.
 *
 * SAME RULE AS THE PUBLIC FEED
 * Only `published` imports count: a staged row is an unconfirmed claim, and the game
 * results API (GameResultController) refuses to serve one for exactly that reason.
 * The digits are read the way GameResultIngestionService::recent() reads them (the
 * `digits` key of the stored payload, as a pure digit string).
 *
 * PUBLISHED ROWS ARE NEVER PRUNED (GameResultIngestionService::prune() keeps them as
 * evidence), so a published result keeps its digits for as long as the draw exists -
 * which is what lets the history reach back through the whole window.
 */
final class DigitGameResultSource
{
    /**
     * @param  list<string>  $drawNumbers  draw numbers AND draw codes (an import names either)
     * @return array<string, array{digits: string, source: string, publishedAt: string|null, importId: int}> keyed by the draw number the import carries
     */
    public function publishedFor(string $gameCode, array $drawNumbers): array
    {
        $drawNumbers = array_values(array_unique(array_filter($drawNumbers, static fn (string $n): bool => $n !== '')));

        if ($drawNumbers === []) {
            return [];
        }

        $out = [];

        // Newest import first, so the newest published import of a draw wins.
        $rows = GameResultImport::query()
            ->where('game_code', $gameCode)
            ->where('status', GameResultImport::STATUS_PUBLISHED)
            ->whereIn('draw_no', $drawNumbers)
            ->orderByDesc('id')
            ->get();

        foreach ($rows as $row) {
            $raw = (array) ($row->raw ?? []);
            $balls = RowFactory::balls(isset($raw['digits']) ? trim((string) $raw['digits']) : null);

            if ($balls === null) {
                continue;
            }

            $out[(string) $row->draw_no] ??= [
                'digits' => implode('', $balls),
                'source' => (string) $row->source,
                'publishedAt' => $row->published_at?->toIso8601String(),
                'importId' => (int) $row->getKey(),
            ];
        }

        return $out;
    }
}
