<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTOs\Betting\BulkBetSelectionData;
use App\Models\Agent;
use App\Models\Draw;
use App\Services\Betting\BulkBetService;
use App\Services\Compliance\RealMoneyGate;
use App\Services\Lock\DistributedLockService;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Agent POS ticket issuance, on the canonical bet purchase pipeline.
 *
 * A counter sale is a slip: several selections for one draw, paid from the
 * agent's own wallet. The canonical pipeline already is that (BulkBetService), so
 * this class is only the counter-specific layer around it:
 *
 *  - WHO. The agent is the caller's own agent account. A request may name an
 *    agent id, but only to be checked against the caller - never to choose a
 *    wallet to spend. An id that is not the caller's is refused exactly like one
 *    that does not exist, so ids cannot be enumerated.
 *  - WHAT. The terminal's bet types are translated to the configured markets
 *    (MARKET_BY_BET_TYPE). 6D_OFFICIAL has no market and is refused up front,
 *    before any money moves.
 *  - ONCE. The terminal supplies an idempotency key per sale. A retry after a
 *    lost response replays the same tickets under the same receipt number
 *    instead of selling again.
 *  - MONEY AND COMMISSION. Every bet is bought through the purchase pipeline,
 *    which debits the wallet, writes the ledger, enforces limits and accrues
 *    agent commission inside its own transaction. Nothing here touches a wallet
 *    or a commission.
 *  - PARTIAL SALES. As for any slip, one item can be refused (a limit, a closed
 *    market) while the others are sold. The receipt lists the tickets that
 *    exist; refused items are reported beside it.
 */
class AgentPosTicketIssuanceService
{
    /**
     * The terminal's bet types and the configured markets they sell as.
     *
     * 6D_OFFICIAL is deliberately absent: the platform sells six markets, and a
     * six-digit official-lottery ticket is not one of them.
     */
    public const MARKET_BY_BET_TYPE = [
        '3D_DIRECT' => '3d_direct',
        '3D_TOAD' => '3d_tod',
        '2D_TOP' => '2d_top',
        '2D_BOTTOM' => '2d_bottom',
        'RUNNING_TOP' => 'run_top',
        'RUNNING_BOTTOM' => 'run_bottom',
    ];

    public function __construct(
        private readonly EscPosThermalReceiptFormatter $receiptFormatter,
        private readonly BulkBetService $bulkBets,
        private readonly DistributedLockService $lockService,
        private readonly RealMoneyGate $realMoneyGate,
    ) {}

    /**
     * @param  array<int, array{number: string, bet_type: string, amount: string|int|float}>  $entries
     * @return array{
     *     receipt_number: string|null,
     *     total_amount: string,
     *     digital_signature: string|null,
     *     escpos_base64: string|null,
     *     entries_count: int,
     *     purchased: int,
     *     replayed: int,
     *     refused: int,
     *     currency: string,
     *     tickets: list<array<string, mixed>>,
     *     refusals: list<array<string, mixed>>
     * }
     *
     * @throws AuthorizationException the caller has no such agent account
     * @throws InvalidArgumentException the sale itself is malformed (nothing was charged)
     */
    public function issuePosTickets(
        int $actorUserId,
        ?string $agentId,
        string $drawId,
        array $entries,
        string $idempotencyKey,
        string $clientIp,
    ): array {
        $this->realMoneyGate->assertOpen('bet');

        $agent = $this->agentFor($actorUserId, $agentId);
        $draw = $this->drawFor($drawId);
        [$selections, $betTypes] = $this->selectionsFrom($entries);
        $clientKey = $this->clientKeyFrom($idempotencyKey);

        // One sale at a time per agent: two terminals submitting at once would
        // otherwise race for the same wallet balance.
        return $this->lockService->runWithLock(
            sprintf('pos:agent:%s', $agent->getKey()),
            fn (): array => $this->sell($agent, $draw, $selections, $betTypes, $clientKey, $clientIp),
        );
    }

