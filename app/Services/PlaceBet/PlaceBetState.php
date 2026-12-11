<?php

declare(strict_types=1);

namespace App\Services\PlaceBet;

use Closure;
use DateTimeInterface;
use Stringable;
use UnexpectedValueException;

/**
 * The live state of one Place Bet page, in the shape the page's poller reads (GET /bet-state/{game}).
 *
 * WHY IT EXISTS
 * A Place Bet page is rendered once. A draw closes, the next one opens, the player's own clock is wrong, the
 * wallet changes after a purchase: none of that reaches a page that stays open. So the page asks for this state on
 * a timer and after a purchase, and uses it to (1) take its clock from the SERVER, (2) stop offering a slip to a
 * draw that has closed or been replaced, and (3) show the balance of the wallet a bet would really be charged to.
 *
 * WHAT IT IS NOT
 * It decides nothing about money or sellability. The board it is built from already holds every answer, read from
 * the services that own them (the digit-game lane's gates and draws, or the GLO L6 page's own draw query); this
 * class only arranges those answers, adds the server's clock, and turns the lane's machine reason into the
 * player's sentence. The purchase still re-checks everything under its own locks: a state that says "open" is a
 * convenience for the page, never a permission to buy.
 *
 * PURE
 * No database, no config, no framework. The wallet balance arrives already formatted and the sentence translator
 * arrives as a closure, so this class is tested on its own.
 */
final class PlaceBetState
{
    /** The reason reported for a closed game whose board named none (GLO L6 has no lane reason). */
    public const DEFAULT_CLOSED_REASON = 'game_no_open_draw';

    /** The reason reported when the board is the local preview: a sample draw no player can bet on. */
    public const PREVIEW_REASON = 'preview';

    /** The reason reported when the page has nowhere to send its slip. */
    public const PURCHASE_UNAVAILABLE_REASON = 'purchase_unavailable';

    /** Keys the data of the GLO L6 page (PlayerWebController::betSlip) must carry. */
    private const GLO_DATA_KEYS = ['bettingCurrency', 'wallet', 'openDraw', 'marketOptions'];

    /**
     * The state of one game's page.
     *
     * @param  array{slug: string}  $game
     * @param  array<string, mixed>  $board  the six board values, plus closedReason, minStake, maxStake and preview when the board has them
     * @param  string|null  $balance  the wallet's spendable balance, already formatted; null when the player has no usable betting wallet
     * @param  string|null  $currency  the betting currency code
     * @param  bool  $purchasable  whether the page has a route to send its slip to
     * @param  Closure(string, string): string  $text  fn(placebet key, English default): the sentence to show
     * @return array{
     *     game: string,
     *     server_time: string,
     *     server_time_ms: int,
     *     open: bool,
     *     closed_reason: string|null,
     *     closed_text: string|null,
     *     draw: array{id: int|null, draw_number: string, betting_close_at: string|null, betting_close_at_ms: int|null, milliseconds_left: int|null, seconds_left: int|null}|null,
     *     min_stake: string|null,
     *     max_stake: string|null,
     *     currency: string|null,
     *     balance: string|null
     * }
     */
    public static function build(array $game, array $board, DateTimeInterface $now, ?string $balance, ?string $currency, bool $purchasable, Closure $text): array
    {
        $preview = ($board['preview'] ?? false) === true;
        $draw = self::drawOf($board['openDraw'] ?? null, $now);

        $reason = null;

        if ($preview) {
            $reason = self::PREVIEW_REASON;
        } elseif ($draw === null) {
            $named = $board['closedReason'] ?? null;
            $reason = is_string($named) && $named !== '' ? $named : self::DEFAULT_CLOSED_REASON;
        } elseif ($draw['milliseconds_left'] !== null && $draw['milliseconds_left'] <= 0) {
            // The draw was open when the board was read and its close time has passed since.
            $reason = self::DEFAULT_CLOSED_REASON;
        } elseif (! $purchasable) {
            $reason = self::PURCHASE_UNAVAILABLE_REASON;
        }

        $open = $reason === null;

        return [
            'game' => $game['slug'],
            'server_time' => $now->format('Y-m-d\TH:i:s.vP'),
            'server_time_ms' => self::millis($now),
            'open' => $open,
            'closed_reason' => $reason,
            'closed_text' => $open ? null : self::closedText($reason, $text),
            'draw' => $draw,
            'min_stake' => self::stakeBound($board['minStake'] ?? null, 'minStake'),
            'max_stake' => self::stakeBound($board['maxStake'] ?? null, 'maxStake'),
            'currency' => $currency,
            'balance' => $balance,
        ];
    }

