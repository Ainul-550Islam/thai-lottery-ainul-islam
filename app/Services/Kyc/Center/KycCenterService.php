<?php

declare(strict_types=1);

namespace App\Services\Kyc\Center;

use App\Enums\AuditAction;
use App\Enums\KycDocumentType;
use App\Enums\KycStatus;
use App\Exceptions\KycCenterException;
use App\Models\AuditLog;
use App\Models\KycDocument;
use App\Models\User;
use App\Services\Compliance\RealMoneyGate;
use App\Services\Verification\DocumentStorageService;
use App\Services\Withdrawal\WithdrawalKycGateService;
use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/*
 * KYC & Verification Center - the one service behind the member pages (/kyc/*) and the JSON API (/api/v1/kyc/center/*).
 *
 *   snapshot($user, $withAccess)   the page state: documents per slot, state, progress, history, limits, what verification unlocks
 *   submit(...)                    put one document (and the back of a card) into a slot
 *   limits()                       the real upload limits (the same ones DocumentUploadRule and DocumentStorageService enforce)
 *
 * It adds no second verification lane. A document goes through the platform's existing private storage
 * (Verification\DocumentStorageService: content-type sniffing, malware scan, integrity read-back, server-made object key) and
 * becomes an ordinary kyc_documents row with status `pending`; staff decide it with the existing tools (Filament /
 * KycDocumentService / KycVerificationService). Which slot a row belongs to, which side of a card it is and which front/back pair
 * it is part of are the row's own columns `slot`, `side`, `pair_id` (migration 2026_12_05_000100). Rows made by the older lanes
 * (POST /api/v1/kyc/upload, the member verification page) have no slot until the migration's backfill or until read here: a row
 * without a slot is placed by its document type, so it shows up in the Center either way.
 *
 * What the rules of the page are (state, steps, percent, what "approved" means) lives in KycCenterPresenter, which is pure.
 * This class only collects facts and enforces what depends on the account: uploads on/off, one live document per slot.
 */
final class KycCenterService
{
    /** Extension => label printed to the member. `jpeg` and `jpg` are one format on screen. */
    private const FORMAT_LABELS = ['jpg' => 'JPG', 'jpeg' => 'JPG', 'png' => 'PNG', 'webp' => 'WEBP', 'pdf' => 'PDF'];

    public function __construct(
        private readonly DocumentStorageService $storage,
        private readonly KycCenterPresenter $presenter,
        private readonly KycEmailVerificationService $email,
    ) {}

    public function uploadsEnabled(): bool
    {
        return (bool) config('kyc_center.uploads_enabled', true);
    }

    /**
     * What a member may upload, from the platform's own settings (config/account_verification.php), never from a constant here.
     *
     * @return array{max_mb: int, formats: list<string>, accept: string, review_hours: int|null}
     */
    public function limits(): array
    {
        $allowed = array_map('strtolower', array_filter((array) config('account_verification.uploads.allowed_mimes', ['pdf', 'jpg', 'jpeg', 'png', 'webp']), 'is_string'));
        $extensions = array_values(array_filter(array_keys(self::FORMAT_LABELS), static fn (string $ext): bool => in_array($ext, $allowed, true)));
        $hours = (int) config('kyc_center.review_hours', 0);

        return [
            'max_mb' => intdiv(max(0, (int) config('account_verification.uploads.max_file_kb', 10240)), 1024),
            'formats' => array_values(array_unique(array_map(static fn (string $ext): string => self::FORMAT_LABELS[$ext], $extensions))),
            'accept' => implode(',', array_map(static fn (string $ext): string => '.'.$ext, $extensions)),
            // Printed only when the product promised a review time (KYC_REVIEW_HOURS). No default is invented.
            'review_hours' => $hours > 0 ? $hours : null,
        ];
    }

    /**
     * The state of the Center for one member.
     *
     * @param  bool  $withAccess  also ask the gates what depends on verification (a few cheap reads); the history and API-only reads leave it out
     * @return array<string, mixed> see KycCenterPresenter::present() for the keys
     */
    public function snapshot(User $user, bool $withAccess = true): array
    {
        $kyc = $this->presenter->present([
            'now' => $this->now(),
            'email_verified' => $user->hasVerifiedEmail(),
            'email_step' => $this->email->mode(),
            'show_reason' => (bool) config('kyc_center.show_rejection_reason', false),
            'documents' => $this->documentRows($user),
            'types' => $this->types(),
            'upload_urls' => $this->uploadUrls(),
            'limits' => $this->limits(),
            'activity_limit' => max(1, (int) config('kyc_center.activity_limit', 50)),
            'support_24_7' => (bool) config('kyc_center.support_24_7', false),
        ]);

        if ($withAccess) {
            $kyc['access'] = $this->access($user, $kyc);
        }

        return $kyc;
    }

