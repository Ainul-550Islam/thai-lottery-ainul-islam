<?php

declare(strict_types=1);

namespace App\Services\Kyc\Center;

use App\Enums\KycDocumentType;

/*
 * The three places a member puts a document in the KYC & Verification Center.
 *
 * One slot holds ONE document at a time (a card is a front and a back, still one document). Which KycDocumentType values
 * belong to which slot, what each is called on screen and whether a card needs its back side is decided here and nowhere
 * else, so the pages, the form request, the service and the API cannot disagree.
 *
 * The labels are the Center's own words ("National ID", not the enum's "National ID Card"): they are what the pages and
 * the JSON API print. KycDocumentType::label() is untouched and still serves the admin screens.
 */
enum KycSlot: string
{
    case Identity = 'identity';
    case Address = 'address';
    case Selfie = 'selfie';

    public function title(): string
    {
        return match ($this) {
            self::Identity => 'Government ID',
            self::Address => 'Proof of Address',
            self::Selfie => 'Selfie with ID',
        };
    }

    /** Name of the member page for this slot (routes/kyc_center.php). */
    public function pageRoute(): string
    {
        return match ($this) {
            self::Identity => 'kyc.government-id',
            self::Address => 'kyc.proof-of-address',
            self::Selfie => 'kyc.selfie',
        };
    }

    /** A selfie is a photo by definition: a PDF is refused for it. */
    public function imagesOnly(): bool
    {
        return $this === self::Selfie;
    }

    /**
     * Document types a member may choose in this slot, in the order the page lists them.
     *
     * @return list<KycDocumentType>
     */
    public function documentTypes(): array
    {
        return match ($this) {
            self::Identity => [KycDocumentType::Passport, KycDocumentType::NationalId, KycDocumentType::DrivingLicense],
            self::Address => [KycDocumentType::ProofOfAddress],
            self::Selfie => [KycDocumentType::Selfie],
        };
    }

    /**
     * The same list as plain data, the shape the presenters and the API use.
     *
     * @return list<array{value: string, label: string, needs_back: bool}>
     */
    public function types(): array
    {
        return array_map(
            fn (KycDocumentType $type): array => [
                'value' => $type->value,
                'label' => $this->labelFor($type->value) ?? $type->value,
                'needs_back' => $this->needsBack($type),
            ],
            $this->documentTypes(),
        );
    }

    public function accepts(KycDocumentType|string|null $type): bool
    {
        $value = $type instanceof KycDocumentType ? $type->value : (string) $type;

        foreach ($this->documentTypes() as $allowed) {
            if ($allowed->value === $value) {
                return true;
            }
        }

        return false;
    }

    /** A card has two sides; a passport page and a utility bill do not. */
    public function needsBack(KycDocumentType|string|null $type): bool
    {
        $value = $type instanceof KycDocumentType ? $type->value : (string) $type;

        return $this === self::Identity
            && in_array($value, [KycDocumentType::NationalId->value, KycDocumentType::DrivingLicense->value], true);
    }

    /** The Center's own label for a document type value, or null when this slot does not take that type. */
    public function labelFor(string $value): ?string
    {
        if (! $this->accepts($value)) {
            return null;
        }

        return match ($value) {
            KycDocumentType::Passport->value => 'Passport',
            KycDocumentType::NationalId->value => 'National ID',
            KycDocumentType::DrivingLicense->value => "Driver's License",
            KycDocumentType::ProofOfAddress->value => 'Proof of Address',
            KycDocumentType::Selfie->value => 'Selfie with ID',
            default => null,
        };
    }

    /** Which slot a document type belongs to (null for `other`, which no slot takes). */
    public static function forType(KycDocumentType|string|null $type): ?self
    {
        foreach (self::cases() as $slot) {
            if ($slot->accepts($type)) {
                return $slot;
            }
        }

        return null;
    }
}
