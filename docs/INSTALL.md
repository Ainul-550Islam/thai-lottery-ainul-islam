# thai-lottery - final bundle

What is in it
1. **My Tickets Center**: the pages plus the real, read-only API they call (`api.v1.player.tickets`, `api.v1.player.tickets.show`).
2. **The real-money licence gate, actually wired.** `config/real_money.php` has always promised that real-money routes answer
   403 `REAL_MONEY_NOT_LICENSED` without a complete licence. Nothing enforced it (details below). Now `GuardRealMoneyRoutes` does.
3. Two readiness-catalogue entries that reported things that were not true, and two dead route names in the dashboard view.

## Install (Git Bash, from the project root)

1. Extract this zip over the project root.
2. `bash tools/apply.sh --dry-run`     (shows every change, writes nothing)
3. `bash tools/apply.sh`               (patches `routes/api.php`, `routes/web.php`, `vite.config.*`, `bootstrap/app.php`,
                                        `config/real_money.php`, `config/operations_readiness.php`, `dashboard-gold.blade.php`)
4. `php artisan config:clear && php artisan optimize:clear`
5. `php artisan route:list --name=tickets`      (expect 6 `player.tickets.*` and 2 `api.v1.player.tickets*`)
6. `npm run build`
7. `php artisan test tests/Unit/Player/TicketCenter tests/Unit/Http/Middleware tests/Feature/RealMoney`
8. Your own go-live checks: `php artisan money:technical-readiness`, `php artisan payments:readiness`,
   `php artisan operations:readiness-report`, and your lifecycle proof test.

The script is idempotent, locates every anchor before writing anything (a mismatch changes nothing and names the file), keeps each
file's line endings (`routes/api.php` is CRLF, the rest LF), copies each changed file to `<file>.bak-apply`, lints the result and
restores the backups if anything fails. By hand instead: `tools/snippets/`. Delete `routes/player-tickets.php` if you copied v1.
`dashboard-gold.blade.php` is deliberately NOT in the zip: the script edits two route names inside it in place.

## BEHAVIOUR CHANGE: read before deploying

- While `REAL_MONEY_ENABLED` is not exactly `true`, **nothing changes** (the gate steps aside; `RealMoneyGate` keeps refusing with its own codes).
- While it is `true`, the **30 guarded routes** answer 403 `REAL_MONEY_NOT_LICENSED` (JSON for the API, a redirect back with a flash
  for the web forms) unless ALL of these are set and valid: `REAL_MONEY_LICENSE_ISSUER`, `_SCOPE`, `_EXPIRY` (a future date),
  `_COUNTRIES` (must include your `payment.country`, e.g. `TH`), `_SIGNATURE`. **The licence values are yours to supply; this
  bundle cannot and does not invent them.** The gate answers even an anonymous caller (group middleware runs before `auth`, and a
  gate that waited for the user would fail open for bearer tokens).
- **Your own tests.** An HTTP test that opens the switch and posts to a guarded route now needs a licence:
  `use Tests\Concerns\WithRealMoneyLicense;` then `config(['real_money.enabled' => true]); $this->grantRealMoneyLicense();`.
  Tests that call the money services directly never pass through the gate. I could not run your suite (not in the zips), so
  expect to touch a few HTTP-level tests; every failure will say `REAL_MONEY_NOT_LICENSED`.

### What was wrong, found by running the real route table
- `EnforceRealMoneyLicense` (`real_money.license`) was attached to **no route**, and `real_money.guarded_routes` was **read by nothing**.
  The only runtime protection was the master switch.
- **4 of the 8 names in `guarded_routes` matched no route** (`api.deposit.store`, `api.withdrawal.store`, `api.bet.store`,
  `api.bulk-bet.store`), so even a wired gate would have covered 4 routes (the web ones) while 30 routes move money.
