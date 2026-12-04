<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\FinancialException;
use App\Models\User;
use App\Services\Compliance\MoneyShutdownControlService;
use App\Services\Compliance\RealMoneyEnforcement;
use App\Services\Compliance\RealMoneyGate;
use Illuminate\Console\Command;

/**
 * The operator's way to read, open and close the runtime money operation control.
 *
 * Why it exists: the control is closed by default and, until now, nothing could open it, so enforcing it would
 * have made real money impossible to switch on. Why it is a console command and nothing else: opening a halt
 * latch must be a deliberate act by a named administrator at a shell, never something a request handler can do
 * (MoneyShutdownControlTest fails if any file under app/Http or routes/ mentions the control service).
 *
 * Every change is attributed to an administrator and carries a reason; both are written by the service itself,
 * which also refuses a non-administrator, an empty reason and a stale revision.
 *
 *   php artisan money:control status
 *   php artisan money:control open  --actor=ops@example.com --reason="Licence confirmed, go-live approved"
 *   php artisan money:control close --actor=ops@example.com --reason="Incident 1234: halting money"
 *
 * Opening the control does NOT by itself let money move: the master switch, the licence and the other
 * enforced checks must all pass as well. `status` says which of them still refuse.
 */
final class MoneyControlCommand extends Command
{
    protected $signature = 'money:control
        {action=status : status, open or close}
        {--actor= : Email or numeric id of the administrator who takes the action}
        {--reason= : Why the control is changed - kept in the audit trail}
        {--revision= : Revision you last read; the change is refused if the control moved since}
        {--force : Do not ask for confirmation}
        {--json : Print the status as JSON}';

    protected $description = 'Read, open or close the audited runtime money operation control (console only).';

    public function handle(
        MoneyShutdownControlService $control,
        RealMoneyEnforcement $enforcement,
        RealMoneyGate $gate,
    ): int {
        $action = strtolower(trim((string) $this->argument('action')));

        if (! in_array($action, ['status', 'open', 'close'], true)) {
            $this->error('Unknown action ['.$action.']. Use status, open or close.');

            return self::INVALID;
        }

        if ($action === 'status') {
            return $this->showStatus($control, $enforcement, $gate);
        }

        $actor = $this->resolveActor((string) $this->option('actor'));

        if ($actor === null) {
            $this->error('--actor must be the email or the numeric id of an existing administrator.');

            return self::FAILURE;
        }

        $reason = trim((string) $this->option('reason'));

        if ($reason === '') {
            $this->error('--reason is required: the audit trail is the only record of why money stopped or resumed.');

            return self::FAILURE;
        }

        $revisionOption = $this->option('revision');

        if ($revisionOption !== null && $revisionOption !== '' && ! ctype_digit((string) $revisionOption)) {
            $this->error('--revision must be a whole number.');

            return self::FAILURE;
        }

        $revision = ($revisionOption !== null && $revisionOption !== '') ? (int) $revisionOption : null;

        if ($action === 'open' && ! $this->confirmOpening($enforcement, $gate)) {
            $this->warn('Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $result = $action === 'open'
                ? $control->open($actor, $reason, $revision)
                : $control->close($actor, $reason, $revision);
        } catch (FinancialException $e) {
            $this->error('Refused ['.($e->errorCode() ?? 'unknown').']: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('The runtime money control is now '.strtoupper((string) ($result['state'] ?? '?')).'.');

        return $this->showStatus($control, $enforcement, $gate);
    }

    private function showStatus(
        MoneyShutdownControlService $control,
        RealMoneyEnforcement $enforcement,
        RealMoneyGate $gate,
    ): int {
        $status = $control->status();
        $licence = $enforcement->licenceBlocker();

        $report = [
            'runtime_control' => $status,
            'master_switch_open' => $gate->isOpen(),
            'enforcement' => [
                'mode' => $enforcement->mode(),
                'production' => $enforcement->isProduction(),
                'applies' => $enforcement->enforcing(),
            ],
            'licence' => ['valid' => $licence === null, 'finding' => $licence],
            'money_can_move' => $gate->isOpen()
                && $status['permits_money'] === true
                && $licence === null
                && $enforcement->enforcing(),
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line('Runtime money control : '.strtoupper((string) $status['state']).' (revision '.($status['revision'] ?? 'none').')');
        $this->line('  storage readable     : '.($status['storage_available'] ? 'yes' : 'NO - treated as closed'));

        if (($status['changed_at'] ?? null) !== null) {
            $this->line('  last change          : '.$status['changed_at'].' by user #'.($status['changed_by_user_id'] ?? '?').' - '.($status['reason'] ?? ''));
        }

        $this->line('Master switch           : '.($gate->isOpen() ? 'open (REAL_MONEY_ENABLED=true)' : 'CLOSED (REAL_MONEY_ENABLED is not exactly true)'));
        $this->line('Licence and control     : '.($enforcement->enforcing()
            ? 'enforced ('.($enforcement->isProduction() ? 'production' : 'REAL_MONEY_ENFORCEMENT=enforce').')'
            : 'NOT enforced here (only production, or REAL_MONEY_ENFORCEMENT=enforce, enforces them)'));
        $this->line('Licence                 : '.($licence === null ? 'valid for the configured country' : 'NOT valid - '.$licence));
        $this->line('Money can move now      : '.($report['money_can_move'] ? 'yes' : 'NO'));

        return self::SUCCESS;
    }

    private function confirmOpening(RealMoneyEnforcement $enforcement, RealMoneyGate $gate): bool
    {
        if ($this->option('force')) {
            return true;
        }

        if (! $gate->isOpen()) {
            $this->warn('The master switch (REAL_MONEY_ENABLED) is still closed: opening the control alone moves no money.');
        }

        $licence = $enforcement->licenceBlocker();

        if ($licence !== null) {
            $this->warn('Note: '.$licence.'. Money stays refused until that is fixed.');
        }

        return $this->confirm('Open the runtime money control? This is recorded against the administrator you named.', false);
    }

    private function resolveActor(string $value): ?User
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        return ctype_digit($value)
            ? User::query()->find((int) $value)
            : User::query()->where('email', $value)->first();
    }
}
