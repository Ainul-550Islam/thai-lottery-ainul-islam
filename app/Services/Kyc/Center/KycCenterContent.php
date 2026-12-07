<?php

declare(strict_types=1);

namespace App\Services\Kyc\Center;

/*
 * Every sentence of the KYC & Verification Center that is not a label of a field, in ONE place.
 *
 * The member pages (Blade) and the JSON API (KycCenterApiPresenter) both read this class, so a page and its API twin print
 * the same words. Pure on purpose: no config(), no route(), no clock, no database. Numbers that come from the product
 * (upload size, formats, review hours) are passed in; nothing is promised that the caller did not pass:
 *
 *  - no review time is printed unless `$hours` > 0 (KYC_REVIEW_HOURS),
 *  - nothing here mentions a licence, a bank or a payout.
 */
final class KycCenterContent
{
    /**
     * The "what we need" list of the Requirements page.
     *
     * @param  array{max_mb?: int, formats?: list<string>}  $limits
     * @return list<string>
     */
    public static function generalRequirements(array $limits): array
    {
        $lines = ['Clear & valid documents', 'Your face must be visible', 'All information must match'];

        $maxMb = (int) ($limits['max_mb'] ?? 0);
        if ($maxMb > 0) {
            $lines[] = 'File size: Max '.$maxMb.'MB each';
        }

        $formats = array_values(array_filter((array) ($limits['formats'] ?? []), 'is_string'));
        if ($formats !== []) {
            $lines[] = 'Supported formats: '.implode(', ', $formats);
        }

        return $lines;
    }

    /**
     * @return list<array{slot: string, title: string, documents: list<string>}>
     */
    public static function acceptedDocuments(): array
    {
        return [
            ['slot' => 'identity', 'title' => 'Government ID', 'documents' => ['Passport', 'National ID', "Driver's License"]],
            ['slot' => 'address', 'title' => 'Proof of Address', 'documents' => ['Utility Bill', 'Bank Statement', 'Official Document']],
            ['slot' => 'selfie', 'title' => 'Selfie with ID', 'documents' => ['A selfie of you holding your ID card', 'Your face and the ID both clearly visible']],
        ];
    }

    /**
     * @return list<array{kind: string, text: string}> kind is `ok` (do this) or `no` (do not)
     */
    public static function photoGuidelines(): array
    {
        return [
            ['kind' => 'ok', 'text' => 'Place the document on a flat, plain surface in good light.'],
            ['kind' => 'ok', 'text' => 'Keep the whole document inside the frame, all four corners visible.'],
            ['kind' => 'ok', 'text' => 'Make sure every word and your photo are sharp and readable.'],
            ['kind' => 'no', 'text' => 'Do not use filters, edits, crops or screenshots.'],
            ['kind' => 'no', 'text' => 'Do not let glare, shadows or fingers cover any detail.'],
            ['kind' => 'no', 'text' => 'Do not upload expired or damaged documents.'],
        ];
    }

    public static function privacyNote(): string
    {
        return 'Your documents are kept on private storage and can be opened only by authorised staff.';
    }

    /**
     * The headline of the Review Status page for the overall state (none | in_progress | pending | approved | rejected).
     *
     * @return array{title: string, text: string}
     */
    public static function reviewHeadline(string $state, int $hours): array
    {
        return match ($state) {
            'in_progress' => [
                'title' => 'Verification in progress',
                'text' => 'Some of your documents are in. Upload the remaining ones to complete verification.',
            ],
            'pending' => [
                'title' => 'Your documents are under review',
                'text' => $hours > 0
                    ? 'Our team is reviewing your documents. You will be notified within '.$hours.' hours.'
                    : 'Our team is reviewing your documents. You will be notified when a decision is made.',
            ],
            'approved' => [
                'title' => 'Your identity is verified',
                'text' => 'All your documents are approved. The Account Access page shows what depends on verification.',
            ],
            'rejected' => [
                'title' => 'A document needs your attention',
                'text' => 'At least one document could not be accepted. Open it below to see its status and upload a new file.',
            ],
            default => [
                'title' => 'Verification has not started',
                'text' => 'Upload your documents to begin. Start with your Government ID.',
            ],
        };
    }

