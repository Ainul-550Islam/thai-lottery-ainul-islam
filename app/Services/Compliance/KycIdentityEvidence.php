<?php

declare(strict_types=1);

namespace App\Services\Compliance;

use App\Enums\KycDocumentType;

/**
 * The one answer to "which kyc_documents count as IDENTITY evidence?".
 *
 * A verified proof of address or selfie is supporting evidence, never identity. Only a primary identity document
 * (national ID, passport, driving licence - KycDocumentType::isPrimaryIdentityDocument()) can make a member "verified"
 * for money-out, prize claims, payouts and conversions. User::kycStatus(), the withdrawal gate's kycStandingFor() and the
 * conversion eligibility check all ask this class, so they cannot drift apart again.
 */
final class KycIdentityEvidence
{
    /**
     * Stored values of the identity document types, for `whereIn('document_type', ...)`.
     *
     * @return list<string>
     */
    public static function types(): array
    {
        $values = [];

        foreach (KycDocumentType::cases() as $case) {
            if ($case->isPrimaryIdentityDocument()) {
                $values[] = $case->value;
            }
        }

        return $values;
    }

    /** Accepts the enum, its stored string, or null (a row without a type is never identity). */
    public static function isIdentity(mixed $type): bool
    {
        if (is_string($type)) {
            $type = KycDocumentType::tryFrom($type);
        }

        return $type instanceof KycDocumentType && $type->isPrimaryIdentityDocument();
    }
}
