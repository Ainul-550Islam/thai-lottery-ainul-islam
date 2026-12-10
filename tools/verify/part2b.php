<?php
require __DIR__.'/lib.php';
use App\DTOs\Ticket\TicketQrVerificationData;
$q = json_decode((string) @file_get_contents('/tmp/ticket_qr.json'), true);
$meta = json_decode((string) file_get_contents('/tmp/ticket_meta.json'), true);
check('QR decoded from the PDF is the operator envelope for this ticket', is_array($q) && ($q['ticket_reference'] ?? null) === $meta['number'], json_encode($q['ticket_reference'] ?? null));
$svc = app(\App\Services\Ticket\TicketQrVerificationService::class);
try {
    $d = TicketQrVerificationData::fromPayload(ticketReference: $q['ticket_reference'], fingerprint: $q['fingerprint'], nonce: $q['nonce'], drawId: (int) $q['draw_id'], ticketProductId: $q['ticket_product_id'] ?? null, expiresAt: $q['expires_at'] ?? null);
    $svc->verify($d); check('the QR printed in the PDF verifies through the real verification service', true, 'expires_at='.($q['expires_at'] ?? 'null'));
} catch (\Throwable $e) { check('the QR printed in the PDF verifies through the real verification service', false, get_class($e).': '.$e->getMessage()); }
$days = (int) round((strtotime($q['expires_at']) - time()) / 86400);
check('PDF QR lifetime is about 30 days', $days >= 29 && $days <= 30, "$days days");
summary();