- `EnforceRealMoneyLicense` declared the return type `Illuminate\Http\Response|JsonResponse`: the moment it was attached, every
  licensed web form that redirects (every deposit / withdrawal / bet form) would have thrown a **TypeError**. Fixed.
- It never passed the site's country to `LicenseService::assertLicensed()`, so a licence for other countries opened this one. Fixed.

### Guarded (30) and left unguarded on purpose
- **Money in:** `player.deposit.store|proof`, `api.v1.deposits.store|proof`, `api.v1.wallet.deposit`, `api.v1.payments.intents.create`,
  `api.v1.deposit.{promptpay.generate, bank-transfer.intent, crypto.address, slip.verify, verify-slip, truemoney.redeem}`.
- **Money out:** `player.withdraw.store`, `api.v1.withdrawals.store`, `api.v1.withdrawal.request`, `api.v1.wallet.withdraw`,
  `api.v1.me.referral-center.payout-requests.store` (it delegates to `WithdrawalRequestWithHoldService`, so it is a withdrawal).
- **Stakes:** `player.bets.purchase(.alias)`, `api.v1.bets.{purchase, purchase-bulk, permutations.purchase, amend}`,
  `api.v1.games.bets.store`, `api.v1.lotto.bets.place`, `api.v1.me.bet-slip.confirm`, `api.v1.player.history.rebet`,
  `api.v1.glo-l6.{purchases.store, reservations.store, reservations.confirm}`.
- **Not guarded, each with its reason in `tests/Feature/RealMoney/RealMoneyGuardedRoutesTest.php`:** inbound provider webhooks
  (money already moved must still be recorded), admin and staff routes, cancellations and refunds (blocking them would trap a
  player's money), prize claims, bank-account binding, Cash<->Win pocket transfers and wallet conversions (no money enters,
  leaves or is staked). **Decisions for you and your counsel:** (a) withdrawal requests are guarded because the original list had
  them, which means a lapsed licence also blocks players from withdrawing; (b) coupon and loyalty redemptions grant promotional
  credit and are left unguarded. To change either, edit `real_money.guarded_routes` and the allowlist in that test.
- That test fails when a guarded name matches no route, and when any new POST behind `adult` + `legal.current` is neither guarded
  nor on the allowlist, so the list cannot rot silently again.

## Readiness catalogue (`config/operations_readiness.php`)
- `payment.promptpay` asked for `payment.gateways.promptpay.target`, a key that does not exist, so it was always `LANE_NOT_DECLARED`,
  and its note said the inbound driver was not built although the SCB/KBank webhook chain exists. It now tracks `merchant_id` and
  says how a deposit is really credited. If one of your tests pins the old lane, update that test.
- `otp.account` described an SMS / e-mail OTP feature that does not exist (nothing reads `account.otp`); removed, with a comment.
  The second factor that is built is TOTP (`security:readiness-check`).

## What this bundle cannot fix (needs something from outside the code)
- **bKash / Nagad API mode** can never be ready: callback authentication is not implemented, and it cannot be written honestly without
  the providers' specification and a sandbox. It stays fail-closed (manual mode only; Bangladesh market only).
- **SCB payouts:** `THAI_PAYOUT_SCB_TRANSFER_PATH` / `_STATUS_PATH` default to empty; take them from the bank's contract documentation.
- **PromptPay auto-credit** only happens when SCB or KBank actually sends signed notifications to `/api/v1/payments/bank-webhook/{scb|kbank}`:
  that is a registration with the bank, plus `KBANK_WEBHOOK_SECRET` / `SCB_WEBHOOK_SECRET`.
- **TrueMoney** is configured as an unofficial API (`TRUEMONEY_ACKNOWLEDGE_UNOFFICIAL_API`); Stripe needs its three secrets;
  slip verification needs the EasySlip / SlipOK keys or manual admin approval; official results need the GLO base URL.
