<?php

declare(strict_types=1);

namespace App\Services\Kyc\Center;

use DateTimeImmutable;
use DateTimeInterface;

/*
 * KYC & Verification Center - the rules that turn a member's documents into the state of the page.
 *
 * PURE ON PURPOSE: no query, no config(), no route(), no clock (`now` is passed in), no session. KycCenterService collects
 * the facts (documents, limits, flags) and hands them over; what comes back is "the page state" that the Blade views print
 * and that KycCenterApiPresenter re-prints for programs. Because it is pure it is unit-tested without the framework.
 *
 * Input (all keys optional except what is marked):
 *   now            DateTimeImmutable   the moment the state is judged at (required)
 *   email_verified bool                has the member verified the email address
 *   email_step     'skip'|'verified'   does the platform ask for it (skip = the step is done by definition)
 *   show_reason    bool                may the reviewer's own words reach the member (KYC_SHOW_REJECTION_REASON)
 *   documents      list<array>         id, type, status, filename, submitted_at, decided_at, expires_at, reason, slot, side, pair_id
 *   types          slot => list<{value,label,needs_back}>
 *   upload_urls    slot => web upload path (a slot without one has no upload offered)
 *   limits         array               max_mb, formats, accept, review_hours
 *   activity_limit int
 *   access         list<array>         passed through untouched (rows come from the gates, not from here)
 *   support_24_7   bool
 *
 * What a document's status means here (the member's words, not the database's):
 *   none         nothing uploaded in the slot
 *   under_review a file is in and no decision yet
 *   approved     the reviewer verified it and it has not expired
 *   rejected     the reviewer refused it, OR its own validity date has passed (then the system wording is shown, never free text)
 */
final class KycCenterPresenter
{
    public const EXPIRED_TEXT = 'This document has expired. Please upload a new one.';

    private const DISPLAY_FORMAT = 'M j, Y h:i A';

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function present(array $in): array
    {
        $now = $in['now'] instanceof DateTimeImmutable ? $in['now'] : new DateTimeImmutable('now');
        $showReason = (bool) ($in['show_reason'] ?? false);
        $emailMode = ($in['email_step'] ?? 'skip') === 'verified' ? 'verified' : 'skip';
        $emailVerified = (bool) ($in['email_verified'] ?? false);

        $rows = $this->normalise((array) ($in['documents'] ?? []));
        $docs = $this->slotDocuments($rows, $now, $showReason);
        $types = (array) ($in['types'] ?? []);
        $uploadUrls = (array) ($in['upload_urls'] ?? []);

        $upload = [];
        foreach (KycSlot::cases() as $slot) {
            $url = $uploadUrls[$slot->value] ?? null;
            // An upload is offered only for a slot that has types to choose from AND somewhere to send the file.
            if (is_string($url) && $url !== '' && ((array) ($types[$slot->value] ?? [])) !== []) {
                $upload[$slot->value] = $url;
            }
        }

        $state = $this->state($docs);
        [$steps, $percent] = $this->steps($docs, $state, $emailMode, $emailVerified);

        return [
            'state' => $state,
            'percent' => $percent,
            'steps' => $steps,
            'docs' => $docs,
            'actions' => ['upload' => $upload],
            'types' => $types,
            'limits' => (array) ($in['limits'] ?? []),
            'access' => array_values((array) ($in['access'] ?? [])),
            'activity' => $this->activity($rows, $now, max(0, (int) ($in['activity_limit'] ?? 50))),
            'support' => ['always_available' => (bool) ($in['support_24_7'] ?? false)],
            'email' => ['mode' => $emailMode, 'verified' => $emailVerified],
        ];
    }

    /*
    |----------------------------------------------------------------------
    | Documents
    |----------------------------------------------------------------------
    */