    /**
     * @param  list<BulkBetSelectionData>  $selections
     * @param  list<string>  $betTypes
     * @return array<string, mixed>
     */
    private function sell(
        Agent $agent,
        Draw $draw,
        array $selections,
        array $betTypes,
        string $clientKey,
        string $clientIp,
    ): array {
        $placement = $this->bulkBets->placeBulkBet((int) $agent->user_id, $draw, $selections, $clientKey);

        $tickets = [];
        $refusals = [];
        $receiptEntries = [];
        $total = '0.00';

        foreach ($placement->items as $item) {
            $index = (int) ($item['index'] ?? 0);
            $betType = $betTypes[$index] ?? '';
            $selection = (array) ($item['selection'] ?? []);
            $number = (string) ($selection['number'] ?? '');
            $stake = (string) ($item['stake'] ?? '0.00');

            if (in_array($item['outcome'] ?? null, ['purchased', 'replayed'], true)) {
                $tickets[] = [
                    'ticket_number' => (string) $item['ticket_number'],
                    'bet_number' => (string) $item['bet_number'],
                    'bet_type' => $betType,
                    'market' => (string) ($selection['market'] ?? ''),
                    'number' => $number,
                    'stake' => $stake,
                    'potential_payout' => $item['potential_payout'] ?? null,
                    'outcome' => (string) $item['outcome'],
                ];
                $receiptEntries[] = ['number' => $number, 'bet_type' => $betType, 'amount' => $stake];
                $total = bcadd($total, $stake, 2);

                continue;
            }

            $refusals[] = [
                'index' => $index,
                'bet_type' => $betType,
                'number' => $number,
                'stake' => $stake,
                'reason' => (string) ($item['reason'] ?? 'refused'),
            ];
        }

        $summary = [
            'total_amount' => $total,
            'purchased' => $placement->purchased,
            'replayed' => $placement->replayed,
            'refused' => $placement->refused,
            'currency' => $placement->currency,
            'tickets' => $tickets,
            'refusals' => $refusals,
        ];

        if ($tickets === []) {
            return $summary + [
                'receipt_number' => null,
                'digital_signature' => null,
                'escpos_base64' => null,
                'entries_count' => 0,
            ];
        }

        // Everything on the receipt is derived from facts that survive a retry (the
        // bets' own timestamps, the agent, the key), so a replayed sale reprints the
        // same receipt, not a new one.
        $issuedAt = $this->earliestPlacement($placement->bets);
        $receiptNumber = sprintf(
            'POS-%s-%s',
            $issuedAt->format('Ymd'),
            strtoupper(substr(hash('sha256', $agent->getKey().'|'.$clientKey), 0, 8)),
        );
        $signature = hash_hmac('sha256', implode('|', [
            $receiptNumber,
            (string) $agent->getKey(),
            (string) $draw->getKey(),
            $total,
            $issuedAt->format(DATE_ATOM),
            implode(',', array_column($tickets, 'ticket_number')),
        ]), (string) config('app.key'));

        $drawDate = $draw->scheduled_at instanceof DateTimeInterface ? $draw->scheduled_at : $issuedAt;

        $raw = $this->receiptFormatter->formatReceipt([
            'receipt_number' => $receiptNumber,
            'agent_code' => (string) ($agent->agent_code ?? $agent->getKey()),
            'agent_name' => (string) ($agent->user?->name ?? 'POS Terminal'),
            'draw_id' => (string) $draw->getKey(),
            'draw_date' => $drawDate->format('Y-m-d'),
            'entries' => $receiptEntries,
            'total_amount' => $total,
            'digital_signature' => $signature,
            'issued_at' => $issuedAt->format('Y-m-d H:i:s'),
        ]);

        Log::info('pos.tickets_issued', [
            'agent_id' => $agent->getKey(),
            'draw_id' => $draw->getKey(),
            'receipt_number' => $receiptNumber,
            'purchased' => $placement->purchased,
            'replayed' => $placement->replayed,
            'refused' => $placement->refused,
            'total_amount' => $total,
            'ip' => $clientIp,
        ]);

        return $summary + [
            'receipt_number' => $receiptNumber,
            'digital_signature' => $signature,
            'escpos_base64' => base64_encode($raw),
            'entries_count' => count($tickets),
        ];
    }

