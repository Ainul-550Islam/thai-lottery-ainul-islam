# thai-lottery - complete bundle v2

v1 (the final bundle: My Tickets Center + the real-money licence gate) plus what v1 listed as missing and that can be written as code:

| New | Files |
|---|---|
| **Referral Program page for players** (the sidebar item used to open the agent portal, which answers 403 to non-agents) | `ReferralPageController`, `player/referral/index.blade.php`, `gold-referral.js`, `gold-referral.css`; sidebar now points at `player.referral`. It uses the EXISTING member API (`api.v1.me.referral-center.show`, `...payout-requests.store`, `api.v1.me.bank-accounts.index`); the withdrawal request keeps an idempotency key across retries |
| **`api.v1.player.dashboard`** (named by `dashboard-gold.blade.php`, did not exist) | `PlayerDashboardStateService` (the `$state` code moved out of `PlayerWebController::dashboard()` unchanged), `PlayerDashboardStateController`; the controller now calls the service, so page and endpoint cannot disagree |
| **Ticket `qr`** (v1 said no code mints one: `TicketQrVerificationService::attest()` does) | `PlayerTicketCenterService` adds `qr` = the signed operator envelope, omitted for tickets `verify()` refuses (cancelled / expired / invalid). Expiry: `ticket_verification.qr_ttl_seconds` (default 900). Minting writes nothing; the nonce is spent only when someone verifies the code |
| **Ticket `downloadUrl` + the download itself** | `player.tickets.download` -> `TicketDownloadController` -> `TicketPdfService` (mPDF, fonts from `config/legal_pdf.php`, QR valid `ticket_verification.qr_download_ttl_days`, default 30). Owner only; another player's ticket answers 404 |
| **GLO printed tickets in My Tickets** (v1 listed operator tickets only) | `GloTicketRows` + changes in `PlayerTicketCenterService`: the player's `glo_tickets` are merged into the purchased and history lists (newest first, exact pages and totals), counted in the stat cards, shown with `issuer: "GLO"` (gold-tickets.js already renders it) and opened by their `ticket_reference`. Read only. **The prize is never computed here**: win or loss comes from `GloPublicResultService::checkSixDigit` (L6) / `GloN3TicketChecker` (N3), and only for a result whose source is OFFICIAL_SOURCE_VERIFIED or INTERNAL_RECONCILED; a fixture or unverified result leaves the ticket `pending`. `prize` is the NET of a PAID claim; the "winnings" total adds paid claims only. No QR and no download for GLO tickets (they are GLO's tickets) |
| **bKash callback authentication** | `ProviderCallbackState` (signed, expiring token), `BkashCallbackController`, public route `payments.bkash.callback`, and `BkashGateway` now sends `callbackURL = /payments/bkash/callback/{state}` (no query string). A return without a valid state for that gateway is refused before any bKash call. A valid one goes through YOUR `parseWebhook` (original checkout + bKash execute and query: amount, currency, invoice, trxID, status) and then `processWebhookPayload` (settles once). The generic bKash webhook ingress stays closed. `BkashGateway::status()` is unchanged (still not ready): open it only after a bKash sandbox run |
| **Nagad API mode** (the old driver posted a plain payload that Nagad rejects) | `NagadCheckoutClient` (initialize / complete / verify; `sensitiveData` RSA-encrypted to the Nagad PG key, merchant RSA-SHA256 signature, the PG's signature on every answer is required and verified), `NagadCheckout` (the gateway checkout, and `verifiedPayload` = original-checkout proof first, then Nagad's verify API: order, payment reference, merchant, amount, status 000, issuer reference), `NagadCallbackController` + public route `payments.nagad.callback` (same signed state as bKash), `DepositCheckoutService::lockedNagadSettlement`, and `NagadGateway::initiateDeposit` API branch now calls it (manual mode untouched). Settings: `NAGAD_MERCHANT_ID`, `NAGAD_PRIVATE_KEY` (merchant RSA private key), `NAGAD_PUBLIC_KEY` (Nagad PG public key), `NAGAD_BASE_URL` / `NAGAD_SANDBOX`. The order id sent to Nagad is the deposit reference with letters and digits only. `NagadGateway::status()` is unchanged (not ready) |

