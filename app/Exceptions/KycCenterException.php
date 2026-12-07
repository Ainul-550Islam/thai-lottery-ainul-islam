<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/*
 * A refusal of the KYC & Verification Center that the member can understand and act on.
 *
 * Carries a stable machine code (`reason()`, the JSON API's error.code) and the HTTP status that fits it. The message is a
 * sentence written for the member; it never contains a path, a scanner signature or a reviewer's note.
 *
 * Validation failures (wrong file type, too big, missing file) are NOT this exception: they are the form request's 422.
 * This is for rules that depend on the state of the member's account.
 */
final class KycCenterException extends RuntimeException
{
    private function __construct(
        string $message,
        private readonly string $reason,
        private readonly int $httpStatus,
    ) {
        parent::__construct($message);
    }

    /** Stable code for clients (error.code in the API). */
    public function reason(): string
    {
        return $this->reason;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    /** KYC_CENTER_UPLOADS_ENABLED=false: the product switched uploads off. */
    public static function uploadsDisabled(): self
    {
        return new self('Document uploads are switched off right now. Please try again later.', 'uploads_disabled', 503);
    }

    /** The slot already holds a document that is under review or approved. Only a rejected or empty slot takes a file. */
    public static function slotLocked(string $status): self
    {
        $message = $status === 'approved'
            ? 'This document is already approved, so it cannot be replaced.'
            : 'This document is already under review. You can upload a new one only if it is rejected.';

        return new self($message, 'slot_locked', 409);
    }

    /** The chosen document type does not belong to this slot (a passport in the Proof of Address slot). */
    public static function typeNotForSlot(): self
    {
        return new self('This document type cannot be uploaded here.', 'invalid_document_type', 422);
    }

    public static function backRequired(): self
    {
        return new self('Please upload the back of your card as well.', 'back_required', 422);
    }

    public static function imageRequired(): self
    {
        return new self('Please upload a photo (JPG, PNG or WEBP).', 'image_required', 422);
    }
}
