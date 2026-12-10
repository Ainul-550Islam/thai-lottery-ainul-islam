<?php
// Shared setup for the money journey: a Thai (THB) test configuration and an eligible player created through the REAL API gates.
require __DIR__.'/lib.php';
use App\Models\{User, Wallet};
use Illuminate\Http\Request;

function journeyConfig(): void
{
    config(['real_money.enabled' => true,
        'real_money.license' => ['issuer' => 'Test Licensing Authority', 'scope' => 'thai-lottery-betting', 'expiry' => date('Y-m-d', strtotime('+1 year')), 'countries' => 'TH', 'signature' => 'test-signature'],
        'real_money.authorized_countries' => ['TH'], 'finance.currency.player_currencies' => ['THB'],
        'payment.gateways.bank_transfer.enabled' => true,
        'payment.gateways.bank_transfer.settlement' => ['bank_name' => 'Test Bank', 'account_number' => '1234567890', 'account_name' => 'Thai Lottery Test Co', 'instructions' => 'Transfer the exact amount and upload the slip.']]);
}

/** A player who passed the 18+ attestation and accepted the CURRENT legal documents through POST /api/v1/legal/consents. */
function eligiblePlayer(): array
{
    $u = User::factory()->create(); $tok = $u->createToken('t')->plainTextToken;
    $req = Request::create('/', 'POST', ['age_attestation' => '1'], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
    app(\App\Services\Legal\AgeVerificationService::class)->attest($u, $req, '1990-01-01', 'account_settings');
    $docs = api('GET', '/api/v1/legal/documents/current', null, $tok);
    $list = $docs['json']['data']['documents'] ?? $docs['json']['data'] ?? [];
    $by = []; foreach ((array) $list as $d) { if (is_array($d) && isset($d['document_type'])) { $by[$d['document_type']] = $d; } }
    $body = ['terms' => true, 'privacy_notice' => true, 'terms_version' => $by['terms']['version'] ?? '', 'terms_hash' => $by['terms']['content_hash'] ?? '', 'privacy_version' => $by['privacy']['version'] ?? ($by['privacy_notice']['version'] ?? ''), 'privacy_hash' => $by['privacy']['content_hash'] ?? ($by['privacy_notice']['content_hash'] ?? '')];
    $c = api('POST', '/api/v1/legal/consents', $body, $tok);
    $w = Wallet::factory()->create(['user_id' => $u->id, 'currency' => 'THB']);

    return ['user' => $u, 'token' => $tok, 'wallet' => $w, 'consent' => $c, 'docTypes' => array_keys($by)];
}

/**
 * An eligible Thai player whose wallet holds $amount THB, credited through the REAL deposit API and the REAL BankSlipVerificationService
 * (request -> slip match -> approval -> Payment captured -> ledger credit). Only the bank's answer is SIMULATED (a test provider returns a
 * matching, valid slip); nothing contacts a bank or a slip provider. Needs the ledger accounts seeded (LedgerAccountSeeder).
 */
function fundedPlayer(string $amount = '1000.00'): array
{
    journeyConfig();
    config(['slip_verification.enabled' => true, 'slip_verification.provider' => 'easyslip', 'slip_verification.auto_credit' => true, 'slip_verification.max_age_minutes' => 30,
        'slip_verification.receiving_accounts' => [['bank' => 'SCB', 'account_last_digits' => '6789', 'name' => 'Thai Lottery Test Co']], 'slip_verification.providers.easyslip.token' => 'test-token', 'slip_verification.providers.easyslip.timeout' => 12]);
    $p = eligiblePlayer();
    $d = api('POST', '/api/v1/deposits', ['amount' => $amount, 'method' => 'bank_transfer', 'currency' => 'THB', 'idempotency_key' => 'journey-dep-'.bin2hex(random_bytes(6))], $p['token']);
    $dep = \App\Models\Deposit::query()->where('user_id', $p['user']->id)->latest('id')->first();
    $fake = new class($amount) implements \App\Services\Payment\Slip\SlipVerificationProviderInterface {
        public function __construct(private string $amount) {}
        public function name(): string { return 'simulated-easyslip'; }
        private function ok(): \App\DTOs\Payment\SlipVerificationResult { return new \App\DTOs\Payment\SlipVerificationResult(transRef: 'SIMTRX'.strtoupper(bin2hex(random_bytes(8))), amount: $this->amount, currency: 'THB', slipDateTime: \Carbon\CarbonImmutable::now()->subMinute(), sendingBank: 'KBANK', receiverAccountMasked: 'xxx-x-x6789', receiverName: 'Thai Lottery Test Co', senderName: 'Somchai Test', rawSanitised: [], valid: true, duplicate: false, receivingBank: 'SCB'); }
        public function verifyQr(string $payload): \App\DTOs\Payment\SlipVerificationResult { return $this->ok(); }
        public function verifyImage(\Illuminate\Http\UploadedFile|string $image): \App\DTOs\Payment\SlipVerificationResult { return $this->ok(); }
    };
    $svc = new \App\Services\Payment\BankSlipVerificationService(app(\App\Services\Uploads\UploadQuarantineService::class), app(\App\Services\Uploads\UploadScanService::class), app(\App\Services\Fraud\FraudDetectionService::class), $fake, app(\App\Services\Finance\DepositApprovalService::class), app(\App\Services\Finance\DepositCompletionService::class), app(\App\Services\Audit\AuditLogService::class));
    $v = $svc->verify($p['user'], null, 'SIMULATED-QR-PAYLOAD', $amount, '127.0.0.1', null);
    $p['deposit'] = $dep; $p['depositResponse'] = $d; $p['slip'] = $v;

    return $p;
}