## Install (Git Bash, project root)
1. Extract this zip over the project root.
2. `bash tools/apply.sh --dry-run` then `bash tools/apply.sh` (v1: licence gate + My Tickets Center). **Run this first**: v2 adds its assets next to v1's in `vite.config.*`.
3. `composer require mpdf/qrcode` (mPDF draws the ticket QR with it; mPDF 8.3 throws without it)
4. `bash tools/apply-v2.sh --dry-run` then `bash tools/apply-v2.sh`
5. `php artisan optimize:clear`
6. `php artisan route:list --name=referral` / `--name=tickets.download` / `--name=api.v1.player.dashboard` (one route each)
7. `npm run build`
Roll back: restore the `<file>.bak-apply2` copies and delete the new files.

## What was and was NOT checked (read before deploying)
Run in a sandbox built from YOUR zips: PHP 8.4.28 compiled from php-src, MySQL 8.0.46, Laravel 12.74.0, Sanctum 4.5.0, Spatie Permission 6.25.0,
mPDF 8.3.1 + mpdf/qrcode 1.2.2, fakerphp/faker 1.24.1. The Filament admin UI is not installed there (AdminPanelProvider removed and
`FilamentUser`/`Panel` shimmed in the sandbox only; your files are untouched).

Executed and passed:
- All migrations of `database.zip` on MySQL 8.0.46. `tools/apply.php` (v1) and `tools/apply-v2.php` on your files; the real route table lists
  `api.v1.player.tickets(.show)`, `api.v1.player.dashboard`, `player.referral`, `player.tickets.download`, each with the intended middleware.
- `tools/verify/part1.php` (26 checks, real kernel + Sanctum bearer): list/detail, 401, foreign ticket 404, decimal-string price, `downloadUrl`,
  `qr` present, **the QR verifies once and its second use is refused**, no QR on a cancelled ticket, dashboard endpoint body equals the service
  state and is `no-store`, referral-center keys and `{data: ...}` envelope, bank-accounts.
- `tools/verify/part2a/2b` (3 checks): the PDF produced by `TicketPdfService`, its QR **decoded from the rendered page** (zxing) equals the ticket's
  operator envelope and verifies through the real `TicketQrVerificationService`; lifetime 30 days.
- `tools/verify/part3.php` (20 checks, real `POST /login` with CSRF and cookies): `/referral` and `/tickets` render; the sidebar links to `/referral`;
  session-cookie requests authenticate the referral, tickets and dashboard APIs; the PDF route returns an attachment; another player's ticket 404;
  logged-out requests redirect to login; a payout POST without the CSRF header is refused (419).

- `tools/verify/gate.php`: the v1 licence gate on the real route table (12 guarded routes without URL parameters, bearer token). REAL_MONEY_ENABLED off:
  the requests reach the next layer (here the 18+ attestation, 403 `age_attestation_required`). On without a licence: 403 `REAL_MONEY_NOT_LICENSED`
  (`real_money.license.issuer_missing`). On with a complete licence for TH: the gate lets them through to the same next layer. A fully eligible player
  (18+ attestation, current legal consent, KYC) completing a deposit, a bet or a withdrawal was NOT run.

- `tools/verify/part4.php` (25 checks): GLO tickets through the real kernel: 2 operator + 6 GLO tickets merged newest first, page 2 of 3 exact, total 8, history tab = completed/cancelled
  draws only, saved tab has no GLO rows, search by number, stats total, detail by reference, another player's GLO ticket 404, no qr/download on GLO rows, operator rows keep theirs, and
  a player without GLO tickets takes the unchanged operator path. The win/lose mapping, the paid-claim NET prize, winnings total, N3 and the fixture exclusion were run with STUBBED checkers
  (the matching engines are yours); open / cancelled / unverified-result paths ran on your real services.
