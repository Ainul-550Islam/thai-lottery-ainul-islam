<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One bet's rehearsed outcome inside a settlement preview.
 *
 * Records the obligation settlement WOULD create for this bet — selections
 * evaluated, winners found, exact stake and simulated prize — so an operator
 * can reconcile the rehearsal against the later real run. Writing this row
 * is the only write a preview ever makes for a bet.
 */
class SettlementPreviewBet extends Model
{
    protected $table = 'settlement_preview_bets';

    protected $guarded = ['*'];

    /**
     * The row's identity - which preview, which bet - and nothing else.
     *
     * ChunkedSettlementPreviewService finds-or-creates the row with
     * firstOrNew(['settlement_preview_id' => ..., 'bet_id' => ...]), which mass-assigns exactly these
     * two keys, and then forceFill()s every other column. With everything guarded, that mass
     * assignment threw MassAssignmentException outside production (the app turns
     * preventSilentlyDiscardingAttributes on there) and, in production, silently dropped both keys, so
     * the first preview chunk could not be written at all. Fillable wins over the '*' guard for these two
     * keys only: every other attribute is still guarded, so the strictness this model was written with is
     * unchanged.
     *
     * @var list<string>
     */
    protected $fillable = [
        'settlement_preview_id',
        'bet_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'selections_evaluated' => 'integer',
            'winning_selections' => 'integer',
            'stake' => 'decimal:2',
            'simulated_prize' => 'decimal:2',
            'is_winner' => 'boolean',
        ];
    }

    /** @return BelongsTo<SettlementPreview, $this> */
    public function preview(): BelongsTo
    {
        return $this->belongsTo(SettlementPreview::class, 'settlement_preview_id');
    }
}