    private function agentFor(int $actorUserId, ?string $agentId): Agent
    {
        $query = Agent::query();
        $agent = ($agentId !== null && $agentId !== '')
            ? $query->whereKey($agentId)->first()
            : $query->where('user_id', $actorUserId)->first();

        // One refusal for "no such agent" and "someone else's agent": telling them
        // apart would let a caller enumerate agent ids.
        if (! $agent instanceof Agent || (int) $agent->user_id !== $actorUserId) {
            throw new AuthorizationException('This account may not issue tickets for that agent.');
        }

        if (! $agent->isActive()) {
            throw new InvalidArgumentException('This agent account is not active and cannot issue tickets.');
        }

        return $agent;
    }

    private function drawFor(string $drawId): Draw
    {
        if (preg_match('/\A\d{1,18}\z/D', $drawId) !== 1 || (int) $drawId < 1) {
            throw new InvalidArgumentException('draw_id must be a numeric draw id.');
        }

        $draw = Draw::query()->find((int) $drawId);

        if (! $draw instanceof Draw) {
            throw new InvalidArgumentException('The draw does not exist.');
        }

        return $draw;
    }

    /**
     * @param  array<int, mixed>  $entries
     * @return array{0: list<BulkBetSelectionData>, 1: list<string>}
     */
    private function selectionsFrom(array $entries): array
    {
        if ($entries === []) {
            throw new InvalidArgumentException('A sale needs at least one entry.');
        }

        $selections = [];
        $betTypes = [];

        foreach (array_values($entries) as $position => $entry) {
            $entry = (array) $entry;
            $betType = strtoupper(trim((string) ($entry['bet_type'] ?? '')));
            $market = self::MARKET_BY_BET_TYPE[$betType] ?? null;

            if ($market === null) {
                throw new InvalidArgumentException(sprintf(
                    'Entry %d: bet type "%s" cannot be sold at the POS (supported: %s).',
                    $position + 1,
                    $betType,
                    implode(', ', array_keys(self::MARKET_BY_BET_TYPE)),
                ));
            }

            $amount = trim((string) ($entry['amount'] ?? ''));

            if (preg_match('/\A\d{1,7}(\.\d{1,2})?\z/D', $amount) !== 1 || bccomp($amount, '0', 2) <= 0) {
                throw new InvalidArgumentException(sprintf(
                    'Entry %d: the amount must be a positive number with at most two decimals.',
                    $position + 1,
                ));
            }

            $selections[] = new BulkBetSelectionData(
                marketKey: $market,
                number: trim((string) ($entry['number'] ?? '')),
                stake: bcadd($amount, '0', 2),
            );
            $betTypes[] = $betType;
        }

        return [$selections, $betTypes];
    }

    private function clientKeyFrom(string $idempotencyKey): string
    {
        $key = trim($idempotencyKey);

        if (preg_match('/\A[A-Za-z0-9._:-]{8,64}\z/D', $key) !== 1) {
            throw new InvalidArgumentException('idempotency_key must be 8 to 64 characters: letters, digits and . _ : -');
        }

        // Namespaced, so a counter sale can never collide with the same user's own
        // slip placed through the player API.
        return 'pos:'.$key;
    }

    /**
     * @param  list<\App\Models\Bet>  $bets
     */
    private function earliestPlacement(array $bets): DateTimeInterface
    {
        $earliest = null;

        foreach ($bets as $bet) {
            $at = $bet->created_at;

            if ($at instanceof DateTimeInterface && ($earliest === null || $at < $earliest)) {
                $earliest = $at;
            }
        }

        return $earliest ?? new DateTimeImmutable('now');
    }
}