- `tools/verify/part5.php` (20 checks): the signed state (round trip, forged signature, tampered payload, expired, other gateway, garbage); the REAL `BkashGateway::initiateDeposit` (bKash HTTP faked)
  sends a callbackURL whose state verifies to that deposit and user; a garbage / expired / foreign-gateway state answers 403; cancel and failure returns, a missing paymentID and a mismatched user
  redirect to the failure/cancel page; a success return without a recorded original checkout is refused; none of these made bKash execute or query a payment, and the wallet did not move;
  the generic bKash webhook ingress still refuses (422 `Provider callback authentication is not ready`).

- `tools/verify/part6.php` (25 checks): Nagad against a LOCAL simulation of the documented protocol with real RSA keys: the simulated Nagad decrypts `sensitiveData` with its key and verifies the merchant signature (initialize and complete),
  the client decrypts the answer, verifies the PG signature (tampered, unsigned and wrong-key answers are rejected), PEM and bare base64 keys work, the REAL `NagadGateway::initiateDeposit` returns the redirect and sends a callback URL whose state
  verifies to the deposit, missing keys fail closed, and garbage / expired / bKash-state returns, Aborted / Failed, a missing payment reference, a foreign order id and a foreign user are all refused with no verify request to Nagad and no wallet movement;
  the generic Nagad ingress stays closed. **This proves my client is self-consistent and follows the documented envelope; it does not prove Nagad accepts it.**

**Clean-room run of this exact zip**: a copy of your uploaded files, `tools/apply.php` (v1) then `tools/apply-v2.php` from scratch (v2 applied a second time changes nothing), the 31 PHP files that differ from yours linted without error, 749 routes registered with every
route named above, and then every script in `tools/verify` on that tree: part1 26/26, part2a + part2b 4/4, part3 20/20, part4 25/25, part5 20/20, part6 25/25, journey 12/12, journey_withdrawal 13/13, referral jsdom 25/25: 170 checks, 0 failures.
(Sandbox only: PHP 8.4.28 built from source, MySQL 8.0.46, the Filament admin UI not installed, login captcha off and Vite stubbed for the page checks, the slip provider's and the banks' answers simulated.)

Found and fixed by running it (both were in the first v2 zip): the QR service was never injected (Laravel 12's container does not inject a defaulted,
unbound constructor parameter; now `PlayerTicketCenterService::wired()`), and the PDF used an mPDF class that does not exist (now mPDF's own
`<barcode type="QR">`, which needs `mpdf/qrcode`).

- `tools/verify/referral.test.js` (25 checks): `gold-referral.js` in jsdom against the REAL rendered `/referral` HTML and the real API payloads (plus
  shape-identical rich data): money formatting from strings, amount validation with BigInt cents, the same `X-Idempotency-Key` on a retry after a network
  failure and a new key for a different request, server refusal text shown, XSS-safe team rows, error banner. It found one bug (the server's answer
  to a withdrawal was wiped by form validation); fixed.

NOT run: `gold-referral.js` in a real browser (jsdom only; the project's `qr-encoder.js` and `toast.js` were stood in), `npm run build`, `dashboard-gold.blade.php` and `gold-dashboard.js` (not in your zips, so the
dashboard PAGE was not rendered; the endpoint was), Thai glyphs in the PDF (Sarabun is not in the zips; DejaVu fallback ran), your own test suite,
the Filament admin, and every real provider or bank. A fresh player's payout request answers 403 `age_attestation_required` until the 18+
attestation exists (the real gate working); a payout that actually pays was not run. **No real-money flow was run and none is claimed to work.**

Also NOT run: the bKash happy path (a genuine original checkout recorded by `DepositCheckoutService`, then bKash execute/query, then the wallet credit; it needs bKash sandbox credentials and the full deposit
admission chain), and a GLO ticket winning or losing against the REAL matching engine (that needs a result with verified maker/checker provenance; here the checkers were stubbed).