    /**
     * The board of the GLO L6 page, taken from the data its own controller hands to its view, so the state of
     * GLO L6 can never disagree with the page: it is the same query, not a second copy of it.
     *
     * @param  array<string, mixed>  $data  View::getData() of PlayerWebController::betSlip()
     * @return array<string, mixed>
     *
     * @throws UnexpectedValueException when the page data lacks a value the state reads
     */
    public static function boardFromViewData(array $data): array
    {
        foreach (self::GLO_DATA_KEYS as $key) {
            if (! array_key_exists($key, $data)) {
                throw new UnexpectedValueException(sprintf('The GLO L6 page data did not carry the "%s" key.', $key));
            }
        }

        return [
            'bettingCurrency' => $data['bettingCurrency'],
            'wallet' => $data['wallet'],
            'openDraw' => $data['openDraw'],
            'marketOptions' => $data['marketOptions'],
            'lastResults' => [],
            'liveFeed' => [],
            'preview' => false,
        ];
    }

    /**
     * @return array{id: int|null, draw_number: string, betting_close_at: string|null, betting_close_at_ms: int|null, milliseconds_left: int|null, seconds_left: int|null}|null
     */
    private static function drawOf(mixed $draw, DateTimeInterface $now): ?array
    {
        if ($draw === null) {
            return null;
        }

        if (! is_object($draw)) {
            throw new UnexpectedValueException('A board\'s openDraw must be an object or null, '.get_debug_type($draw).' given.');
        }

        $closeAt = $draw->betting_close_at ?? null;

        if ($closeAt !== null && ! $closeAt instanceof DateTimeInterface) {
            throw new UnexpectedValueException('A draw\'s betting_close_at must be a date or null, '.get_debug_type($closeAt).' given.');
        }

        $id = $draw->id ?? null;
        $closeMs = $closeAt === null ? null : self::millis($closeAt);
        $left = $closeMs === null ? null : max(0, $closeMs - self::millis($now));

        return [
            'id' => $id === null ? null : (int) $id,
            'draw_number' => (string) ($draw->draw_number ?? ''),
            'betting_close_at' => $closeAt?->format('Y-m-d\TH:i:s.vP'),
            'betting_close_at_ms' => $closeMs,
            'milliseconds_left' => $left,
            // Rounded up: a draw with 400 ms left still has a second to run.
            'seconds_left' => $left === null ? null : intdiv($left + 999, 1000),
        ];
    }

    /**
     * The sentence a player reads for a closed game: the translation of `closed_<reason>` when there is one, the
     * generic "not open" sentence otherwise. The preview has its own notice text.
     *
     * @param  Closure(string, string): string  $text
     */
    private static function closedText(string $reason, Closure $text): string
    {
        if ($reason === self::PREVIEW_REASON) {
            return $text('preview_notice', 'Preview mode: this is a sample draw for testing the page. No bets can be placed.');
        }

        return $text('closed_'.$reason, $text('closed_default', 'Betting is not open for this game right now.'));
    }

    private static function stakeBound(mixed $value, string $name): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value) || is_int($value) || is_float($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        throw new UnexpectedValueException(sprintf('A board\'s %s must be text or a number, %s given.', $name, get_debug_type($value)));
    }

    private static function millis(DateTimeInterface $moment): int
    {
        return ((int) $moment->format('U')) * 1000 + (int) $moment->format('v');
    }
}