    /**
     * Put one document into a slot. Returns the stored front document.
     *
     * Refusals that depend on the account are KycCenterException (uploads off, slot already under review or approved, wrong type for
     * the slot, missing back of a card, a non-photo in the selfie slot). File problems are the storage layer's
     * InvalidArgumentException / AntimalwareException, which the caller maps to its own wording; nothing is stored in that case.
     *
     * Concurrent uploads of the same member are serialised on the member's row, so two requests cannot both fill one slot.
     *
     * @throws KycCenterException
     */
    public function submit(
        User $user,
        KycSlot $slot,
        string $documentType,
        UploadedFile $front,
        ?UploadedFile $back = null,
        ?string $ipAddress = null,
    ): KycDocument {
        if (! $this->uploadsEnabled()) {
            throw KycCenterException::uploadsDisabled();
        }

        $type = KycDocumentType::tryFrom($documentType);

        if ($type === null || ! $slot->accepts($type)) {
            throw KycCenterException::typeNotForSlot();
        }

        if ($slot->needsBack($type) && ! $back instanceof UploadedFile) {
            throw KycCenterException::backRequired();
        }

        // A back side is only meaningful for a card; for anything else it is ignored, never stored.
        $back = $slot->needsBack($type) ? $back : null;

        if ($slot->imagesOnly()) {
            foreach (array_filter([$front, $back]) as $file) {
                if (! $this->isPhoto($file)) {
                    throw KycCenterException::imageRequired();
                }
            }
        }

        /** @var list<KycDocument> $created */
        $created = [];

        try {
            return DB::transaction(function () use ($user, $slot, $type, $front, $back, $ipAddress, &$created): KycDocument {
                // Serialise this member's uploads: the check below and the writes after it are one decision.
                User::query()->whereKey($user->getKey())->lockForUpdate()->first();

                $status = (string) ($this->snapshotDocs($user)[$slot->value]['status'] ?? 'none');

                if (in_array($status, ['under_review', 'approved'], true)) {
                    throw KycCenterException::slotLocked($status);
                }

                $pairId = $back instanceof UploadedFile ? (string) Str::uuid() : null;

                $frontDocument = $this->storage->store($user, $type, $front, null, $ipAddress);
                $created[] = $frontDocument;
                $this->mark($frontDocument, $slot, 'front', $pairId);

                if ($back instanceof UploadedFile) {
                    $backDocument = $this->storage->store($user, $type, $back, null, $ipAddress);
                    $created[] = $backDocument;
                    $this->mark($backDocument, $slot, 'back', $pairId);
                }

                AuditLog::create([
                    'user_id' => $user->getKey(),
                    'action' => AuditAction::Create,
                    'auditable_type' => KycDocument::class,
                    'auditable_id' => $frontDocument->getKey(),
                    'ip_address' => $ipAddress,
                    'metadata' => [
                        'action_type' => 'kyc_center_document_submitted',
                        'slot' => $slot->value,
                        'document_type' => $type->value,
                        'document_id' => $frontDocument->getKey(),
                        'with_back' => $back instanceof UploadedFile,
                    ],
                ]);

                return $frontDocument;
            });
        } catch (Throwable $e) {
            // The rows were rolled back with the transaction; the files they pointed at must not stay behind on the private disk.
            foreach ($created as $document) {
                $this->forgetFile($document);
            }

            throw $e;
        }
    }

    /*
    |----------------------------------------------------------------------
    | Collecting the facts
    |----------------------------------------------------------------------
    */

    /** @return array<string, list<array{value: string, label: string, needs_back: bool}>> */
    private function types(): array
    {
        $types = [];

        foreach (KycSlot::cases() as $slot) {
            $types[$slot->value] = $slot->types();
        }

        return $types;
    }

    /**
     * Where each slot's file is sent from the member page. Empty while uploads are switched off: no slot then offers an upload.
     *
     * @return array<string, string>
     */
    private function uploadUrls(): array
    {
        if (! $this->uploadsEnabled()) {
            return [];
        }

        $urls = [];

        foreach (KycSlot::cases() as $slot) {
            $urls[$slot->value] = route('kyc.upload', ['slot' => $slot->value], false);
        }

        return $urls;
    }

    /**
     * The member's own documents as plain rows for the presenter. Soft-deleted rows are not evidence and are not read.
     *
     * @return list<array<string, mixed>>
     */
    private function documentRows(User $user): array
    {
        return KycDocument::query()
            ->where('user_id', $user->getKey())
            ->orderByDesc('id')
            ->limit(300)
            ->get()
            ->map(static function (KycDocument $d): array {
                $status = $d->status instanceof KycStatus ? $d->status->value : (string) $d->status;

                return [
                    'id' => (int) $d->getKey(),
                    'type' => $d->document_type instanceof KycDocumentType ? $d->document_type->value : (string) $d->document_type,
                    'status' => $status,
                    'filename' => (string) $d->original_filename,
                    'submitted_at' => $d->submitted_at ?? $d->created_at,
                    // A refusal that came from the document lane did not stamp verified_at; the row's last change is then the decision.
                    'decided_at' => $d->verified_at ?? ($status === KycStatus::Rejected->value ? $d->updated_at : null),
                    'expires_at' => $d->expires_at,
                    'reason' => $d->rejection_reason,
                    'slot' => $d->slot,
                    'side' => $d->side,
                    'pair_id' => $d->pair_id,
                ];
            })
            ->all();
    }