## The money journey, executed on a real database (`tools/verify/journey.php`, 12 checks)
A new Thai (THB) player goes through: 18+ attestation and the current legal documents (`POST /api/v1/legal/consents`), `POST /api/v1/deposits` (bank transfer), the slip match and credit (real `BankSlipVerificationService`; **only the bank's slip answer is a test double**),
`POST /api/v1/bets/purchase` x2, a result entered by one operator and confirmed by another (four eyes), publication, `RealPrizeSettlementService::settle`, and My Tickets. Observed: wallet 1000.00 -> 950.00 after 50.00 of stakes -> 2750.00 after the 1800.00 win;
ledger 1 -> 3 -> 4 entries; the same `client_key` is a replay; settling twice pays once; My Tickets (history) shows `winning` 1800.00 and `not_winning` and agrees with the ledger.

Money out, `tools/verify/journey_withdrawal.php` (13 checks): a bank account is registered (`pending_verification`, number masked), an unverified account is refused, below the 1000.00 minimum is refused, staff verify the account, a 1000.00 withdrawal is requested
(201 pending; balance 3000.00, **reserved 1000.00**, available 2000.00), the same `idempotency_key` is a replay, a second request above the available balance is refused, a different staff member approves, it is marked processing and completed with the bank reference
(wallet 2000.00, one ledger entry, nothing reserved), and completing again is a replay with no second debit. The transfer to the bank itself is not exercised: staff record the reference.

Two gaps in the slip rail, found by running it and fixed by `tools/apply-v2.php` (`BankSlipVerificationService`): the API stores `provider_reference = BANK-SLIP-<reference>` at initiation, but the slip credit accepted only an empty or identical reference
(`slip_deposit_no_longer_creditable`), and it never captured the Payment before completing the deposit (`deposit_original_evidence_conflict`). Before the patch every verified slip ended in "manual review" and nothing was ever credited.

Deployment facts the run exposed (NOT patched; they are yours to decide):
1. `finance.prize_payout.safety_mode` defaults to `DISABLED`: a settlement then records the win as a **pending payout with no wallet** and marks the draw settled. Switching to `LIVE` afterwards does **not** pay it (`settle()` answers alreadySettled). Set `LIVE` **before the first settlement**; held payouts go through `PayoutApprovalService` / `ApprovedWalletPayoutService` (not run here).
2. A bet needs a `number_limits` row for its draw, bet type and number, or the risk engine refuses with `MISSING_LIMIT` (422 `risk_rejected`). I found no code that creates them; an operator or a seed must.
3. `SystemChartOfAccountsSeeder` fails on the current schema (it writes `account_number`, the table has `code`); `LedgerAccountSeeder` worked. Without ledger accounts the first credit fails with `ledger_account_missing`.
4. `POST /api/v1/lotto/bets/place` always answers 503 `NOT_CONFIGURED`: `ThaiLotteryBettingController` takes `?BulkBetService $bulkBets = null`, and Laravel 12 does not inject a defaulted, unbound parameter. `POST /api/v1/bets/purchase` is the endpoint that works. Not patched, because I could not tell whether anything calls it.
5. A deposit and every other money route stay behind the 18+ attestation and the current legal consent (`age_attestation_required`, 428 until accepted); the slip provider's receiver mask must end with the account's last four digits.

## Still not proven / not written
- **Nagad and bKash against the providers themselves**: written to their documented APIs and run against local simulations only. Before enabling either, run ONE sandbox payment end to end (deposit -> Nagad/bKash page -> return -> wallet credit once) and only then flip `status()`.
- Not run: the transfer to the bank and any real provider, the release of held prize payouts through `PayoutApprovalService` / `ApprovedWalletPayoutService`, the reconciliation reports, KYC rules beyond a normal player (`kyc_detained` was false), and the large-prize four-eyes thresholds. Run end to end: deposit -> bet -> result -> settlement -> wallet, and bank account -> withdrawal -> approval -> completion (above).
- Provider credentials, bank paths (SCB), webhook registrations and the licence values are configuration, not code.
