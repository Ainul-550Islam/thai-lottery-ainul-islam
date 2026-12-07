<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kyc;

use App\Exceptions\AntimalwareException;
use App\Exceptions\KycCenterException;
use App\Http\Requests\Kyc\SubmitKycDocumentRequest;
use App\Models\User;
use App\Services\Kyc\Center\KycCenterContent;
use App\Services\Kyc\Center\KycCenterService;
use App\Services\Kyc\Center\KycEmailVerificationService;
use App\Services\Kyc\Center\KycSlot;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Throwable;

/*
 * KYC & Verification Center - the member pages (/kyc/*).
 *
 * Thin by design: the rules live in KycCenterService (what the account allows) and KycCenterPresenter (what the page shows),
 * the words in KycCenterContent. The JSON API (Api\V1\KycCenterApiController) reads the same three, so a page and its API twin
 * cannot disagree.
 *
 * SELF-SCOPING: the subject is always the signed-in member. No page or form carries a user id, and none is read.
 */
final class KycCenterController
{
    public function __construct(
        private readonly KycCenterService $center,
        private readonly KycEmailVerificationService $email,
    ) {}

    public function index(Request $request): View
    {
        $user = $this->member($request);

        return view('kyc.center.index', [
            'kyc' => $this->center->snapshot($user, true),
            'email' => $this->email->status($user),
            'emailFlash' => $request->session()->get('kyc_email'),
        ]);
    }

    public function progress(Request $request): View
    {
        $user = $this->member($request);
        $kyc = $this->center->snapshot($user, false);
        $email = $this->email->status($user);

        $steps = [];

        foreach (KycCenterContent::progressSteps($email['mode']) as $i => $def) {
            $actions = [];

            foreach ($def['actions'] as $action) {
                if ($action['kind'] === 'email') {
                    $actions[] = ['kind' => 'email', 'label' => $action['label'], 'url' => route('kyc.email.send'), 'available' => $email['can_send']];

                    continue;
                }

                $actions[] = ['kind' => 'page', 'label' => $action['label'], 'url' => Route::has($action['route']) ? route($action['route']) : null];
            }

            $steps[] = $def + ['state' => $kyc['steps'][$i]['state'] ?? 'todo', 'actions' => $actions];
        }

        return view('kyc.center.progress', [
            'kyc' => $kyc,
            'steps' => $steps,
            'emailFlash' => $request->session()->get('kyc_email'),
        ]);
    }

    /** Government ID / Proof of Address / Selfie with ID: one view, three routes (the slot is the route's default). */
    public function slot(Request $request, string $slot): View
    {
        $kycSlot = KycSlot::tryFrom($slot) ?? abort(404);
        $kyc = $this->center->snapshot($this->member($request), false);
        $limits = (array) $kyc['limits'];

        // A selfie is a photo: its file picker does not offer PDF.
        $accept = $kycSlot->imagesOnly() ? '.jpg,.jpeg,.png,.webp' : (string) ($limits['accept'] ?? '');

        return view('kyc.center.slot', [
            'kyc' => $kyc,
            'slot' => $kycSlot,
            'doc' => $kyc['docs'][$kycSlot->value],
            'types' => $kyc['types'][$kycSlot->value] ?? [],
            'uploadUrl' => $kyc['actions']['upload'][$kycSlot->value] ?? null,
            'accept' => $accept,
            'uploadsEnabled' => $this->center->uploadsEnabled(),
        ]);
    }

    public function reviewStatus(Request $request): View
    {
        $kyc = $this->center->snapshot($this->member($request), false);
        $hours = (int) ($kyc['limits']['review_hours'] ?? 0);

        $documents = [];
        $next = null;

        foreach (KycSlot::cases() as $slot) {
            $doc = $kyc['docs'][$slot->value];

            $documents[] = [
                'slot' => $slot,
                'doc' => $doc,
                'timeline' => KycCenterContent::reviewTimeline($doc['status'], (string) $doc['uploaded_at']),
            ];

            if ($next === null && in_array($doc['status'], ['none', 'rejected'], true) && isset($kyc['actions']['upload'][$slot->value])) {
                $next = ['slot' => $slot, 'reupload' => $doc['status'] === 'rejected'];
            }
        }

        return view('kyc.center.review-status', [
            'kyc' => $kyc,
            'headline' => KycCenterContent::reviewHeadline((string) $kyc['state'], $hours),
            'documents' => $documents,
            'next' => $next,
        ]);
    }