    /**
     * @param  array<int|string, mixed>  $documents
     * @return list<array<string, mixed>>
     */
    private function normalise(array $documents): array
    {
        $rows = [];

        foreach ($documents as $d) {
            if (! is_array($d)) {
                continue;
            }

            $type = (string) ($d['type'] ?? '');
            $slot = KycSlot::tryFrom((string) ($d['slot'] ?? '')) ?? KycSlot::forType($type);

            $rows[] = [
                'id' => (int) ($d['id'] ?? 0),
                'type' => $type,
                'status' => (string) ($d['status'] ?? ''),
                'filename' => (string) ($d['filename'] ?? ''),
                'submitted_at' => $d['submitted_at'] instanceof DateTimeInterface ? $d['submitted_at'] : null,
                'decided_at' => ($d['decided_at'] ?? null) instanceof DateTimeInterface ? $d['decided_at'] : null,
                'expires_at' => ($d['expires_at'] ?? null) instanceof DateTimeInterface ? $d['expires_at'] : null,
                'reason' => trim((string) ($d['reason'] ?? '')),
                'slot' => $slot,
                // Only a card's back side is marked; everything else (including rows from the older upload lanes) counts as the document itself.
                'side' => ($d['side'] ?? null) === 'back' ? 'back' : 'front',
            ];
        }

        return $rows;
    }

    /**
     * The status of ONE row in the member's words: none | under_review | approved | rejected | expired.
     * `expired` is shown as rejected with the system wording (see slotDocuments).
     *
     * @param  array<string, mixed>  $row
     */
    private function rowStatus(array $row, DateTimeImmutable $now): string
    {
        $expires = $row['expires_at'];
        $lapsed = $expires instanceof DateTimeInterface && $expires->getTimestamp() <= $now->getTimestamp();

        return match ($row['status']) {
            'verified' => $lapsed ? 'expired' : 'approved',
            'rejected' => 'rejected',
            'expired' => 'expired',
            default => 'under_review', // pending, under_review, and any word this page does not know: a file is in, no decision
        };
    }

    /**
     * One entry per slot: the newest front document of the slot decides.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    private function slotDocuments(array $rows, DateTimeImmutable $now, bool $showReason): array
    {
        $docs = [];

        foreach (KycSlot::cases() as $slot) {
            $mine = array_values(array_filter(
                $rows,
                static fn (array $r): bool => $r['slot'] === $slot && $r['side'] === 'front',
            ));

            usort($mine, static function (array $a, array $b): int {
                $ta = $a['submitted_at'] instanceof DateTimeInterface ? $a['submitted_at']->getTimestamp() : 0;
                $tb = $b['submitted_at'] instanceof DateTimeInterface ? $b['submitted_at']->getTimestamp() : 0;

                return [$tb, $b['id']] <=> [$ta, $a['id']];
            });

            $row = $mine[0] ?? null;

            if ($row === null) {
                $docs[$slot->value] = [
                    'status' => 'none',
                    'can_upload' => true,
                    'type_value' => '',
                    'type' => '',
                    'filename' => '',
                    'uploaded_at' => '',
                    'uploaded_at_iso' => '',
                    'reason' => '',
                ];

                continue;
            }

            $status = $this->rowStatus($row, $now);
            $reason = '';

            if ($status === 'expired') {
                $reason = self::EXPIRED_TEXT;
                $status = 'rejected';
            } elseif ($status === 'rejected' && $showReason) {
                $reason = (string) $row['reason'];
            }

            $submitted = $row['submitted_at'];

            $docs[$slot->value] = [
                'status' => $status,
                // Only an empty or refused slot takes another file.
                'can_upload' => $status === 'rejected',
                'type_value' => (string) $row['type'],
                'type' => $slot->labelFor((string) $row['type']) ?? (string) $row['type'],
                'filename' => (string) $row['filename'],
                'uploaded_at' => $submitted instanceof DateTimeInterface ? $this->display($submitted) : '',
                'uploaded_at_iso' => $submitted instanceof DateTimeInterface ? $submitted->format('c') : '',
                'reason' => $reason,
            ];
        }

        return $docs;
    }

    /*
    |----------------------------------------------------------------------
    | State, steps, percent
    |----------------------------------------------------------------------
    */

    /**
     * none | in_progress | pending | approved | rejected
     *
     * @param  array<string, array<string, mixed>>  $docs
     */
    private function state(array $docs): string
    {
        $statuses = array_column($docs, 'status');

        if (in_array('rejected', $statuses, true)) {
            return 'rejected';
        }

        if ($statuses !== [] && count(array_filter($statuses, static fn (string $s): bool => $s === 'approved')) === count($statuses)) {
            return 'approved';
        }

        $submitted = count(array_filter($statuses, static fn (string $s): bool => $s !== 'none'));

        if ($submitted === 0) {
            return 'none';
        }

        // Every slot has a file and nothing is refused: the member waits for the reviewer. Otherwise there is still something to upload.
        return $submitted === count($statuses) ? 'pending' : 'in_progress';
    }

