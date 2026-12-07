<?php

declare(strict_types=1);

use App\Http\Controllers\Kyc\KycCenterController;
use App\Http\Controllers\Kyc\KycEmailVerificationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| KYC & Verification Center - the member pages
|--------------------------------------------------------------------------
|
| Loaded from the end of routes/web.php (one `require`), so it runs inside the `web` middleware group (session, CSRF).
| Every page is for the signed-in member only and is self-scoped: no route or form carries a user id.
|
| Route names are the contract the JSON API tests and the progress page depend on
| (tests/Feature/Api/V1/KycCenterCompletenessTest::TWINS). Add a /kyc page here and that test fails until its API twin exists.
|
| Names starting with `kyc.` that already exist belong to the admin console and are all `admin.kyc.*` (the admin group is
| `name('admin.')`), so none of these collides with them.
*/

Route::middleware(['auth', 'auth.session'])->group(function (): void {
    Route::get('/kyc', [KycCenterController::class, 'index'])->name('kyc.index');
    Route::get('/kyc/progress', [KycCenterController::class, 'progress'])->name('kyc.progress');

    // Government ID / Proof of Address / Selfie with ID: one controller action, the slot is the route's default.
    Route::get('/kyc/government-id', [KycCenterController::class, 'slot'])->defaults('slot', 'identity')->name('kyc.government-id');
    Route::get('/kyc/proof-of-address', [KycCenterController::class, 'slot'])->defaults('slot', 'address')->name('kyc.proof-of-address');
    Route::get('/kyc/selfie', [KycCenterController::class, 'slot'])->defaults('slot', 'selfie')->name('kyc.selfie');

    Route::get('/kyc/review-status', [KycCenterController::class, 'reviewStatus'])->name('kyc.review-status');
    Route::get('/kyc/requirements', [KycCenterController::class, 'requirements'])->name('kyc.requirements');
    Route::get('/kyc/activity', [KycCenterController::class, 'activity'])->name('kyc.activity');
    Route::get('/kyc/access-status', [KycCenterController::class, 'accessStatus'])->name('kyc.access-status');
    Route::get('/kyc/support', [KycCenterController::class, 'support'])->name('kyc.support');

    // Same limiter as the existing member verification form. Like that form it does not carry `legal.current`: identity
    // verification is a review request, not a money movement (the legal gate stays on every route that moves money).
    Route::post('/kyc/{slot}/upload', [KycCenterController::class, 'upload'])
        ->where('slot', 'identity|address|selfie')
        ->middleware('throttle:account-verification')
        ->name('kyc.upload');

    Route::post('/kyc/email/verification', [KycCenterController::class, 'emailSend'])
        ->middleware('throttle:6,1')
        ->name('kyc.email.send');

    // Target of the link inside the verification email (Laravel's VerifyEmail notification asks for this exact route name).
    // `signed` refuses an altered or expired link; the controller refuses somebody else's session.
    Route::get('/email/verify/{id}/{hash}', KycEmailVerificationController::class)
        ->where('id', '[0-9]+')
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');
});