    public function requirements(Request $request): View
    {
        $kyc = $this->center->snapshot($this->member($request), false);
        $limits = (array) $kyc['limits'];

        return view('kyc.center.requirements', [
            'general' => KycCenterContent::generalRequirements(['max_mb' => (int) ($limits['max_mb'] ?? 0), 'formats' => (array) ($limits['formats'] ?? [])]),
            'accepted' => KycCenterContent::acceptedDocuments(),
            'guidelines' => KycCenterContent::photoGuidelines(),
            'privacy' => KycCenterContent::privacyNote(),
        ]);
    }

    public function activity(Request $request): View
    {
        return view('kyc.center.activity', [
            'kyc' => $this->center->snapshot($this->member($request), false),
        ]);
    }

    public function accessStatus(Request $request): View
    {
        return view('kyc.center.access-status', [
            'kyc' => $this->center->snapshot($this->member($request), true),
        ]);
    }

    public function support(Request $request): View
    {
        $kyc = $this->center->snapshot($this->member($request), false);
        $hours = (int) ($kyc['limits']['review_hours'] ?? 0);

        $channels = [];

        foreach (KycCenterContent::supportChannels() as $channel) {
            // A route this project does not have gives no link, never a made-up one.
            $channels[] = $channel + ['url' => Route::has($channel['route']) ? route($channel['route']) : null];
        }

        return view('kyc.center.support', [
            'kyc' => $kyc,
            'channels' => $channels,
            'faq' => KycCenterContent::faq($hours),
        ]);
    }

    /**
     * One document of a slot (and the back of a card). Validation is the form request's; what the account allows is the service's.
     */
    public function upload(SubmitKycDocumentRequest $request, string $slot): RedirectResponse
    {
        $kycSlot = KycSlot::tryFrom($slot) ?? abort(404);
        $user = $this->member($request);
        $front = $request->file('document');
        $back = $request->file('document_back');

        if (! $front instanceof UploadedFile) {
            // Validation guarantees a file; this only narrows the type.
            return $this->refused($kycSlot, (string) __('kyc_center.errors.choose_file'));
        }

        try {
            $this->center->submit(
                $user,
                $kycSlot,
                (string) $request->validated('document_type'),
                $front,
                $back instanceof UploadedFile ? $back : null,
                $request->ip(),
            );
        } catch (KycCenterException $e) {
            return $this->refused($kycSlot, $e->getMessage());
        } catch (AntimalwareException $e) {
            // The code is a stable identifier; the file, its name and the scanner's signature reach neither the log nor the member.
            Log::warning('kyc_center.upload_refused_by_scanner', ['user_id' => $user->getKey(), 'slot' => $kycSlot->value, 'code' => $e->errorCode()]);

            return $this->refused($kycSlot, (string) match ($e->errorCode()) {
                'antimalware_infected' => __('kyc_center.errors.scan_infected'),
                'antimalware_file_too_large' => __('kyc_center.errors.scan_too_large'),
                default => __('kyc_center.errors.scan_unavailable'),
            });
        } catch (InvalidArgumentException $e) {
            // The storage layer's own wording is technical; the member gets the sentence the verification page already uses.
            Log::info('kyc_center.upload_storage_refused', [
                'user_id' => $user->getKey(),
                'slot' => $kycSlot->value,
                'exception' => $e::class,
                'at' => basename($e->getFile()).':'.$e->getLine(),
            ]);

            return $this->refused($kycSlot, $this->invalidFileText());
        }

        return redirect()->route($kycSlot->pageRoute())->with('kyc_upload', 'submitted');
    }

    /** The "Send verification email" button. Never claims a mail that was not handed over. */
    public function emailSend(Request $request): RedirectResponse
    {
        try {
            $result = $this->email->send($this->member($request));
        } catch (Throwable $e) {
            report($e);

            return redirect()->route('kyc.index')->with('kyc_email', 'failed');
        }

        return redirect()->route('kyc.index')->with('kyc_email', $result);
    }

    private function refused(KycSlot $slot, string $message): RedirectResponse
    {
        return redirect()->route($slot->pageRoute())->withErrors(['document' => $message]);
    }

    private function invalidFileText(): string
    {
        $key = 'account_services.verification_error_invalid_file';
        $text = (string) trans($key);

        return $text !== $key ? $text : (string) __('kyc_center.errors.invalid_file');
    }

    private function member(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