    /**
     * Five steps, by position (the API gives them stable keys by that position):
     *   1 Account Created        always done
     *   2 Email Verified         done when verified, or when the platform does not ask (never "current": it blocks nothing)
     *   3 Identity Verification  done when the Government ID is approved AND the selfie is in (under review or approved)
     *   4 Address Verification   done when the Proof of Address is approved
     *   5 Verification Complete  done when every document is approved
     * The first of steps 3-5 that is not done is `current`, the rest `todo`.
     *
     * @param  array<string, array<string, mixed>>  $docs
     * @return array{0: list<array{label: string, state: string}>, 1: int}
     */
    private function steps(array $docs, string $state, string $emailMode, bool $emailVerified): array
    {
        $identity = (string) ($docs['identity']['status'] ?? 'none');
        $address = (string) ($docs['address']['status'] ?? 'none');
        $selfie = (string) ($docs['selfie']['status'] ?? 'none');

        $done = [
            true,
            $emailMode === 'skip' || $emailVerified,
            $identity === 'approved' && in_array($selfie, ['under_review', 'approved'], true),
            $address === 'approved',
            $state === 'approved',
        ];

        $labels = ['Account Created', 'Email Verified', 'Identity Verification', 'Address Verification', 'Verification Complete'];
        $steps = [];
        $currentTaken = false;

        foreach ($labels as $i => $label) {
            if ($done[$i]) {
                $stepState = 'done';
            } elseif ($i >= 2 && ! $currentTaken) {
                $stepState = 'current';
                $currentTaken = true;
            } else {
                $stepState = 'todo';
            }

            $steps[] = ['label' => $label, 'state' => $stepState];
        }

        $percent = (int) round(count(array_filter($done)) / count($done) * 100);

        return [$steps, $percent];
    }

    /*
    |----------------------------------------------------------------------
    | Activity
    |----------------------------------------------------------------------
    */

    /**
     * The member's own history, newest first. A card's back side is not a separate event.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{at: string, at_iso: string, action: string, status: string, details: string}>
     */
    private function activity(array $rows, DateTimeImmutable $now, int $limit): array
    {
        $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['side'] === 'front'));
        usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        $uploads = [];
        $requests = [];
        $approvals = [];
        $refusals = [];

        foreach ($rows as $r) {
            $submitted = $r['submitted_at'];
            $decided = $r['decided_at'] ?? $submitted;
            $status = $this->rowStatus($r, $now);
            $name = (string) $r['filename'];

            if ($submitted instanceof DateTimeInterface) {
                $uploads[] = [$submitted, 'Document Upload', 'success', $name];
            }

            if ($status === 'under_review' && $submitted instanceof DateTimeInterface) {
                $requests[] = [$submitted, 'Verification Request', 'pending', 'Under Review'];
            }

            if (($status === 'approved' || ($status === 'expired' && $r['status'] === 'verified')) && $decided instanceof DateTimeInterface) {
                $approvals[] = [$decided, 'Document Approved', 'success', $name];
            }

            if ($status === 'rejected' && $decided instanceof DateTimeInterface) {
                $refusals[] = [$decided, 'Document Rejected', 'rejected', $name];
            }

            if ($status === 'expired' && $r['expires_at'] instanceof DateTimeInterface) {
                $refusals[] = [$r['expires_at'], 'Document Expired', 'rejected', $name];
            }
        }

        // Generated oldest-kind-first, then reversed: at the same minute a decision reads above the request above the upload.
        $events = array_merge($uploads, $requests, $approvals, $refusals);
        $order = array_keys($events);
        usort($order, static function (int $a, int $b) use ($events): int {
            return [$events[$b][0]->getTimestamp(), $b] <=> [$events[$a][0]->getTimestamp(), $a];
        });

        $items = [];
        foreach ($order as $i) {
            [$at, $action, $status, $details] = $events[$i];
            $items[] = [
                'at' => $this->display($at),
                'at_iso' => $at->format('c'),
                'action' => $action,
                'status' => $status,
                'details' => $details,
            ];
        }

        return array_slice($items, 0, $limit);
    }

    private function display(DateTimeInterface $time): string
    {
        return $time->format(self::DISPLAY_FORMAT);
    }
}
