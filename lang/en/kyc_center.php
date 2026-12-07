<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| KYC & Verification Center - page and form wording
|--------------------------------------------------------------------------
|
| The chrome of the member pages (/kyc/*): navigation, buttons, badges, flash messages, form labels, upload refusals.
|
| NOT here, on purpose: the explanatory texts (requirements, photo guidelines, FAQ, review headlines and timelines, the five
| progress steps, support channels) live in App\Services\Kyc\Center\KycCenterContent. That class is pure and is shared with the
| JSON API (/api/v1/kyc/center/*), which must print the same words as the pages; it is English-only, and so is the API.
| To translate those texts, translate that class once and both sides follow.
|
| To add a language, copy this file to lang/<locale>/kyc_center.php and translate the values; a missing key falls back to English.
*/

return [
    'title' => 'KYC & Verification Center',
    'percent' => ':percent% complete',
    'progress_label' => 'Verification progress',

    'nav' => [
        'label' => 'KYC & Verification Center',
        'overview' => 'Overview',
        'progress' => 'Progress',
        'government_id' => 'Government ID',
        'proof_of_address' => 'Proof of Address',
        'selfie' => 'Selfie with ID',
        'review_status' => 'Review Status',
        'requirements' => 'Requirements',
        'activity' => 'Activity',
        'access' => 'Account Access',
        'support' => 'Support',
    ],

    'badge' => [
        'none' => 'Not uploaded',
        'under_review' => 'Under review',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ],

    'step_state' => [
        'done' => 'Done',
        'current' => 'Next',
        'todo' => 'To do',
    ],

    'activity_state' => [
        'success' => 'Done',
        'pending' => 'Pending',
        'rejected' => 'Rejected',
    ],

    'access_state' => [
        'unlocked' => 'Unlocked',
        'pending' => 'Waiting for review',
        'locked' => 'Needs verification',
        'unavailable' => 'Not available',
    ],

    'flash' => [
        'email_sent' => 'Verification email sent. Open the link in it to finish this step.',
        'email_failed' => 'We could not send the email right now. Please try again in a few minutes.',
        'email_verified' => 'Your email address is verified.',
        'upload_submitted' => 'Your document was uploaded and is waiting for review.',
    ],

    'index' => [
        'upload' => 'Upload',
        'upload_again' => 'Upload again',
        'view' => 'View',
        'email' => 'Email',
        'email_verified_badge' => 'Email verified',
        'email_not_verified_badge' => 'Not verified',
        'send_email' => 'Send verification email',
        'link_steps' => 'See the five steps',
        'link_requirements' => 'What we need',
        'link_access' => 'What verification unlocks',
    ],

    'slot' => [
        'document' => 'Document',
        'file' => 'File',
        'uploaded' => 'Uploaded',
        'under_review_note' => 'Our team is checking this document. You will be notified; you cannot upload another file in the meantime.',
        'approved_note' => 'This document is verified. There is nothing more to upload here.',
        'rejected_note' => 'This document could not be accepted. Please upload a new file.',
        'empty_note' => 'Nothing uploaded yet. Choose the document type and add a clear photo or scan.',
        'uploads_off' => 'Uploads are switched off right now. Please try again later.',
        'document_type' => 'Document type',
        'photo' => 'Photo',
        'back_of_card' => 'Back of the card',
        'back_of_card_hint' => "(National ID and Driver's License)",
        'max_size' => 'Max :mb MB each.',
        'photo_formats' => 'JPG, PNG or WEBP.',
        'see_requirements' => 'See :link.',
        'requirements_link' => 'what we need',
    ],

    'review' => [
        'upload_slot' => 'Upload :slot',
        'upload_slot_again' => 'Upload :slot again',
    ],

    'requirements' => [
        'heading' => 'Requirements',
        'general' => 'What we need',
        'guidelines' => 'Photo guidelines',
    ],

    'activity' => [
        'heading' => 'Activity',
        'empty' => 'No activity yet. When you upload a document it appears here.',
        'when' => 'When',
        'action' => 'Action',
        'status' => 'Status',
        'details' => 'Details',
    ],

    'access' => [
        'heading' => 'Account Access',
        'intro' => 'What depends on a verified identity on this platform, as the platform itself answers it right now.',
        'empty' => 'Nothing to show right now.',
    ],

    'support' => [
        'heading' => 'Support',
        'always' => 'Support is available around the clock.',
        'faq' => 'Frequently asked questions',
    ],

    // Refusals shown above the upload form (the service's own sentences for account-state refusals are in KycCenterException).
    'errors' => [
        'choose_file' => 'Please choose a file to upload.',
        'scan_infected' => 'This file was rejected by our security scan. Please upload a different file.',
        'scan_too_large' => 'This file is too large to be checked. Please upload a smaller file.',
        'scan_unavailable' => 'We could not check this file right now. Please try again in a few minutes.',
        'invalid_file' => 'This file cannot be used. Please upload a clear JPG, PNG, WEBP or PDF file.',
    ],
];
