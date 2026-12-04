/**
 * Draws & Results page (gold theme) — pairs with resources/views/player/draws-gold.blade.php.
 * PAGE ONLY: it never touches your header / sidebar / footer / layout.
 *
 * RULE: no invented numbers. Every figure comes from the server state (inline <script id="dr-state"> for the
 * first paint, then #dr-root[data-endpoint] for background refreshes); anything missing renders as an empty
 * state, never as sample data. The state is built server-side from the published results of each lottery
 * (App\Services\DrawsResults\DrawsResultsStateService).
 *
 * @typedef {{lottery?:string,label?:string,drawNo:string,at:string|null,date?:string|null,balls:string[],url?:string|null,sample?:boolean}} Latest
 * @typedef {{drawNo:string,at:string|null,date?:string|null,balls:string[],jackpot?:string|number|null,url?:string|null,sample?:boolean}} HistoryRow
 * @typedef {{lottery:string,title?:string,drawNo:string|null,drawAt:string|null}} Upcoming
 * @typedef {{
 *   serverNow?: string,                             // server clock at response time: corrects a wrong device clock
 *   live: null|{lottery:string,title?:string,drawNo:string|null,drawAt:string|null,streamUrl?:string|null},  // GLO-bound video card
 *   upcoming?: Record<string, Upcoming|null>,       // next draw per lottery (glo | s88 | lao | pcso); null = no schedule
 *   nearest?: string|null,                          // lottery whose next draw is soonest
 *   latest: Latest[],                               // grouped per lottery, newest first (the page picks per tab)
 *   history: Record<string, HistoryRow[]>,          // "Draw Results by Lottery" (keys: glo | s88 | lao | pcso)
 *   drawDates: string[],                            // 'YYYY-MM-DD' (Asia/Bangkok), union of all lotteries
 *   drawDatesBy?: Record<string, string[]>,         // the same per lottery (calendar follows the selected tab)
 *   sources?: Record<string, 'ok'|'empty'|'unavailable'>,
 *   sample?: boolean                                // true when a shown row is demo data (never in production)
 * }} DrawsState
 * Realtime: window.TLDraws.render(state) accepts the same object (or the API envelope). When Laravel Echo is on the
 * page (window.Echo) the page also listens on the public `draws` channel and refreshes at once when a result is
 * published (draws.results.updated, draw.result.published); without Echo the background refresh below covers it.
 * Background refresh: data-poll seconds (0 = off); also on tab focus and right after a countdown reaches zero.
 *
 * ONE FILE, THREE PAGES (so no extra Vite entry is needed): this file runs the overview (#dr-root), the Results History
 * page (#dh-root, second block at the end of the file) and does nothing on the server-rendered draw page.
 */
