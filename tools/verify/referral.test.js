const { JSDOM } = require('jsdom'); const fs = require('fs');
const html = fs.readFileSync('/tmp/referral.html', 'utf8'), code = fs.readFileSync('/tmp/jsb/bundle.js', 'utf8');
const realRef = JSON.parse(fs.readFileSync('/tmp/real_referral.json', 'utf8')), realBanks = JSON.parse(fs.readFileSync('/tmp/real_banks.json', 'utf8'));
let pass = 0, fail = 0; const ok = (n, c, d = '') => { (c ? pass++ : fail++); console.log((c ? 'PASS ' : 'FAIL ') + n + (c ? '' : '  -- ' + d)); };
const tick = (ms = 30) => new Promise((r) => setTimeout(r, ms));
const bank = { id: 7, bank_code: 'SCB', account_name: 'Test Player', masked_number: '****1234', status: 'verified', is_default: true, usable_for_withdrawal: true };
const rich = (over = {}) => ({ success: true, message: 'ok', data: { ...realRef.data, currency: 'THB', commission_rate_percent: '5.00', stats: { total_referrals: 2, active_referrals: 1, total_clicks: 40, lifetime_commission: '1234567.5', pending_commission: '10.00', available_commission_balance: '250.00' }, earnings_30d: Array.from({ length: 30 }, (_, i) => ({ date: '2026-11-' + String((i % 28) + 1).padStart(2, '0'), amount: i % 3 ? '0.00' : '12.50' })), team: { items: [{ masked_username: 'u***a', joined_at: '2026-11-01T10:00:00+07:00', is_active: true, commission_generated: '99.90' }, { masked_username: '<img src=x onerror=window.__xss=1>', joined_at: null, is_active: false, commission_generated: '0.00' }], pagination: { current_page: 1, last_page: 2, per_page: 20, total: 22 } }, ...over } });
async function boot({ ref, banks, post }) {
  const dom = new JSDOM(html, { url: 'http://localhost/referral', runScripts: 'outside-only', pretendToBeVisual: true }); const w = dom.window; const calls = [];
  w.fetch = async (url, init = {}) => { calls.push({ url: String(url), init }); const u = String(url);
    if (u.includes('/payout-requests')) { const r = await post(init, calls); if (r instanceof Error) throw r; return mk(r); }
    if (u.includes('/bank-accounts')) return mk(banks); return mk(ref); };
  const mk = (r) => ({ ok: r.status ? r.status < 400 : true, status: r.status || 200, json: async () => (r.body !== undefined ? r.body : r) });
  w.eval(code); await tick(80); return { w, d: w.document, calls };
}
(async () => {
  // S1: the REAL rendered page + the REAL API payloads
  let { w, d, calls } = await boot({ ref: realRef, banks: realBanks, post: async () => ({ status: 500, body: {} }) });
  const q = (id) => d.getElementById(id);
  ok('S1 page reaches data-state=ready with real payloads', d.querySelector('.rf-main').dataset.state === 'ready', d.querySelector('.rf-main').dataset.state);
  ok('S1 referral code shown', q('rf-code').textContent === realRef.data.referral_code, q('rf-code').textContent);
  ok('S1 link input holds the real referral_url', q('rf-url').value === realRef.data.referral_url);
  ok('S1 QR encoder received exactly the server qr_payload', (w.__qrCalls || []).some((c) => c.text === realRef.data.qr_payload) && (w.__qrDraws || []).length > 0);
  ok('S1 zero team shows the empty message, no rows', q('rf-team-empty').hidden === false && q('rf-team').children.length === 0);
  ok('S1 no usable bank account: select disabled, withdraw button disabled', q('rf-bank').disabled === true && q('rf-submit').disabled === true);
  ok('S1 first call carries page and per_page, same-origin credentials', calls[0].url.includes('page=1') && calls[0].url.includes('per_page=20') && calls[0].init.credentials === 'same-origin');
  // S2: rich data (shape-identical to the verified API keys)
  ({ w, d, calls } = await boot({ ref: rich(), banks: { data: { items: [bank, { ...bank, id: 8, usable_for_withdrawal: false }] } }, post: async () => ({ status: 500, body: {} }) }));
  const q2 = (id) => d.getElementById(id);
  ok('S2 money is formatted from strings with grouping', q2('rf-s-lifetime').textContent === 'THB 1,234,567.50', q2('rf-s-lifetime').textContent);
  ok('S2 available commission shown twice', q2('rf-s-available').textContent === 'THB 250.00' && q2('rf-avail').textContent === 'THB 250.00');
  ok('S2 two team rows; username rendered as TEXT (no injected element, no script ran)', q2('rf-team').children.length === 2 && !d.querySelector('#rf-team img') && !w.__xss);
  ok('S2 pager: previous disabled, next enabled, label', q2('rf-prev').disabled && !q2('rf-next').disabled && q2('rf-page').textContent.includes('Page 1 of 2'));
  ok('S2 chart has 30 bars', d.querySelectorAll('#rf-chart rect').length === 30);
  ok('S2 only the usable bank account is listed, default preselected', q2('rf-bank').options.length === 1 && q2('rf-bank').value === '7' && !q2('rf-bank').disabled);
  const type = (v) => { q2('rf-amount').value = v; q2('rf-amount').dispatchEvent(new w.Event('input', { bubbles: true })); };
  type('10.005'); ok('S2 3 decimals rejected', q2('rf-submit').disabled && q2('rf-msg').textContent.includes('like 100'));
  type('250.01'); ok('S2 over the available balance rejected (BigInt cents, no float)', q2('rf-submit').disabled && q2('rf-msg').textContent.includes('more than your available'));
  type('0'); ok('S2 zero rejected', q2('rf-submit').disabled);
  type('250.00'); ok('S2 exactly the available balance accepted', !q2('rf-submit').disabled);
  // S3: idempotency across a network failure, then success
  const seen = []; let n = 0;
  ({ w, d, calls } = await boot({ ref: rich(), banks: { data: { items: [bank] } }, post: async (init) => { seen.push(init); n++; if (n === 1) return new Error('network down'); return { status: 200, body: { success: true, data: {} } }; } }));
  const q3 = (id) => d.getElementById(id); const t3 = (v) => { q3('rf-amount').value = v; q3('rf-amount').dispatchEvent(new w.Event('input', { bubbles: true })); };
  t3('100.50'); q3('rf-payout').dispatchEvent(new w.Event('submit', { cancelable: true, bubbles: true })); await tick(60);
  ok('S3 network failure keeps the form usable and tells the player to retry safely', q3('rf-msg').textContent.includes('retry safely') && !q3('rf-submit').disabled, q3('rf-msg').textContent);
  q3('rf-payout').dispatchEvent(new w.Event('submit', { cancelable: true, bubbles: true })); await tick(80);
  ok('S3 retry sends the SAME X-Idempotency-Key', seen.length === 2 && seen[0].headers['X-Idempotency-Key'] === seen[1].headers['X-Idempotency-Key'] && /^rf-/.test(seen[0].headers['X-Idempotency-Key']), JSON.stringify(seen.map((s) => s.headers['X-Idempotency-Key'])));
  const b = JSON.parse(seen[1].body); ok('S3 body: amount is the typed STRING, account id a number', b.amount === '100.50' && b.member_bank_account_id === 7, seen[1].body);
  ok('S3 request is a POST with JSON content type', seen[1].method === 'POST' && seen[1].headers['Content-Type'] === 'application/json');
  ok('S3 success message, amount cleared', q3('rf-msg').textContent.includes('Withdrawal requested') && q3('rf-amount').value === '');
  // S3b: a different amount gets a NEW key
  seen.length = 0; n = 1; t3('20.00'); q3('rf-payout').dispatchEvent(new w.Event('submit', { cancelable: true, bubbles: true })); await tick(60);
  t3('30.00'); q3('rf-payout').dispatchEvent(new w.Event('submit', { cancelable: true, bubbles: true })); await tick(60);
  ok('S3b a different request gets a different key', seen.length === 2 && seen[0].headers['X-Idempotency-Key'] !== seen[1].headers['X-Idempotency-Key']);
  // S3c: server refusal shows the server message
  ({ w, d } = await boot({ ref: rich(), banks: { data: { items: [bank] } }, post: async () => ({ status: 403, body: { success: false, error: { code: 'age_attestation_required', message: 'An eligible 18+ age attestation is required before this action.' } } }) }));
  const q4 = (id) => d.getElementById(id); q4('rf-amount').value = '10.00'; q4('rf-amount').dispatchEvent(new w.Event('input', { bubbles: true })); q4('rf-payout').dispatchEvent(new w.Event('submit', { cancelable: true, bubbles: true })); await tick(60);
  ok('S3c a refusal shows the server message', q4('rf-msg').textContent.includes('18+ age attestation') && q4('rf-msg').classList.contains('bad'), q4('rf-msg').textContent);
  // S4: load failure
  ({ w, d } = await boot({ ref: { status: 500, body: {} }, banks: realBanks, post: async () => ({ status: 500, body: {} }) }));
  ok('S4 failed load shows the error banner and state=error', d.querySelector('.rf-main').dataset.state === 'error' && d.getElementById('rf-err').hidden === false);
  console.log(`\n${pass + fail} checks, ${pass} passed, ${fail} failed`);
})();
