<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| KYC & Verification Center
|--------------------------------------------------------------------------
|
| Product switches of the member pages (/kyc/*) and their JSON API (/api/v1/kyc/center/*). What a member may upload
| (formats, size) is NOT here: it is the platform's own policy in config/account_verification.php.
|
| Nothing in this file invents a promise: a review time is printed only when KYC_REVIEW_HOURS is set, and the reviewer's own
| words reach the member only when KYC_SHOW_REJECTION_REASON=true.
*/

return [

    /*
    |----------------------------------------------------------------------
    | Layout
    |----------------------------------------------------------------------
    | The Blade layout the pages extend. It must `@yield('content')` (and may `@yield('title')`). The default is the small
    | stand-alone layout that ships with this package, so the pages work before they are placed inside the site's own
    | design: set KYC_CENTER_LAYOUT to the project's layout (for example `layouts.app`) to put them there.
    */
    'layout' => (string) env('KYC_CENTER_LAYOUT', 'kyc.center.layout'),

    /*
    |----------------------------------------------------------------------
    | Uploads
    |----------------------------------------------------------------------
    | false = the pages and the API still show the state, but offer no upload and refuse one with `uploads_disabled` (503).
    */
    'uploads_enabled' => filter_var(env('KYC_CENTER_UPLOADS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    /*
    |----------------------------------------------------------------------
    | Review time
    |----------------------------------------------------------------------
    | Hours the product promises for a review. 0 (the default) = no time is printed anywhere.
    */
    'review_hours' => max(0, (int) env('KYC_REVIEW_HOURS', 0)),

    /*
    |----------------------------------------------------------------------
    | Support
    |----------------------------------------------------------------------
    | true only if support really answers around the clock; it is printed on the Support page and returned by the API.
    */
    'support_24_7' => filter_var(env('KYC_SUPPORT_24_7', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |----------------------------------------------------------------------
    | Email step
    |----------------------------------------------------------------------
    | skip     the platform does not ask the member to verify the email address; the step counts as done.
    | verified the platform asks for it; the step is done when users.email_verified_at is set.
    */
    'email_step' => env('KYC_EMAIL_STEP', 'skip') === 'verified' ? 'verified' : 'skip',

    /*
    |----------------------------------------------------------------------
    | Rejection reason
    |----------------------------------------------------------------------
    | false (default) = a refused document says "Please upload a new file." The reviewer's free text stays internal.
    */
    'show_rejection_reason' => filter_var(env('KYC_SHOW_REJECTION_REASON', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |----------------------------------------------------------------------
    | History
    |----------------------------------------------------------------------
    | How many rows the Activity page and API return (newest first).
    */
    'activity_limit' => max(1, (int) env('KYC_ACTIVITY_LIMIT', 50)),
];