    /**
     * The three review steps of one document (submitted, reviewed, decided).
     *
     * @param  string  $status  none | under_review | approved | rejected
     * @param  string  $submittedAt  printed as the detail of the first step (the API passes an ISO time, the pages a readable one)
     * @return list<array{kind: string, label: string, detail: string}> kind is done | current | todo | bad
     */
    public static function reviewTimeline(string $status, string $submittedAt): array
    {
        $submitted = ['kind' => 'done', 'label' => 'Submitted', 'detail' => $submittedAt];

        return match ($status) {
            'under_review' => [
                $submitted,
                ['kind' => 'current', 'label' => 'Under review', 'detail' => 'Our team is checking this document.'],
                ['kind' => 'todo', 'label' => 'Decision', 'detail' => 'You will be notified.'],
            ],
            'approved' => [
                $submitted,
                ['kind' => 'done', 'label' => 'Reviewed', 'detail' => 'Review completed.'],
                ['kind' => 'done', 'label' => 'Approved', 'detail' => 'This document is verified.'],
            ],
            'rejected' => [
                $submitted,
                ['kind' => 'done', 'label' => 'Reviewed', 'detail' => 'Review completed.'],
                ['kind' => 'bad', 'label' => 'Rejected', 'detail' => 'Please upload a new file.'],
            ],
            default => [
                ['kind' => 'todo', 'label' => 'Submitted', 'detail' => 'Not uploaded yet.'],
                ['kind' => 'todo', 'label' => 'Review', 'detail' => 'Starts after you upload.'],
                ['kind' => 'todo', 'label' => 'Decision', 'detail' => 'You will be notified.'],
            ],
        };
    }

    /**
     * Where a member can get help. `route` is a web route NAME: the page and the API each resolve it themselves
     * (a name the project does not route gives no link, never a made-up one).
     *
     * @return list<array{key: string, route: string, title: string, description: string, label: string}>
     */
    public static function supportChannels(): array
    {
        return [
            [
                'key' => 'support_center',
                'route' => 'support.index',
                'title' => 'Support Center',
                'description' => 'Open a support ticket and follow every reply in one place.',
                'label' => 'Open Support Center',
            ],
            [
                'key' => 'contact_us',
                'route' => 'contact',
                'title' => 'Contact Us',
                'description' => 'Send us a message about your verification.',
                'label' => 'Contact Us',
            ],
            [
                'key' => 'review_status',
                'route' => 'kyc.review-status',
                'title' => 'Review Status',
                'description' => 'See where each of your documents is in the review.',
                'label' => 'Check Status',
            ],
        ];
    }

    /**
     * @return list<array{question: string, answer: string}>
     */
    public static function faq(int $hours): array
    {
        return [
            [
                'question' => 'Why do I need to verify my identity?',
                'answer' => 'Verification confirms that the account belongs to you. Some features, such as prize claims, need a verified identity; the Account Access page shows what applies to your account.',
            ],
            [
                'question' => 'Which documents can I upload?',
                'answer' => "A Government ID (Passport, National ID or Driver's License), a Proof of Address (Utility Bill, Bank Statement or Official Document) and a Selfie holding your ID card.",
            ],
            [
                'question' => 'What if a document is rejected?',
                'answer' => 'Open the Review Status page to see where each document stands, then upload a new, clearer file on the matching page.',
            ],
            [
                'question' => 'How long does the review take?',
                'answer' => $hours > 0
                    ? 'You will be notified within '.$hours.' hours.'
                    : 'You will be notified as soon as a decision is made.',
            ],
            [
                'question' => 'Who can see my documents?',
                'answer' => self::privacyNote(),
            ],
        ];
    }

    /**
     * The five steps of the Verification Progress page and where to act on each.
     *
     * An action is either `email` (the send-link button) or `page` (a route NAME, plus the slot it belongs to when it is a
     * document page). `$emailMode` is `skip` (the platform does not ask for it) or `verified` (it does).
     *
     * @return list<array{key: string, title: string, description: string, actions: list<array<string, string>>}>
     */
    public static function progressSteps(string $emailMode): array
    {
        $emailAsked = $emailMode === 'verified';

        return [
            [
                'key' => 'account_created',
                'title' => 'Account Created',
                'description' => 'Your account exists and you are signed in.',
                'actions' => [],
            ],
            [
                'key' => 'email_verified',
                'title' => 'Email Verified',
                'description' => $emailAsked
                    ? 'We email you a link. Open it to confirm that the address is yours.'
                    : 'This platform does not ask you to verify your email address.',
                'actions' => $emailAsked ? [['kind' => 'email', 'label' => 'Send verification email']] : [],
            ],
            [
                'key' => 'identity_verification',
                'title' => 'Identity Verification',
                'description' => "Upload your Government ID (passport, national ID or driver's licence) and a selfie holding it.",
                'actions' => [
                    ['kind' => 'page', 'label' => 'Government ID', 'route' => 'kyc.government-id', 'slot' => 'identity'],
                    ['kind' => 'page', 'label' => 'Selfie with ID', 'route' => 'kyc.selfie', 'slot' => 'selfie'],
                ],
            ],
            [
                'key' => 'address_verification',
                'title' => 'Address Verification',
                'description' => 'Upload a utility bill, bank statement or official document that shows your name and address.',
                'actions' => [
                    ['kind' => 'page', 'label' => 'Proof of Address', 'route' => 'kyc.proof-of-address', 'slot' => 'address'],
                ],
            ],
            [
                'key' => 'verification_complete',
                'title' => 'Verification Complete',
                'description' => 'When your documents are approved, the features that need a verified identity open. The Account Access page lists them.',
                'actions' => [
                    ['kind' => 'page', 'label' => 'Account Access', 'route' => 'kyc.access-status'],
                ],
            ],
        ];
    }
}