(() => {
    'use strict';
    const root = document.getElementById('dr-root');
    if (!root || root.dataset.drInit === '1') return;
    root.dataset.drInit = '1';

    const $ = (s, c = root) => c.querySelector(s);
    const $$ = (s, c = root) => [...c.querySelectorAll(s)];
    const el = (t, c, x) => { const e = document.createElement(t); if (c) e.className = c; if (x != null) e.textContent = x; return e; };
    const pad = (n) => String(n).padStart(2, '0');

    const TZ = 'Asia/Bangkok';
    const IMG = (root.dataset.img || '').replace(/\/$/, '');
    const META = {
        glo: { label: 'GLO L6', logo: 'draws-row-glo.png' },
        s88: { label: 'Speed 88', logo: 'draws-row-s88.png' },
        lao: { label: 'Lao-Hanoi 4D', logo: 'draws-row-lao.png' },
        pcso: { label: 'PCSO 6D', logo: 'draws-row-pcso.png' },
    };
    const fParts = new Intl.DateTimeFormat('en-GB', { timeZone: TZ, day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
    const fDay = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' });

    const valid = (iso) => !!iso && !Number.isNaN(Date.parse(iso));

    /* The countdown must follow the SERVER clock, not a player's device clock (a phone that is 3 minutes slow would
       otherwise show a draw 3 minutes late). skew = serverNow - deviceNow, refreshed with every state. */
    let skew = 0;
    const now = () => Date.now() + skew;

    const fNext = new Intl.DateTimeFormat('en-US', { timeZone: TZ, weekday: 'short', month: 'short', day: '2-digit' });
    const fYear = new Intl.DateTimeFormat('en-US', { timeZone: TZ, year: 'numeric' });
    const fHM = new Intl.DateTimeFormat('en-GB', { timeZone: TZ, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
    /** "Tue, Dec 01 · 15:00" (the year is added only when it is not the current one) */
    const fmtNext = (iso) => {
        if (!valid(iso)) return '';
        const d = new Date(iso);
        const y = fYear.format(d);
        const yearPart = y !== fYear.format(new Date(now())) ? `, ${y}` : '';
        return `${fNext.format(d)}${yearPart} · ${fHM.format(d)}`;
    };
    const fmtDT = (iso) => {
        if (!valid(iso)) return '—';
        const p = Object.fromEntries(fParts.formatToParts(new Date(iso)).map((x) => [x.type, x.value]));
        return `${p.day}-${p.month}-${p.year} ${p.hour}:${p.minute}`;
    };
    /** a row's date & time; when only the date is known, only the date (never an invented time) */
    const fmtRow = (r) => {
        if (valid(r.at)) return fmtDT(r.at);
        const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(r.date || '');
        return m ? `${m[3]}-${m[2]}-${m[1]}` : '—';
    };
    const money = (n) => (n != null && n !== '' && Number.isFinite(Number(n)) ? '฿ ' + Number(n).toLocaleString('en-US') : '—');
    /** Real draw references are long ("DR-20261116-1500", "SPEED88-20261123-1215"). The design has room for a short
        number, so a reference that ends in a date (and time) is shown as YYMMDD-HHMM; the full reference stays in the
        link and in the tooltip. Anything else (e.g. a plain sequence number) is shown as it is. */
    const compactNo = (ref) => {
        const s = String(ref == null ? '' : ref);
        const m = /^(?:.*?-)?(\d{4})(\d{2})(\d{2})(?:-(\d{2})(\d{2}))?$/.exec(s);
        return m ? `${m[1].slice(2)}${m[2]}${m[3]}${m[4] ? `-${m[4]}${m[5]}` : ''}` : s;
    };
    const safeUrl = (u) => (typeof u === 'string' && (u.startsWith('/') || u.startsWith(location.origin + '/')) ? u : null);

    /** @type {DrawsState|null} */
    let S = null;
    let active = 'all';
    let sub = 'glo';
    let stream = null;
    let calView = (() => { const [y, m] = fDay.format(new Date()).split('-').map(Number); return { y, m: m - 1 }; })();
    let inflight = false;
    let pollTimer = 0;
    let zeroAt = '';            // the draw time whose countdown last reached zero (results are expected soon after)
    const POLL = Math.max(0, Number(root.dataset.poll) || 0) * 1000;

    const srcOf = (k) => ((S && S.sources) || {})[k];
    const EMPTY = {
        none: 'No results published yet.',
        noneTab: 'No published results for this lottery yet.',
        down: 'Results are temporarily unavailable.',
    };

    /* ---------- Latest Results ---------- */
    /** "All Lotteries": the newest row of each lottery (4 at most). A lottery tab: its own newest rows. */
    function latestRows() {
        const all = S.latest || [];
        if (active !== 'all') return all.filter((r) => r.lottery === active).slice(0, 4);
        const seen = new Set();
        const out = [];
        all.forEach((r) => { if (!seen.has(r.lottery)) { seen.add(r.lottery); out.push(r); } });
        return out.slice(0, 4);
    }
    function emptyText(k) {
        const keys = k === 'all' ? Object.keys(META) : [k];
        if (keys.every((x) => srcOf(x) === 'unavailable')) return EMPTY.down;
        return k === 'all' ? EMPTY.none : EMPTY.noneTab;
    }
    /** The balls of one row. The design has ball layouts for 1-6 digits; a longer result (not a format any of the four
        lotteries uses) is shown whole as one plain pill instead of being cut, squeezed or overflowing the row. */
    function ballsOf(bs, digits, cls, ids) {
        if (digits.length > 6) { bs.append(el('i', 'dr-ball-txt', digits.join(''))); return 1; }
        digits.forEach((x, i) => bs.append(el('i', ids ? ids(i) : cls, x)));
        return digits.length;
    }
    function renderLatest() {
        const ul = $('#dr-lr');
        const rows = latestRows();
        if (!rows.length) {
            ul.replaceChildren(el('li', 'empty', emptyText(active)));
            return;
        }
        ul.replaceChildren(...rows.map((r) => {
            const key = META[r.lottery] ? r.lottery : 'glo';
            const m = META[r.lottery] || { label: r.label || r.lottery, logo: null };
            const digits = (r.balls || []).map(String);
            const li = el('li');
            li.dataset.k = key;
            if (r.sample) { li.classList.add('is-sample'); li.title = 'Sample (demo) result'; }
            const lg = m.logo ? Object.assign(el('img', 'lg'), { src: `${IMG}/${m.logo}`, alt: '' }) : el('span', 'lg', String(m.label).slice(0, 3).toUpperCase());
            const no = el('strong', 'no');
            no.title = r.drawNo || '';
            const href = safeUrl(r.url);
            if (href) no.append(Object.assign(el('a', null, compactNo(r.drawNo)), { href })); else no.textContent = compactNo(r.drawNo);
            const bs = el('div', 'bs');
            const n = ballsOf(bs, digits, 'dr-ball-n');
            li.dataset.n = String(Math.min(Math.max(n, 1), 6));
            li.append(lg, el('b', 'nm', r.label || m.label), no, el('span', 'dt', fmtRow(r)), bs);
            return li;
        }));
    }

    /* ---------- Draw Results by Lottery ---------- */
    function renderBy() {
        $$('.dr-st').forEach((b) => { const on = b.dataset.k === sub; b.classList.toggle('on', on); b.setAttribute('aria-selected', String(on)); });
        const rows = ((S.history || {})[sub] || []).slice(0, 4);
        const tb = $('#dr-tb');
        if (!rows.length) {
            tb.replaceChildren(el('div', 'dr-tb-empty', srcOf(sub) === 'unavailable' ? EMPTY.down : 'No draw results for this lottery yet.'));
            return;
        }
        tb.replaceChildren(...rows.map((r) => {
            const row = el('div', 'dr-tr');
            if (r.sample) { row.classList.add('is-sample'); row.title = 'Sample (demo) result'; }
            const no = el('span');
            no.title = r.drawNo || '';
            const href = safeUrl(r.url);
            if (href) no.append(Object.assign(el('a', null, compactNo(r.drawNo)), { href })); else no.textContent = compactNo(r.drawNo);
            const w = el('span', 'wn');
            ballsOf(w, (r.balls || []).map(String), null, (i) => (i % 2 ? 'b' : null));
            row.append(no, el('span', null, fmtRow(r)), w, el('span', 'jp', money(r.jackpot)));
            return row;
        }));
    }

    /* ---------- Results Calendar ---------- */
    function renderCal() {
        const { y, m } = calView;
        // the calendar follows the selected tab: one lottery's draw days, or all of them
        const dates = new Set(active === 'all' ? (S.drawDates || []) : ((S.drawDatesBy || {})[active] || []));
        const today = fDay.format(new Date(now()));
        $('#dr-cm').textContent = new Date(Date.UTC(y, m, 1)).toLocaleDateString('en-US', { month: 'long', year: 'numeric', timeZone: 'UTC' });
        const lead = new Date(Date.UTC(y, m, 1)).getUTCDay();
        let todayRow = -1;
        const cells = [];
        for (let i = 0; i < 42; i += 1) {
            const d = new Date(Date.UTC(y, m, 1 - lead + i));
            const iso = d.toISOString().slice(0, 10);
            const c = el('span', 'd', String(d.getUTCDate()));
            if (d.getUTCMonth() !== m) c.classList.add('o');
            if (dates.has(iso)) { c.classList.add('r'); c.title = 'Draw day'; }
            if (iso === today) { c.classList.add('t'); c.setAttribute('aria-current', 'date'); todayRow = Math.floor(i / 7); }
            cells.push(c);
        }
        const weeks = cells.length === 42 && cells[35].classList.contains('o') ? 5 : 6; // 6th week fully outside the month
        const g = $('#dr-cg');
        g.replaceChildren(...Array.from({ length: weeks }, (_, w) => {
            const wk = el('div', 'wk');
            wk.append(...cells.slice(w * 7, w * 7 + 7));
            return wk;
        }));
        // the card shows 4 weeks at a time: keep the week that has "today" in view
        const rowH = g.scrollHeight / weeks;
        g.scrollTop = todayRow > 3 ? (todayRow - 1) * rowH : 0;
    }

    /* ---------- Live panel (video) + countdown ---------- */
    /** The video card is GLO's broadcast: its title and stream come from S.live. */
    function renderLive() {
        const L = S.live;
        $('#dr-vt').textContent = (L && (L.title || (META[L.lottery] && META[L.lottery].label))) || META.glo.label;
        root.classList.toggle('no-live', !L);
        stream = L && typeof L.streamUrl === 'string' && /^https:\/\//i.test(L.streamUrl) ? L.streamUrl : null;
        const play = $('#dr-play');
        play.disabled = !stream;
        $('#dr-video').classList.toggle('no-stream', !stream);
        play.title = stream ? 'Play live draw' : 'Live stream is not available right now';
        if (!stream) closeStream();
    }

    /** The draw the countdown card shows: the selected lottery's next draw, or (All) the soonest one of any lottery.
        Chosen with the corrected server clock, so a draw that has just passed gives way to the one after it. */
    function pickNext() {
        const U = S.upcoming || {};
        if (active !== 'all') return U[active] || null;
        const list = Object.values(U).filter((u) => u && valid(u.drawAt));
        const future = list.filter((u) => Date.parse(u.drawAt) > now()).sort((a, b) => Date.parse(a.drawAt) - Date.parse(b.drawAt));
        if (future.length) return future[0];
        return list.sort((a, b) => Date.parse(b.drawAt) - Date.parse(a.drawAt))[0] || null;   // all past: the latest one, counting 00:00:00
    }
    function renderCountdown() {
        const n = pickNext();
        const k = n && META[n.lottery] ? n.lottery : (active !== 'all' ? active : 'glo');
        const m = META[k] || META.glo;
        const title = (n && n.title) || m.label;
        $('#dr-nt').textContent = `${title} Draw No.`;
        const no = $('#dr-nno');
        no.textContent = n && n.drawNo ? compactNo(n.drawNo) : '—';
        no.title = n && n.drawNo ? n.drawNo : '';
        no.classList.toggle('is-long', no.textContent.length > 7);
        $('#dr-nat').textContent = n ? fmtNext(n.drawAt) : '';
        $('#dr-cd').dataset.at = n && valid(n.drawAt) ? n.drawAt : '';
        const ball = $('#dr-ball');
        if (ball) ball.src = `${IMG}/${k === 'glo' ? 'draws-glo-ball.png' : m.logo}`;
        tick();
    }
    const parts = (iso) => { const t = Math.max(0, Math.floor((Date.parse(iso) - now()) / 1000)); return [Math.floor(t / 3600), Math.floor((t % 3600) / 60), t % 60]; };
    function tick() {
        const cd = $('#dr-cd');
        const at = cd.dataset.at;
        const p = at ? parts(at) : [0, 0, 0];
        $$('[data-p]', cd).forEach((n, i) => { n.textContent = pad(p[i]); });
        cd.classList.toggle('is-long', p[0] >= 100);   // a draw days away has a 3-digit hour count
        if (at && !p[0] && !p[1] && !p[2] && zeroAt !== at) {
            // the draw time has arrived: read the state again in a moment (the result may already be published)
            zeroAt = at;
            setTimeout(() => refresh(true), 2500);
            schedulePoll();
        }
    }

    /* ---------- Stream (only when the server supplied an https URL) ---------- */
    function openStream() {
        if (!stream) return;
        const f = document.createElement('iframe');
        f.src = stream; f.title = 'Live draw stream';
        f.allow = 'autoplay; fullscreen; picture-in-picture'; f.allowFullscreen = true;
        f.referrerPolicy = 'strict-origin-when-cross-origin';
        f.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation allow-popups');
        const box = $('#dr-frame'); box.replaceChildren(f); box.hidden = false;
        $('#dr-stop').hidden = false; $('#dr-video').classList.add('is-streaming');
    }
    function closeStream() {
        const box = $('#dr-frame'); box.replaceChildren(); box.hidden = true;
        $('#dr-stop').hidden = true; $('#dr-video').classList.remove('is-streaming');
    }
    const toggleStream = () => ($('#dr-frame').hidden ? openStream() : closeStream());

    /* ---------- render + load ---------- */
    const unwrap = (j) => (j && typeof j === 'object' && j.success === true && j.data && typeof j.data === 'object' ? j.data : j);
    /** @param {DrawsState} s */
    function render(s) {
        S = unwrap(s) || { live: null, latest: [], history: {}, drawDates: [] };
        if (valid(S.serverNow)) skew = Date.parse(S.serverNow) - Date.now();
        const firstWithData = Object.keys(META).find((k) => ((S.history || {})[k] || []).length);
        if (!((S.history || {})[sub] || []).length && firstWithData) sub = firstWithData;
        root.dataset.sample = S.sample ? '1' : '0';
        renderLive(); renderCountdown(); renderLatest(); renderBy(); renderCal();
    }
    function readInline() {
        const node = document.getElementById('dr-state');
        const text = node ? node.textContent.trim() : '';
        return text && text !== 'null' ? JSON.parse(text) : null;
    }
    let firstLoad = true;
    async function load() {
        if (firstLoad) {   // first paint: the state the server already put in the page
            firstLoad = false;
            const inline = readInline();
            if (inline) return inline;
        }
        const url = root.dataset.endpoint;
        if (!url) {
            const inline = readInline();
            if (inline) return inline;
            throw new Error('No draws data');
        }
        const r = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store' });
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
    }
    /** @param {boolean} [background] a failed background read keeps the last good data on screen (no error banner) */
    async function refresh(background = false) {
        if (inflight) return;
        inflight = true;
        try { const next = await load(); root.dataset.state = 'ready'; render(next); }
        catch (e) {
            console.error('[draws-gold]', e);
            if (!background || !S) root.dataset.state = 'error';   // never show sample numbers after a failed load
        } finally { inflight = false; }
    }

    /* ---------- background refresh ----------
       Every data-poll seconds while the tab is visible; every 10 s from 2 minutes before a draw until 5 minutes after
       its time (that is when a result appears); immediately when a hidden tab comes back. */
    function pollDelay() {
        const soon = Object.values((S && S.upcoming) || {}).some((u) => u && valid(u.drawAt) && Math.abs(Date.parse(u.drawAt) - now()) < 120000);
        const justDrawn = valid(zeroAt) && now() - Date.parse(zeroAt) < 300000;
        return soon || justDrawn ? Math.min(POLL, 10000) : POLL;
    }
    function schedulePoll() {
        clearTimeout(pollTimer);
        if (!root.dataset.endpoint || POLL <= 0) return;
        pollTimer = setTimeout(async () => { if (!document.hidden) await refresh(true); schedulePoll(); }, pollDelay());
    }
    document.addEventListener('visibilitychange', () => {
        if (document.hidden || !root.dataset.endpoint || POLL <= 0) return;
        refresh(true); schedulePoll();
    });

    /* ---------- layout mode ----------
       WIDE  (>= 1000px of room): fixed 1240px design canvas, scaled with CSS zoom so it looks like the screenshot.
       FLUID (<  1000px)        : real responsive grid done entirely in CSS (tablet 2 columns, phone 1 column) — nothing to compute here.
       BREAK must match `@container drpage (width >= 1000px)` in draws-gold.css. */
    const DESIGN_W = 1240;   // width of the design canvas (1 px == 1 px of the screenshot)
    const BREAK = 1000;
    const canvas = $('#dr-canvas');
    const hasZoom = !!(window.CSS && CSS.supports && CSS.supports('zoom', '1'));
    let mode = '';
    const room = () => {
        const cs = getComputedStyle(root);
        return root.clientWidth - parseFloat(cs.paddingLeft || 0) - parseFloat(cs.paddingRight || 0);
    };
    function fit() {
        const w = room();
        if (w <= 0) return;
        const next = w >= BREAK ? 'wide' : 'fluid';
        if (next === 'wide') {
            const z = Math.floor((w / DESIGN_W) * 10000) / 10000;
            root.style.setProperty('--dr-z', String(z));
            if (!hasZoom) { // very old browsers: scale with transform instead
                canvas.style.transformOrigin = '0 0';
                canvas.style.transform = `scale(${z})`;
                root.style.height = `${Math.ceil(canvas.offsetHeight * z)}px`;
            }
        } else {
            root.style.removeProperty('--dr-z');
            canvas.style.transform = '';
            root.style.height = '';
        }
        if (next !== mode) {   // the calendar shows 4 weeks (wide) or all weeks (fluid): re-place the "today" week
            mode = next;
            root.dataset.layout = next;
            if (S) renderCal();
        }
    }
    if ('ResizeObserver' in window) new ResizeObserver(fit).observe(root); else window.addEventListener('resize', fit);
    fit();

    /* ---------- links to Results History ----------
       "Results History", "View All", "Past Results" and "View Calendar" open the history of the lottery that is selected
       here (and "View Calendar" the month the calendar is showing), instead of dropping that context. */
    const histLinks = $$('[data-hist]').filter((a) => (a.getAttribute('href') || '#').charAt(0) !== '#');
    histLinks.forEach((a) => { a.dataset.base = a.getAttribute('href'); });
    function updateHistLinks() {
        histLinks.forEach((a) => {
            try {
                const u = new URL(a.dataset.base, location.origin);
                if (active !== 'all') u.searchParams.set('lottery', active); else u.searchParams.delete('lottery');
                if (a.hasAttribute('data-hist-month')) u.searchParams.set('month', `${calView.y}-${pad(calView.m + 1)}`);
                a.setAttribute('href', u.pathname + u.search);
            } catch (e) { /* keep the original link */ }
        });
    }

    /* ---------- realtime (only when Laravel Echo is on the page) ---------- */
    function listenRealtime(attempt = 0) {
        const echo = window.Echo;
        if (!echo || typeof echo.channel !== 'function') {
            if (attempt < 5) setTimeout(() => listenRealtime(attempt + 1), 2000);   // Echo may be set up a moment after this file
            return;
        }
        try {
            let timer = 0;
            const nudge = () => { clearTimeout(timer); timer = setTimeout(() => refresh(true), 600); };   // one refresh for a burst of events
            echo.channel('draws').listen('.draws.results.updated', nudge).listen('.draw.result.published', nudge);
        } catch (e) { console.warn('[draws-gold] realtime unavailable', e); }
    }

    /* ---------- events ---------- */
    $('#dr-tabs').addEventListener('click', (e) => {
        const t = e.target.closest('.dr-tab'); if (!t || !S) return;
        active = t.dataset.k;
        $$('.dr-tab').forEach((b) => { const on = b === t; b.classList.toggle('on', on); b.setAttribute('aria-selected', String(on)); });
        if (active !== 'all') sub = active;
        renderLatest(); renderBy(); renderCal(); renderCountdown(); updateHistLinks();
    });
    $('#dr-sts').addEventListener('click', (e) => { const t = e.target.closest('.dr-st'); if (!t || !S) return; sub = t.dataset.k; renderBy(); });
    $('.dr-cn').addEventListener('click', (e) => {
        const b = e.target.closest('button[data-m]'); if (!b || !S) return;
        const d = new Date(Date.UTC(calView.y, calView.m + Number(b.dataset.m), 1));
        calView = { y: d.getUTCFullYear(), m: d.getUTCMonth() };
        renderCal(); updateHistLinks();
    });
    $('#dr-play').addEventListener('click', toggleStream);
    $('#dr-pause').addEventListener('click', () => { if (stream) toggleStream(); });
    $('#dr-stop').addEventListener('click', closeStream);
    $('#dr-vfs').addEventListener('click', () => { // fullscreen only makes sense for the live frame, not for the poster
        const f = $('#dr-frame');
        if (document.fullscreenElement) document.exitFullscreen();
        else if (!f.hidden && f.requestFullscreen) f.requestFullscreen();
    });

    setInterval(tick, 1000);
    window.TLDraws = { render, refresh, fit };
    tick();
    updateHistLinks();
    listenRealtime();
    refresh().then(schedulePoll);
})();

/* ===========================================================================================================
   Results History page (#dh-root) — pairs with resources/views/player/draws-gold-history.blade.php

   The first page of data is already in the page (#dh-state); tabs, month arrows and the pager read the JSON endpoint
   (data-endpoint) and keep the address bar in step (?lottery=&month=&page=), so a reload or a shared link opens the same
   view. Nothing here decides what is public: every row is exactly what the endpoint returned, and a row whose result is
   not publicly verified yet arrives as `pending` with no numbers and is shown as such.

   @typedef {{drawNo:string,at:string|null,date:string|null,balls:string[],extras:{label:string,balls:string[]}[],jackpot:string|null,url:string|null,sample:boolean,status:'published'|'pending'}} HistoryRow
   @typedef {{lottery:string,page:number,perPage:number,from:string,to:string|null,month:string|null,total:number,lastPage:number,rows:HistoryRow[]}} HistoryPage
   =========================================================================================================== */
(() => {
    'use strict';
    const root = document.getElementById('dh-root');
    if (!root || root.dataset.dhInit === '1') return;
    root.dataset.dhInit = '1';

    const $ = (s, c = root) => c.querySelector(s);
    const $$ = (s, c = root) => [...c.querySelectorAll(s)];
    const el = (t, c, x) => { const e = document.createElement(t); if (c) e.className = c; if (x != null) e.textContent = x; return e; };
    const pad = (n) => String(n).padStart(2, '0');

    const TZ = root.dataset.tz || 'Asia/Bangkok';
    const ENDPOINT = root.dataset.endpoint || '';
    const LOTS = ['glo', 's88', 'lao', 'pcso'];
    const NAMES = { glo: 'GLO L6', s88: 'Speed 88', lao: 'Lao-Hanoi 4D', pcso: 'PCSO 6D' };
    const MSG = {
        loading: 'Loading…',
        none: 'No published results yet.',
        noneMonth: (label) => `No draws in ${label}.`,
        down: 'Results history is temporarily unavailable.',
        pending: 'Result pending verification',
    };

    const fParts = new Intl.DateTimeFormat('en-GB', { timeZone: TZ, day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
    const fDay = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' });
    const fMonth = new Intl.DateTimeFormat('en-US', { timeZone: 'UTC', month: 'long', year: 'numeric' });

    const valid = (iso) => !!iso && !Number.isNaN(Date.parse(iso));
    const fmtDT = (iso) => {
        const p = Object.fromEntries(fParts.formatToParts(new Date(iso)).map((x) => [x.type, x.value]));
        return `${p.day}-${p.month}-${p.year} ${p.hour}:${p.minute}`;
    };
    /** a row's date & time; when only the date is known, only the date (never an invented time) */
    const fmtRow = (r) => {
        if (valid(r.at)) return fmtDT(r.at);
        const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(r.date || '');
        return m ? `${m[3]}-${m[2]}-${m[1]}` : '—';
    };
    const money = (n) => (n != null && n !== '' && Number.isFinite(Number(n)) ? '฿ ' + Number(n).toLocaleString('en-US') : '—');
    /** same short form as the overview: a reference that ends in a date (and time) is shown as YYMMDD-HHMM */
    const compactNo = (ref) => {
        const s = String(ref == null ? '' : ref);
        const m = /^(?:.*?-)?(\d{4})(\d{2})(\d{2})(?:-(\d{2})(\d{2}))?$/.exec(s);
        return m ? `${m[1].slice(2)}${m[2]}${m[3]}${m[4] ? `-${m[4]}${m[5]}` : ''}` : s;
    };
    const safeUrl = (u) => (typeof u === 'string' && (u.startsWith('/') || u.startsWith(location.origin + '/')) ? u : null);
    const monthLabel = (ym) => { const [y, m] = ym.split('-').map(Number); return fMonth.format(new Date(Date.UTC(y, m - 1, 1))); };
    const shiftMonth = (ym, delta) => { const [y, m] = ym.split('-').map(Number); const d = new Date(Date.UTC(y, m - 1 + delta, 1)); return `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}`; };
    const thisMonth = () => fDay.format(new Date()).slice(0, 7);
    const windowFrom = /^\d{4}-\d{2}/.test(root.dataset.windowFrom || '') ? root.dataset.windowFrom.slice(0, 7) : '0000-00';

    /* ---------- state ---------- */
    let lottery = LOTS.includes(root.dataset.lottery) ? root.dataset.lottery : 'glo';
    let month = /^\d{4}-(0[1-9]|1[0-2])$/.test(root.dataset.month || '') ? root.dataset.month : null;
    let page = Math.max(1, parseInt(root.dataset.page, 10) || 1);
    const perPage = Math.max(1, parseInt(root.dataset.perPage, 10) || 20);
    /** @type {HistoryPage|null} */ let data = null;
    let seq = 0;
    let ctl = null;
    let loaded = false;   // has any page of data been shown yet

    /* ---------- render ---------- */
    function ballsInto(box, digits, cls) {
        const list = (digits || []).map(String);
        if (list.length > 12) { box.append(el('i', `${cls} dh-ball-txt`, list.join(''))); return; }   // not a format any of the four uses: one whole pill, never cut
        list.forEach((x) => box.append(el('i', cls, x)));
    }
    function renderTabs() {
        root.dataset.lot = lottery;
        $$('#dh-tabs .dh-tab').forEach((b) => { const on = b.dataset.k === lottery; b.classList.toggle('on', on); b.setAttribute('aria-selected', String(on)); });
    }
    function renderBar() {
        $('#dh-month').textContent = month ? monthLabel(month) : 'All dates';
        $('#dh-prev-m').disabled = month !== null && month <= windowFrom;   // from "All dates" the arrow goes to this month
        $('#dh-next-m').disabled = month === null || month >= thisMonth();
        $('#dh-all').hidden = month === null;
        const n = data ? data.total : null;
        $('#dh-count').textContent = n == null ? '' : `${n.toLocaleString('en-US')} ${n === 1 ? 'draw' : 'draws'}`;
    }
    function renderRows() {
        const body = $('#dh-body');
        const empty = $('#dh-empty');
        const rows = (data && data.rows) || [];
        let sample = false;
        body.replaceChildren(...rows.map((r) => {
            const tr = el('tr');
            if (r.sample) { tr.classList.add('is-sample'); tr.title = 'Sample (demo) result'; sample = true; }

            const no = el('td', 'no');
            no.title = r.drawNo || '';
            const href = safeUrl(r.url);
            if (href) no.append(Object.assign(el('a', null, compactNo(r.drawNo)), { href })); else no.textContent = compactNo(r.drawNo);

            const wn = el('td', 'wn');
            if (r.status === 'pending' || !(r.balls || []).length) {
                wn.append(el('span', 'pending', MSG.pending));
            } else {
                const box = el('div', 'dh-balls');
                ballsInto(box, r.balls, 'dh-ball');
                (r.extras || []).forEach((x) => {
                    if (!(x.balls || []).length) return;
                    const ex = el('span', 'dh-extra');
                    ex.append(el('small', null, x.label));
                    ballsInto(ex, x.balls, 'dh-ball');
                    box.append(ex);
                });
                wn.append(box);
            }

            const jp = el('td', 'jp', money(r.jackpot));
            if (r.jackpot == null || r.jackpot === '') jp.classList.add('none');
            tr.append(no, el('td', 'dt', fmtRow(r)), wn, jp);
            return tr;
        }));
        root.dataset.sample = sample ? '1' : '0';

        if (rows.length) { empty.hidden = true; return; }
        empty.hidden = false;
        const busy = $('#dh-panel').getAttribute('aria-busy') === 'true';
        empty.textContent = data ? (month ? MSG.noneMonth(monthLabel(month)) : MSG.none) : (busy ? MSG.loading : MSG.down);
    }
    function renderPager() {
        const pager = $('#dh-pager');
        const last = data ? data.lastPage : 1;
        pager.hidden = !data || last <= 1;
        $('#dh-pg').textContent = data ? `Page ${data.page} of ${last}` : '';
        $('#dh-prev').disabled = !data || data.page <= 1;
        $('#dh-next').disabled = !data || data.page >= last;
    }
    function render() { renderTabs(); renderBar(); renderRows(); renderPager(); }

    /* ---------- load ---------- */
    const query = (want) => {
        const p = new URLSearchParams({ lottery: want.lottery, page: String(want.page), per_page: String(perPage) });
        if (want.month) p.set('month', want.month);
        return p;
    };
    function syncUrl() {
        const p = new URLSearchParams({ lottery });
        if (month) p.set('month', month);
        if (page > 1) p.set('page', String(page));
        try { history.replaceState(history.state, '', `${location.pathname}?${p}`); } catch (e) { /* not essential */ }
    }
    /** @param {{lottery?:string, month?:string|null, page?:number}} [change] */
    async function load(change = {}) {
        if (!ENDPOINT) return;
        const want = { lottery, month, page, ...change };
        const mine = ++seq;
        if (ctl) ctl.abort();
        ctl = new AbortController();
        $('#dh-panel').setAttribute('aria-busy', 'true');
        try {
            const r = await fetch(`${ENDPOINT}?${query(want)}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin', cache: 'no-store', signal: ctl.signal,
            });
            const j = await r.json().catch(() => null);
            if (mine !== seq) return;   // a newer request replaced this one
            if (!r.ok || !j || j.success !== true || !j.data) throw new Error(`HTTP ${r.status}`);
            data = j.data;
            ({ lottery, month, page } = want);
            loaded = true;
            root.dataset.state = 'ready';
            $('#dh-panel').setAttribute('aria-busy', 'false');
            render(); syncUrl();
        } catch (e) {
            if (e && e.name === 'AbortError') return;
            if (mine !== seq) return;
            console.error('[draws-history]', e);
            root.dataset.state = 'error';   // the last good page stays on screen
            $('#dh-panel').setAttribute('aria-busy', 'false');
            if (!loaded) render();
        }
    }

    /* ---------- events ---------- */
    $('#dh-tabs').addEventListener('click', (e) => {
        const t = e.target.closest('.dh-tab');
        if (t && t.dataset.k !== lottery) load({ lottery: t.dataset.k, page: 1 });
    });
    $('#dh-prev-m').addEventListener('click', () => load({ month: month === null ? thisMonth() : shiftMonth(month, -1), page: 1 }));
    $('#dh-next-m').addEventListener('click', () => { if (month !== null) load({ month: shiftMonth(month, 1), page: 1 }); });
    $('#dh-all').addEventListener('click', () => load({ month: null, page: 1 }));
    $('#dh-prev').addEventListener('click', () => { if (data && data.page > 1) load({ page: data.page - 1 }); });
    $('#dh-next').addEventListener('click', () => { if (data && data.page < data.lastPage) load({ page: data.page + 1 }); });

    /* ---------- realtime (only when Laravel Echo is on the page) ---------- */
    function listenRealtime(attempt = 0) {
        const echo = window.Echo;
        if (!echo || typeof echo.channel !== 'function') {
            if (attempt < 5) setTimeout(() => listenRealtime(attempt + 1), 2000);
            return;
        }
        try {
            let timer = 0;
            const nudge = () => { clearTimeout(timer); timer = setTimeout(() => load(), 800); };   // re-read the page being looked at
            echo.channel('draws').listen('.draws.results.updated', nudge).listen('.draw.result.published', nudge);
        } catch (e) { console.warn('[draws-history] realtime unavailable', e); }
    }

    /* ---------- start ---------- */
    try {
        const node = document.getElementById('dh-state');
        const text = node ? node.textContent.trim() : '';
        if (text && text !== 'null') { data = JSON.parse(text); loaded = true; }
    } catch (e) { console.error('[draws-history] bad inline state', e); }

    if (!data) load();   // the server could not read the first page: try the endpoint now (marks the panel busy)
    render();
    listenRealtime();
    window.TLDrawsHistory = { reload: () => load(), go: load };
})();