    /**
     * Just the per-slot documents (used inside the upload transaction, where the history and gates are not needed).
     *
     * @return array<string, array<string, mixed>>
     */
    private function snapshotDocs(User $user): array
    {
        $state = $this->presenter->present([
            'now' => $this->now(),
            'documents' => $this->documentRows($user),
            'types' => $this->types(),
        ]);

        return (array) $state['docs'];
    }

    private function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface(now());
    }

    /*
    |----------------------------------------------------------------------
    | What depends on verification
    |----------------------------------------------------------------------
    */

    /**
     * One row per thing the platform really gates on KYC. Each row is the answer of the gate itself (the same service the
     * request path calls), not a copy of its rule. A gate that cannot answer leaves its row out: nothing is invented.
     *
     * state: unlocked | pending (a document is under review) | locked | unavailable (the platform cannot do it at all right now,
     * so verifying would change nothing).
     *
     * @param  array<string, mixed>  $kyc
     * @return list<array{key: string, label: string, state: string, note: string}>
     */
    private function access(User $user, array $kyc): array
    {
        $reviewing = in_array('under_review', array_column((array) $kyc['docs'], 'status'), true);
        $rows = [];

        $add = function (string $key, string $label, string $note, callable $state) use (&$rows, $reviewing): void {
            try {
                $answer = $state();
            } catch (Throwable $e) {
                report($e);

                return;
            }

            // $answer: true = open, false = closed for want of verification, or [state, note] to override.
            if (is_array($answer)) {
                [$stateWord, $note] = $answer;
            } else {
                $stateWord = $answer === true ? 'unlocked' : ($reviewing ? 'pending' : 'locked');
            }

            $rows[] = ['key' => $key, 'label' => $label, 'state' => (string) $stateWord, 'note' => (string) $note];
        };

        $moneyOpen = static fn (): bool => app(RealMoneyGate::class)->isOpen();

        $add('withdrawals', 'Withdrawals', 'Larger withdrawals need a verified identity.', function () use ($user, $moneyOpen) {
            if (! $moneyOpen()) {
                return ['unavailable', 'Withdrawals are not open on this platform right now.'];
            }

            $gate = app(WithdrawalKycGateService::class);

            if (! $gate->isEnabled()) {
                return ['unlocked', 'Withdrawals do not need a verified identity right now.'];
            }

            return $gate->kycStandingFor((int) $user->getKey())['state'] === 'verified';
        });

        $add('wallet_conversion', 'Wallet conversion', 'Converting your wallet balance needs a verified identity.', function () use ($user) {
            if (! (bool) config('conversions.enabled', true)) {
                return ['unavailable', 'Wallet conversion is not available right now.'];
            }

            // The conversion gate counts any live (not soft-deleted, not lapsed) verified document.
            return KycDocument::query()
                ->where('user_id', $user->getKey())
                ->where('status', KycStatus::Verified->value)
                ->where(static fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->exists();
        });

        $add('prize_claims', 'Prize claims', 'Claiming a prize needs a verified identity.', function () use ($user, $moneyOpen) {
            if (! $moneyOpen()) {
                return ['unavailable', 'Prize claims are not open on this platform right now.'];
            }

            return $user->kycStatus()->isVerified();
        });

        return $rows;
    }

    /*
    |----------------------------------------------------------------------
    | Storage helpers
    |----------------------------------------------------------------------
    */

    /**
     * Stamp a freshly stored row with its place in the Center. The columns are authoritative.
     *
     * `metadata.kyc_center` carries the same three values as a mirror, written once here and never read by this class: the
     * JSON API's feature tests (KycCenterApiTest) assert it. Drop the mirror together with those two assertions when convenient.
     */
    private function mark(KycDocument $document, KycSlot $slot, string $side, ?string $pairId): void
    {
        $metadata = is_array($document->metadata) ? $document->metadata : [];
        $metadata['kyc_center'] = ['slot' => $slot->value, 'side' => $side, 'pair_id' => $pairId];

        $document->forceFill([
            'slot' => $slot->value,
            'side' => $side,
            'pair_id' => $pairId,
            'metadata' => $metadata,
        ])->save();
    }

    /** A selfie must really be a picture: look at the bytes, not at the name the client gave the file. */
    private function isPhoto(UploadedFile $file): bool
    {
        $path = $file->getRealPath();

        if ($path === false || ! is_readable($path)) {
            return false;
        }

        $info = @getimagesize($path);

        return $info !== false && in_array($info['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true);
    }

    private function forgetFile(KycDocument $document): void
    {
        try {
            $meta = is_array($document->metadata) ? $document->metadata : [];
            $disk = (string) ($meta['storage_disk'] ?? config('account_verification.storage.disk', 'local'));

            if ($document->file_path !== '') {
                Storage::disk($disk)->delete((string) $document->file_path);
            }
        } catch (Throwable $e) {
            // Cleanup is best-effort; the upload already failed and that is what the member is told.
            report($e);
        }
    }
}
