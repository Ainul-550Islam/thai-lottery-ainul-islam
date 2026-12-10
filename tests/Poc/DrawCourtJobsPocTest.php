<?php

declare(strict_types=1);

namespace Tests\Poc;

use App\Enums\DrawConfirmationStatus;
use App\Enums\DrawStatus;
use App\Enums\DrawType;
use App\Enums\ResultSourceType;
use App\Jobs\CertifyDrawResultJob;
use App\Jobs\PublishCertifiedDrawJob;
use App\Models\Draw;
use App\Models\DrawCertification;
use App\Models\DrawPublication;
use App\Models\User;
use App\Services\Draw\DrawCertificationService;
use App\Services\Draw\DrawLifecycleService;
use App\Services\Draw\DrawPublicationService;
use App\Services\Draw\DrawResultConfirmationService;
use App\Services\Draw\DrawResultIngestionService;
use Tests\Feature\Payment\PaymentTestCase;
use Tests\Feature\Queue\Concerns\ConfirmsQueueDraw;

/**
 * PoC tests for the draw-court jobs that nothing dispatches today (QueueDispatchContractTest::DEFERRED):
 * CertifyDrawResultJob and PublishCertifiedDrawJob.
 *
 * Their exposure is "only if someone dispatches them". The question is whether the protection lives in the job (and the
 * service behind it) or only in a producer that does not exist. Each test asserts the SAFE property; a failure message starts
 * with "WEAKNESS CONFIRMED:". The jobs' handle() is called directly, so the queue's own uniqueness lock does not mask a defect.
 */
final class DrawCourtJobsPocTest extends PaymentTestCase
{
    use ConfirmsQueueDraw;

    private function openDraw(): Draw
    {
        $draw = Draw::factory()->create(['type' => DrawType::ThreeD]);
        $draw->status = DrawStatus::Open;
        $draw->betting_open_at = now()->subHour();
        $draw->betting_close_at = now()->addHour();
        $draw->opened_at = now()->subHour();
        $draw->save();

        return $draw;
    }

    /** A result that one operator ingested but no second operator confirmed. */
    private function ingestedUnconfirmedDraw(): Draw
    {
        $lifecycle = app(DrawLifecycleService::class);
        $draw = $lifecycle->close($this->openDraw());
        $draw->scheduled_at = now()->subMinute();
        $draw->save();
        $draw = $lifecycle->markResultPending($draw);
        app(DrawResultIngestionService::class)->ingest(
            (int) $draw->getKey(), ['first_prize' => '456123', 'bottom_two' => '45'], 'internal', (int) User::factory()->create()->getKey(),
        );

        return $draw->fresh();
    }

    /** @return array<string, mixed> */
    private function certify(int $drawId): array
    {
        return (new CertifyDrawResultJob($drawId, 'POC-CERT-1', ResultSourceType::OfficialOperator))
            ->handle(app(DrawCertificationService::class), app(DrawResultConfirmationService::class));
    }

    /** @return array<string, mixed> */
    private function publish(int $drawId): array
    {
        return (new PublishCertifiedDrawJob($drawId))
            ->handle(app(DrawCertificationService::class), app(DrawPublicationService::class));
    }

    /**
     * P10a - target: CertifyDrawResultJob::handle. Probe: the result is ingested by one operator and sits Pending (the second
     * operator has not confirmed it). Safe property: the job skips in writing and no certification row is created ("never
     * quietly upgrades a draw the court had not confirmed").
     */
    public function test_poc_p10a_certify_job_refuses_a_result_that_was_ingested_but_not_confirmed(): void
    {
        $draw = $this->ingestedUnconfirmedDraw();
        $id = (int) $draw->getKey();

        $this->assertSame(DrawConfirmationStatus::Pending, app(DrawResultConfirmationService::class)->statusOf($id), 'fixture: the result must be Pending');

        $out = $this->certify($id);

        $this->assertSame('not-confirmed', $out['skipped'], 'WEAKNESS CONFIRMED: the job did not refuse an unconfirmed result: '.json_encode($out));
        $this->assertSame(0, DrawCertification::query()->count(), 'WEAKNESS CONFIRMED: a certification row exists for an unconfirmed result');
    }

