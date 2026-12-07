<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * KYC & Verification Center: where a document sits in the Center.
 *
 *   slot     identity | address | selfie   which of the three places the member put it in
 *   side     front | back                   a National ID / Driver's License is two files: the front decides, the back rides along
 *   pair_id  uuid shared by a front and its back (null for a single-file document)
 *
 * All three are nullable: a row from the older upload lanes simply has none, and the Center then places it by its document
 * type. The backfill below does that placement once for rows that exist today, so reports can filter on `slot` without
 * the Center's code. It touches only rows whose `slot` is still empty, never a row the Center already stamped, and it
 * never changes `status`, files or anything a reviewer decided.
 *
 * Idempotent: every step checks first, so re-running (or rolling back on a database that never had the columns) is safe.
 */
return new class extends Migration
{
    private const INDEX = 'kyc_documents_user_slot_idx';

    /** slot => document_type values that belong to it (the same table as App\Services\Kyc\Center\KycSlot, frozen here on purpose). */
    private const BACKFILL = [
        'identity' => ['passport', 'national_id', 'driving_license'],
        'address' => ['proof_of_address'],
        'selfie' => ['selfie'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('kyc_documents')) {
            return;
        }

        Schema::table('kyc_documents', function (Blueprint $table): void {
            if (! Schema::hasColumn('kyc_documents', 'slot')) {
                $table->string('slot', 16)->nullable()->after('document_type');
            }

            if (! Schema::hasColumn('kyc_documents', 'side')) {
                $table->string('side', 8)->nullable()->after('slot');
            }

            if (! Schema::hasColumn('kyc_documents', 'pair_id')) {
                $table->string('pair_id', 36)->nullable()->after('side');
            }
        });

        if (! Schema::hasIndex('kyc_documents', self::INDEX)) {
            Schema::table('kyc_documents', function (Blueprint $table): void {
                // "this member's documents of a slot, newest first": every Center page and the upload check.
                $table->index(['user_id', 'slot', 'submitted_at'], self::INDEX);
            });
        }

        foreach (self::BACKFILL as $slot => $types) {
            DB::table('kyc_documents')
                ->whereNull('slot')
                ->whereIn('document_type', $types)
                ->update(['slot' => $slot, 'side' => 'front']);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('kyc_documents')) {
            return;
        }

        if (Schema::hasIndex('kyc_documents', self::INDEX)) {
            Schema::table('kyc_documents', function (Blueprint $table): void {
                $table->dropIndex(self::INDEX);
            });
        }

        $drop = array_values(array_filter(
            ['slot', 'side', 'pair_id'],
            static fn (string $column): bool => Schema::hasColumn('kyc_documents', $column),
        ));

        if ($drop !== []) {
            Schema::table('kyc_documents', function (Blueprint $table) use ($drop): void {
                $table->dropColumn($drop);
            });
        }
    }
};
