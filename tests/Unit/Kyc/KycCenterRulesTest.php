<?php

declare(strict_types=1);

namespace Tests\Unit\Kyc;

use App\Enums\KycDocumentType;
use App\Exceptions\KycCenterException;
use App\Services\Kyc\Center\KycCenterContent;
use App\Services\Kyc\Center\KycCenterPresenter;
use App\Services\Kyc\Center\KycEmailVerificationService;
use App\Services\Kyc\Center\KycSlot;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/*
 * The pure rules of the KYC & Verification Center: where a document goes, what state the page is in, what a step means.
 * No framework, no database, no clock: it runs in milliseconds and says what the Center promises the member.
 * (The HTTP side - upload, signed link, throttles, API twins - is covered by tests/Feature/Api/V1/KycCenter*Test.php.)
 */
final class KycCenterRulesTest extends TestCase
{
    private const NOW = '2026-11-21 10:00:00';

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW, new DateTimeZone('Asia/Bangkok'));
    }

    /** @param array<string, mixed> $over */
    private function doc(int $id, string $type, string $status, array $over = []): array
    {
        return $over + [
            'id' => $id, 'type' => $type, 'status' => $status, 'filename' => $type.'.jpg',
            'submitted_at' => new DateTimeImmutable('2026-11-20 09:45:00', new DateTimeZone('Asia/Bangkok')),
            'decided_at' => null, 'expires_at' => null, 'reason' => null, 'slot' => null, 'side' => null, 'pair_id' => null,
        ];
    }

    /** @param list<array<string, mixed>> $documents */
    private function present(array $documents, array $over = []): array
    {
        return (new KycCenterPresenter)->present($over + [
            'now' => $this->now(),
            'documents' => $documents,
            'types' => [], 'upload_urls' => [],
        ]);
    }

    public function test_every_document_type_but_other_belongs_to_exactly_one_slot(): void
    {
        foreach (KycDocumentType::cases() as $type) {
            $owners = array_filter(KycSlot::cases(), static fn (KycSlot $s): bool => $s->accepts($type));

            $this->assertCount($type === KycDocumentType::Other ? 0 : 1, $owners, $type->value);
            $this->assertSame($type === KycDocumentType::Other ? null : array_values($owners)[0], KycSlot::forType($type));
        }
    }

    public function test_only_a_card_needs_its_back_and_only_a_selfie_is_photo_only(): void
    {
        $this->assertTrue(KycSlot::Identity->needsBack(KycDocumentType::NationalId));
        $this->assertTrue(KycSlot::Identity->needsBack('driving_license'));
        $this->assertFalse(KycSlot::Identity->needsBack(KycDocumentType::Passport));
        $this->assertFalse(KycSlot::Address->needsBack(KycDocumentType::ProofOfAddress));
        $this->assertFalse(KycSlot::Selfie->needsBack(KycDocumentType::Selfie));

        $this->assertTrue(KycSlot::Selfie->imagesOnly());
        $this->assertFalse(KycSlot::Identity->imagesOnly());
        $this->assertFalse(KycSlot::Address->imagesOnly());
    }

    public function test_a_slot_lists_its_types_with_the_centres_own_labels(): void
    {
        $this->assertSame(
            [['value' => 'passport', 'label' => 'Passport', 'needs_back' => false],
             ['value' => 'national_id', 'label' => 'National ID', 'needs_back' => true],
             ['value' => 'driving_license', 'label' => "Driver's License", 'needs_back' => true]],
            KycSlot::Identity->types(),
        );
        $this->assertNull(KycSlot::Address->labelFor('passport'));
    }

    public function test_the_exception_carries_a_stable_code_and_the_matching_http_status(): void
    {
        $this->assertSame(['uploads_disabled', 503], [KycCenterException::uploadsDisabled()->reason(), KycCenterException::uploadsDisabled()->httpStatus()]);
        $this->assertSame(['slot_locked', 409], [KycCenterException::slotLocked('under_review')->reason(), KycCenterException::slotLocked('approved')->httpStatus()]);
        $this->assertSame(['invalid_document_type', 422], [KycCenterException::typeNotForSlot()->reason(), KycCenterException::typeNotForSlot()->httpStatus()]);
        $this->assertSame('back_required', KycCenterException::backRequired()->reason());
        $this->assertSame('image_required', KycCenterException::imageRequired()->reason());
        $this->assertStringContainsString('approved', KycCenterException::slotLocked('approved')->getMessage());
        $this->assertStringContainsString('under review', KycCenterException::slotLocked('under_review')->getMessage());
    }

    public function test_the_back_of_a_card_never_decides_the_slot_and_is_not_a_second_history_row(): void
    {
        $front = $this->doc(1, 'national_id', 'verified', ['side' => 'front', 'slot' => 'identity', 'decided_at' => new DateTimeImmutable('2026-11-20 12:00:00')]);
        $back = $this->doc(2, 'national_id', 'rejected', ['side' => 'back', 'slot' => 'identity']);

        $center = $this->present([$front, $back]);

        $this->assertSame('approved', $center['docs']['identity']['status']);
        $this->assertSame(['Document Upload', 'Document Approved'], array_reverse(array_column($center['activity'], 'action')));
    }

    public function test_a_row_without_a_slot_is_placed_by_its_type_and_a_new_upload_supersedes_a_refused_one(): void
    {
        $old = $this->doc(1, 'passport', 'rejected', ['submitted_at' => new DateTimeImmutable('2026-11-10 09:00:00')]);
        $new = $this->doc(2, 'passport', 'pending', ['submitted_at' => new DateTimeImmutable('2026-11-20 09:00:00')]);

        $center = $this->present([$old, $new]);

        $this->assertSame('under_review', $center['docs']['identity']['status']);
        $this->assertFalse($center['docs']['identity']['can_upload']);
        $this->assertSame('none', $center['docs']['address']['status']);
        $this->assertTrue($center['docs']['address']['can_upload']);
        // The refused first try stays in the history.
        $this->assertContains('Document Rejected', array_column($center['activity'], 'action'));
    }

    public function test_an_approved_but_expired_document_counts_as_rejected_with_the_system_wording_only(): void
    {
        $lapsed = $this->doc(1, 'proof_of_address', 'verified', ['expires_at' => new DateTimeImmutable('2026-11-01 00:00:00'), 'reason' => 'reviewer free text']);

        $center = $this->present([$lapsed], ['show_reason' => true]);

        $this->assertSame('rejected', $center['docs']['address']['status']);
        $this->assertSame(KycCenterPresenter::EXPIRED_TEXT, $center['docs']['address']['reason']);
        $this->assertTrue($center['docs']['address']['can_upload']);
        $this->assertSame('rejected', $center['state']);
    }

    public function test_the_overall_state_follows_the_three_slots(): void
    {
        $ok = fn (int $i, string $t): array => $this->doc($i, $t, 'verified');

        $this->assertSame('none', $this->present([])['state']);
        $this->assertSame('in_progress', $this->present([$this->doc(1, 'passport', 'pending')])['state']);
        $this->assertSame('pending', $this->present([$this->doc(1, 'passport', 'verified'), $this->doc(2, 'proof_of_address', 'pending'), $this->doc(3, 'selfie', 'pending')])['state']);
        $this->assertSame('approved', $this->present([$ok(1, 'passport'), $ok(2, 'proof_of_address'), $ok(3, 'selfie')])['state']);
        $this->assertSame('rejected', $this->present([$ok(1, 'passport'), $this->doc(2, 'proof_of_address', 'rejected'), $this->doc(3, 'selfie', 'pending')])['state']);
    }

    public function test_the_steps_percent_and_the_current_marker(): void
    {
        $none = $this->present([]);
        $this->assertSame(['done', 'done', 'current', 'todo', 'todo'], array_column($none['steps'], 'state'));
        $this->assertSame(40, $none['percent']);

        // The platform asks for a verified email and the member has not done it: that step is "todo", never "current".
        $asked = $this->present([], ['email_step' => 'verified', 'email_verified' => false]);
        $this->assertSame(['done', 'todo', 'current', 'todo', 'todo'], array_column($asked['steps'], 'state'));
        $this->assertSame(20, $asked['percent']);

        // Government ID approved but no selfie yet: identity verification is not done.
        $half = $this->present([$this->doc(1, 'passport', 'verified')]);
        $this->assertSame('current', $half['steps'][2]['state']);

        $all = $this->present([
            $this->doc(1, 'passport', 'verified'), $this->doc(2, 'proof_of_address', 'verified'), $this->doc(3, 'selfie', 'verified'),
        ], ['email_step' => 'verified', 'email_verified' => true]);
        $this->assertSame(100, $all['percent']);
        $this->assertSame(['done', 'done', 'done', 'done', 'done'], array_column($all['steps'], 'state'));
    }

    public function test_a_slot_with_no_upload_url_or_no_types_offers_no_upload(): void
    {
        $types = ['identity' => KycSlot::Identity->types(), 'address' => [], 'selfie' => KycSlot::Selfie->types()];
        $center = $this->present([], ['types' => $types, 'upload_urls' => ['identity' => '/kyc/identity/upload', 'address' => '/kyc/address/upload']]);

        $this->assertSame(['identity' => '/kyc/identity/upload'], $center['actions']['upload']);
    }

    public function test_no_review_time_is_promised_unless_the_product_set_one(): void
    {
        $this->assertStringNotContainsString('hours', KycCenterContent::reviewHeadline('pending', 0)['text']);
        $this->assertStringContainsString('within 48 hours', KycCenterContent::reviewHeadline('pending', 48)['text']);
        $this->assertStringNotContainsString('hours', KycCenterContent::faq(0)[3]['answer']);
        $this->assertStringContainsString('24 hours', KycCenterContent::faq(24)[3]['answer']);
    }

    public function test_the_requirement_lines_use_only_the_limits_they_are_given(): void
    {
        $this->assertSame(['Clear & valid documents', 'Your face must be visible', 'All information must match'], KycCenterContent::generalRequirements([]));
        $lines = KycCenterContent::generalRequirements(['max_mb' => 10, 'formats' => ['JPG', 'PDF']]);
        $this->assertContains('File size: Max 10MB each', $lines);
        $this->assertContains('Supported formats: JPG, PDF', $lines);
    }

    public function test_the_progress_steps_ask_for_email_only_when_the_platform_does(): void
    {
        $skip = KycCenterContent::progressSteps('skip');
        $asked = KycCenterContent::progressSteps('verified');

        $this->assertSame([], $skip[1]['actions']);
        $this->assertSame('email', $asked[1]['actions'][0]['kind']);
        $this->assertSame(
            ['account_created', 'email_verified', 'identity_verification', 'address_verification', 'verification_complete'],
            array_column($skip, 'key'),
        );
    }

    public function test_the_timeline_has_three_steps_and_ends_where_the_document_stands(): void
    {
        $this->assertSame(['todo', 'todo', 'todo'], array_column(KycCenterContent::reviewTimeline('none', ''), 'kind'));
        $this->assertSame(['done', 'current', 'todo'], array_column(KycCenterContent::reviewTimeline('under_review', 'x'), 'kind'));
        $this->assertSame(['done', 'done', 'done'], array_column(KycCenterContent::reviewTimeline('approved', 'x'), 'kind'));
        $this->assertSame(['done', 'done', 'bad'], array_column(KycCenterContent::reviewTimeline('rejected', 'x'), 'kind'));
    }

    public function test_the_email_service_exposes_its_constants(): void
    {
        $this->assertSame('sent', KycEmailVerificationService::SENT);
        $this->assertSame('already_verified', KycEmailVerificationService::ALREADY_VERIFIED);
    }
}