- **The licence itself, bank contracts and whether real-money betting is lawful in your market** are not code. I am not a lawyer.
- Not done, and why: the **Referral Program** sidebar item has no player page (the agent portal answers 403 to non-agents);
  `dashboard-gold.blade.php` points `data-endpoint` at `api.v1.player.dashboard`, which does not exist (only `.summary` and `.wagers`).
  The page renders from its inline `$state`, so this matters only for refresh; I do not have `gold-dashboard.js` to confirm.

## My Tickets Center API

    GET /api/v1/player/tickets?tab=purchased|saved|shared|history|verification&range=7d|30d|90d|all&page=1&per_page=10&q=
    GET /api/v1/player/tickets/{ticket_number}?range=30d

`auth:sanctum`, `active`, `throttle:api`; the pages authenticate with the session cookie like the other portal APIs. The body is the
bare `TicketCenterState` that `gold-tickets.js` documents; errors use the `ApiResponse` envelope; a ticket that is not yours answers
404, identical to one that does not exist. Purchased = every ticket in the range; saved = active `glo_saved_tickets`; shared = a
share that is active and not expired; history = cancelled/expired tickets or a completed/cancelled draw. A win is a bet that is
`won` with `actual_payout > 0`; prize = the exact sum of those payouts; money is a decimal string, never a float; stats cover all
your tickets in the range, and a percentage delta is `null` when the previous window is empty. `qr`, `downloadUrl` and the GLO
`issuer` mark are omitted on purpose: no code mints a QR for an operator ticket, there is no download endpoint, and
`PrizeVerificationService` forbids labelling an operator ticket as GLO. GLO printed tickets (`glo_tickets`) are not listed.

## How it was checked, and what was not

Run in a sandbox with PHP 8.3, your real `app/`, `routes/`, `config/`, `bootstrap/` and the Laravel 12 / Symfony 7.3 classes:
- 19 PHPUnit tests (ticket status, money, ranges, deltas).
- 15 tests running the real ticket service on Eloquent + SQLite with your models (407 assertions): owner isolation, foreign bets on my
  ticket, soft-deleted draw, USD ticket, expired shares, pagination, search wildcards, stats, no writes.
- 10 checks running `gold-tickets.js` in jsdom against that service's JSON.
- 14 PHPUnit tests of the licence gate (50 assertions) with the real `LicenseService` and real Request / Route objects, including
  the redirect-return regression and the country check.
- The gate through the real route table (732 routes: web + api + thai_rails) under 7 environment scenarios, with the patched
  `bootstrap/app.php` and `config/`: with the switch closed no route changes; with it open and no / expired / unsigned /
  wrong-country licence exactly the 30 guarded routes answer 403 with the right code and the other 702 are untouched; with a valid
  licence nothing is refused; plus the browser-form redirect path.
- The route-table test above, and three deliberate breakages it catches (a dead name, a removed guard, a new unguarded money route).
- Your own readiness code on the patched config: PromptPay now reports `NOT_CONFIGURED` / `CONFIGURED`, never `LANE_NOT_DECLARED`.
- The patcher on pristine copies of your files (dry run, apply, second run, line endings, lint, mismatch, lint-failure restore).

NOT run, because it was not possible here: MySQL and your migrations (not in the zips; column names come from the model docblocks and
casts), the real Laravel HTTP kernel, Sanctum, sessions and CSRF (the gate was run in a router harness that mirrors the patched group
registration), `AppServiceProvider`'s real licence binding (mirrored), Blade rendering, `npm run build`, your existing test suite, and any
real provider or bank. After installing, open `/tickets` logged in and check the network tab for `/api/v1/player/tickets?tab=purchased` = 200.

## Roll back

Restore the `<file>.bak-apply` copies (`routes/api.php`, `routes/web.php`, `bootstrap/app.php`, `config/real_money.php`,
`config/operations_readiness.php`, `vite.config.js`, `dashboard-gold.blade.php`) and delete the new files. `EnforceRealMoneyLicense.php`
is overwritten by this zip; its old version attached to no route, so restoring it from git changes nothing at runtime.
