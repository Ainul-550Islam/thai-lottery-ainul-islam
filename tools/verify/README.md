# tools/verify - executable checks (test database only)

Boots the real application (real HTTP kernel, real database, real Sanctum / session / CSRF) and prints PASS or FAIL per check.
They create users, tickets and draws, so `lib.php` refuses to run unless `APP_ENV` is `local`/`testing` and the database name contains `test`.

    php tools/verify/part1.php    # My Tickets API (bearer), QR mint + verify-once, dashboard endpoint, referral + bank APIs
    php tools/verify/part2a.php   # renders a ticket PDF to /tmp/ticket.pdf
    # decode the QR on the PDF page (pdftoppm -r 200 -png -singlefile /tmp/ticket.pdf /tmp/ticket_page ; python: zxingcpp.read_barcodes -> /tmp/ticket_qr.json)
    php tools/verify/part2b.php   # the QR printed on the PDF must verify through TicketQrVerificationService
    php tools/verify/part3.php    # real login, /referral, /tickets, session-cookie API calls, PDF download route, access control

Needs: fakerphp/faker (your factories use fake()), mpdf/qrcode. Test-environment switches used by web.php: the login captcha is turned off
(`auth_security.captcha.enabled=false`) and Vite is stubbed (no build manifest needed). Neither is changed in your application.

## gold-referral.js in jsdom (optional, needs node + `npm i jsdom esbuild`)
    php tools/verify/dump_real.php          # writes /tmp/referral.html (the real rendered page) and the real API JSON
    # bundle resources/js/gold-referral.js with esbuild to /tmp/jsb/bundle.js, stand-ins for ./vendor/qr-encoder.js and ./ui/toast.js
    node tools/verify/referral.test.js      # 25 checks: formatting, validation, idempotency key reuse, XSS, error states

## The real-money licence gate on the real route table
    php tools/verify/gate.php     # three states over the guarded routes without URL parameters: REAL_MONEY_ENABLED off / on without a licence / on with a licence

## GLO tickets and the bKash callback
    php tools/verify/part4.php    # GLO printed tickets in My Tickets (some checks use stubbed checkers, marked in the output)
    php tools/verify/part5.php    # bKash signed state + callback refusals (bKash HTTP is faked; no provider is contacted)
    php tools/verify/part6.php    # Nagad API mode against a local simulation of the documented RSA protocol (no provider is contacted)

## The money journey
    php tools/verify/journey.php  # deposit -> bets -> four-eyes result -> settlement -> My Tickets, LIVE and DISABLED payouts (the bank slip answer is a test double; needs ledger accounts seeded)

## Money out
    php tools/verify/journey_withdrawal.php  # bank account -> staff verification -> request (funds reserved) -> approval -> completion -> replay (the bank transfer itself is not exercised)

## v3: draw-date search, CSV export, VIP tier, promo, route existence
    php tools/verify/part7.php    # real kernel + MySQL, like part4. NOT executed where it was written (no Laravel/MySQL there): linted only; the framework-free classes behind it have PHPUnit tests that did run
