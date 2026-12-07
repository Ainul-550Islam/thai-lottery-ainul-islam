<?php

declare(strict_types=1);

namespace App\Console\Commands\Kyc;

use App\Enums\KycStatus;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Repairs users.kyc_status after the identity-only rule.
 *
 * Before the fix, reviewing ANY document (a proof of address, a selfie) wrote that document's verdict into users.kyc_status, so a
 * member could read "verified" with no identity document, or "rejected" after a selfie was refused. This re-derives the value
 * with User::kycStatus() (identity documents only) and corrects the rows that differ.
 *
 *   php artisan kyc:resync-user-status            dry run: lists the users that would change (ids only, no personal data)
 *   php artisan kyc:resync-user-status --write    applies it
 *
 * The write is a plain query update: no model events, so no "your KYC status changed" notification is sent to anyone.
 */
final class ResyncUserKycStatusCommand extends Command
{
    protected $signature = 'kyc:resync-user-status {--write : Apply the corrections (default is a dry run)}';

    protected $description = 'Re-derive users.kyc_status from identity documents only (dry run unless --write)';

    public function handle(): int
    {
        $write = (bool) $this->option('write');
        $seen = 0;
        $changed = 0;

        User::query()->whereHas('kycDocuments')->chunkById(200, function ($users) use ($write, &$seen, &$changed): void {
            foreach ($users as $user) {
                $seen++;
                $derived = $user->kycStatus();
                $current = $user->kyc_status instanceof KycStatus ? $user->kyc_status->value : (string) $user->kyc_status;

                if ($current === $derived->value) {
                    continue;
                }

                $changed++;
                $this->line(sprintf('user #%d: %s -> %s', (int) $user->getKey(), $current === '' ? '(empty)' : $current, $derived->value));

                if ($write) {
                    User::query()->whereKey($user->getKey())->update(['kyc_status' => $derived->value]);
                }
            }
        });

        $this->info(sprintf('%d member(s) with documents checked, %d %s.', $seen, $changed, $write ? 'corrected' : 'would change (dry run, nothing written)'));

        return self::SUCCESS;
    }
}