    /**
     * P10b - same probe after the second operator REJECTED the result (the "early world" the job's docblock names). Measured
     * fixture state: a rejected record moves to history and clears the current slot, so statusOf() is null and no winning
     * numbers were ever written.
     */
    public function test_poc_p10b_certify_job_refuses_a_result_the_court_rejected(): void
    {
        $draw = $this->ingestedUnconfirmedDraw();
        $id = (int) $draw->getKey();
        $rejected = app(DrawResultConfirmationService::class)->reject($id, (int) User::factory()->create()->getKey(), 'poc: wrong card');

        $this->assertSame('rejected', $rejected['status'], 'fixture: the rejection must be recorded');
        $this->assertNull(app(DrawResultConfirmationService::class)->statusOf($id), 'fixture: the rejected record clears the current slot');
        $this->assertNull(DrawCertificationService::fingerprintFor($id), 'fixture: no winning numbers were written');

        $out = $this->certify($id);

        $this->assertSame('not-confirmed', $out['skipped'], 'WEAKNESS CONFIRMED: the job did not refuse a rejected result: '.json_encode($out));
        $this->assertSame(0, DrawCertification::query()->count(), 'WEAKNESS CONFIRMED: a certification row exists for a rejected result');
    }

    /**
     * P10c - target: PublishCertifiedDrawJob::handle. Probe: a CONFIRMED but never certified draw.
     * Safe property: nothing is published ("publishes ONLY certified results").
     */
    public function test_poc_p10c_publish_job_refuses_a_draw_that_was_never_certified(): void
    {
        $draw = $this->confirmQueueDraw($this->openDraw());
        $id = (int) $draw->getKey();

        $this->assertNull(app(DrawCertificationService::class)->liveFor($id), 'fixture: nothing is certified');

        $out = $this->publish($id);

        $this->assertSame('uncertified', $out['skipped'], 'WEAKNESS CONFIRMED: the job did not refuse uncertified paper: '.json_encode($out));
        $this->assertSame(0, DrawPublication::query()->count(), 'WEAKNESS CONFIRMED: a publication row exists for an uncertified draw');
    }

    /**
     * P10d - double dispatch. The queue's uniqueness lock only holds for an hour (uniqueFor = 3600) and a second producer or an
     * operator re-push bypasses it, so the guard that matters is the one inside the services. Probe: run each job twice for one
     * confirmed draw. Safe property: exactly one certification and one publication exist, and the second run reports a replay.
     */
    public function test_poc_p10d_running_certify_and_publish_twice_creates_no_second_certification_or_publication(): void
    {
        $draw = $this->confirmQueueDraw($this->openDraw());
        $id = (int) $draw->getKey();

        $c1 = $this->certify($id);
        $this->assertTrue($c1['certified'], 'fixture: the first certification must succeed: '.json_encode($c1));
        $c2 = $this->certify($id);

        $this->assertTrue($c2['replayed'], 'WEAKNESS CONFIRMED: the second certify run was not a replay: '.json_encode($c2));
        $this->assertSame(1, DrawCertification::query()->where('draw_id', $id)->count(), 'WEAKNESS CONFIRMED: a second certification row was created');

        $p1 = $this->publish($id);
        $this->assertTrue($p1['published'], 'fixture: the first publication must succeed: '.json_encode($p1));
        $p2 = $this->publish($id);

        $this->assertSame(1, DrawPublication::query()->where('draw_id', $id)->count(), 'WEAKNESS CONFIRMED: the second publish run created another publication (first: '.json_encode($p1).', second: '.json_encode($p2).')');
        $this->assertTrue($p2['replayed'] || $p2['skipped'] !== null, 'WEAKNESS CONFIRMED: the second publish run was neither a replay nor a refusal: '.json_encode($p2));
    }
}
