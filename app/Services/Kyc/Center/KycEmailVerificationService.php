<?php

declare(strict_types=1);

namespace App\Services\Kyc\Center;

use App\Models\User;
use RuntimeException;

/*
 * The "Email Verified" step of the KYC & Verification Center.
 *
 * One class for the pages and the JSON API, so both answer the same way:
 *
 *   status($user)  what the step looks like for this member (mode, verified, a masked hint of the address, whether a link can be sent)
 *   send($user)    send the framework's signed verification link, or say that the address is already verified
 *
 * The link itself is Laravel's own: `User::sendEmailVerificationNotification()` queues Illuminate\Auth\Notifications\VerifyEmail,
 * whose button points at the route named `verification.verify` (routes/kyc_center.php: signed, owner-only, fires the
 * framework's `Verified` event once). Nothing here builds a URL or a token by hand.
 *
 * MODE (config kyc_center.email_step):
 *   skip      (default) the platform does not ask the member to verify an address; the step counts as done
 *   verified  the platform asks for it; the step is done only when email_verified_at is set
 * The mode decides what the pages and the progress list SHOW. It does not forbid sending: a member may always ask for a link.
 *
 * A failing mailer is NOT swallowed: send() lets the exception out, and the caller (page or API) answers "could not send"
 * instead of claiming a mail that was never handed over.
 */
final class KycEmailVerificationService
{
    /** send(): a link was handed to the mailer. */
    public const SENT = 'sent';

    /** send(): nothing was sent, the address was already verified (idempotent). */
    public const ALREADY_VERIFIED = 'already_verified';

    public function mode(): string
    {
        return config('kyc_center.email_step', 'skip') === 'verified' ? 'verified' : 'skip';
    }

    /**
     * @return array{mode: string, verified: bool, email_hint: string|null, can_send: bool}
     */
    public function status(User $user): array
    {
        $verified = $user->hasVerifiedEmail();
        $hint = $this->hint((string) $user->email);

        return [
            'mode' => $this->mode(),
            'verified' => $verified,
            'email_hint' => $hint,
            // A link can be sent only to an address that exists and is not yet verified.
            'can_send' => ! $verified && $hint !== null,
        ];
    }

    /**
     * @return string self::SENT | self::ALREADY_VERIFIED
     *
     * @throws RuntimeException when the account has no address; any mailer failure also propagates
     */
    public function send(User $user): string
    {
        if ($user->hasVerifiedEmail()) {
            return self::ALREADY_VERIFIED;
        }

        if (trim((string) $user->email) === '') {
            throw new RuntimeException('This account has no email address to verify.');
        }

        $user->sendEmailVerificationNotification();

        return self::SENT;
    }

    /** "somchai@example.test" -> "s***@example.test". Never the whole address, never a guess for a malformed one. */
    private function hint(string $email): ?string
    {
        $email = trim($email);
        $at = strrpos($email, '@');

        if ($at === false || $at < 1 || $at === strlen($email) - 1) {
            return null;
        }

        return mb_substr($email, 0, 1).'***'.substr($email, $at);
    }
}
