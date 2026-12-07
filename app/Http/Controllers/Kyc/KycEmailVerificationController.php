<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kyc;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/*
 * The target of the link in the verification email: GET /email/verify/{id}/{hash}  (route name `verification.verify`).
 *
 * Laravel's own VerifyEmail notification builds this URL as a temporary SIGNED route, so the `signed` middleware has already
 * refused a link that was altered or has expired (403) before this class runs. What is checked here on top:
 *
 *   - the link belongs to the signed-in member (somebody else's session gets 403, never a verification),
 *   - the hash is sha1 of THIS account's current address (an address changed after the mail was sent invalidates the link).
 *
 * `Verified` is the framework's event; it fires once, on the call that actually changes email_verified_at. Opening the link
 * again just says the address is already verified.
 */
final class KycEmailVerificationController
{
    public function __invoke(Request $request, string $id, string $hash): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && hash_equals((string) $user->getKey(), $id), 403);
        abort_unless(hash_equals(sha1((string) $user->getEmailForVerification()), $hash), 403);

        if ($user->hasVerifiedEmail()) {
            return redirect()->route('kyc.index')->with('kyc_email', 'already_verified');
        }

        if ($user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        return redirect()->route('kyc.index')->with('kyc_email', 'verified');
    }
}
