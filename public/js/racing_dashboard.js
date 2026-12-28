/**
 * Dashboard race viewer.
 * Ported from dev_guide/bet_data/horse_api.html. Data comes from the app's own
 * racing/feed endpoint (app/Controllers/RacingFeed.php), which calls the feeds server-side.
 */
(() => {
    const root = document.getElementById('racing');
    if (!root) return;

    const FEED_URL = root.dataset.feedUrl;
    const FORM_URL = root.dataset.formUrl;
    const TYPE_LABEL = { T: 'Thoroughbred', G: 'Greyhound', H: 'Harness' };
    const DONE_STATUS = /final|closed|abandon|resulted|interrupted|arriv|fin_course|annul/i;

    const fetchBtn   = document.getElementById('fetchBtn');
    const results    = document.getElementById('results');
    const raw        = document.getElementById('raw');
    const status     = document.getElementById('status');
    const filterBox  = document.getElementById('filter');
    const typeFilter = document.getElementById('typeFilter');
    const typeBoxes  = [...typeFilter.querySelectorAll('input[type=checkbox]')];

    // The dashboard shows meetings racing within this many hours of now, not one calendar date, so it does not empty out
    // when the date changes at midnight
    const HOURS = 12;

    const todayLabel = document.getElementById('todayLabel');
    if (todayLabel) todayLabel.textContent = `· within ${HOURS} h of now`;

    // Restore the user's race-type choice (per browser)
    try {
        const saved = JSON.parse(localStorage.getItem('puntino_race_types') || 'null');
        if (Array.isArray(saved)) typeBoxes.forEach(b => { b.checked = saved.includes(b.value); });
    } catch {}

    // --- Helpers ---
    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    function showError(msg) {
        results.innerHTML = `<div class="flash flash-error rc-error">${esc(msg)}</div>`;
        status.textContent = 'Failed';
    }

    // Today's UTC date, for a meeting that comes without its own
    function utcDate() {
        return new Date().toISOString().slice(0, 10);
    }

    // --- Filters ---
    function applyTypeFilter() {
        const on = typeBoxes.filter(b => b.checked).map(b => b.value);
        try { localStorage.setItem('puntino_race_types', JSON.stringify(on)); } catch {}
        results.querySelectorAll('tr[data-disc]').forEach(r => { r.hidden = !on.includes(r.dataset.disc); });
        updateShownCount();
    }

    function updateShownCount() {
        const rows  = [...results.querySelectorAll('tr[data-disc]')];
        const shown = rows.filter(r => !r.hidden && r.style.display !== 'none').length;
        const count = results.querySelector('#shownCount');
        if (count) count.textContent = `${shown} of ${rows.length} meetings`;
        const none = results.querySelector('#noTypes');
        if (none) none.hidden = rows.length === 0 || shown > 0;
    }

    // --- Countdown timers: every element with data-start="<epoch ms>" refreshes each second ---
    function countdownCell(startMs) {
        return Number.isFinite(startMs)
            ? `<span class="countdown" data-start="${startMs}">…</span>`
            : '<span class="muted-cell">—</span>';
    }

    function formatCountdown(ms) {
        if (ms <= 0) return 'Started';
        const s = Math.floor(ms / 1000);
        const d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600),
              m = Math.floor(s % 3600 / 60), sec = s % 60;
        const pad = n => String(n).padStart(2, '0');
        if (d) return `${d}d ${h}h ${pad(m)}m`;
        if (h) return `${h}h ${pad(m)}m ${pad(sec)}s`;
        return `${m}m ${pad(sec)}s`;
    }

    function tickCountdowns() {
        const now = Date.now();
        root.querySelectorAll('.countdown[data-start]').forEach(el => {
            const left = Number(el.dataset.start) - now;
            el.textContent = formatCountdown(left);
            el.classList.toggle('cd-started',  left <= 0);
            el.classList.toggle('cd-imminent', left > 0 && left <= 5 * 60000);
            el.classList.toggle('cd-soon',     left > 5 * 60000 && left <= 15 * 60000);
            el.title = left > 0 ? 'Starts ' + new Date(Number(el.dataset.start)).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '';
        });
    }
    setInterval(tickCountdowns, 1000);

    // --- Fetch ---
    async function getFeed(params) {
        const res = await fetch(`${FEED_URL}?${new URLSearchParams(params)}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        let payload;
        try {
            payload = await res.json();
        } catch {
            throw new Error(`The server returned HTTP ${res.status} with a non-JSON response.\nYour session may have expired — reload the page and sign in again.`);
        }
        if (!res.ok || payload.error) throw new Error(payload.error || `HTTP ${res.status}`);
        return payload;
    }

    // Ladbrokes (the only racing feed): one call per race type (T/H/G)
    async function fetchFeed(source) {
        const date = utcDate();
        const meetings = [];
        const notes = [];
        const cats = ['T', 'H', 'G'];
        const res  = await Promise.allSettled(cats.map(c => getFeed({ source: 'lad_meetings', hours: HOURS, category: c })));
        const raws = {};
        res.forEach((r, i) => {
            if (r.status === 'fulfilled') {
                raws[cats[i]] = r.value;
                meetings.push(...(r.value.meetings || []).map(m => ({ ...m, disc: cats[i] })));
            } else {
                notes.push(`${TYPE_LABEL[cats[i]]}: ${r.reason.message}`);
            }
        });
        if (notes.length === cats.length) throw new Error(notes.join('\n'));
        raw.textContent = JSON.stringify(raws, null, 2);

        renderFeed(source, meetings, date);
        status.textContent = notes.length ? `Partly loaded (${notes.length} type failed)` : 'Updated ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        if (notes.length) results.insertAdjacentHTML('afterbegin', `<div class="flash flash-error rc-error">${esc(notes.join('\n'))}</div>`);
    }

    async function fetchData() {
        const source = 'ladbrokes';
        Puntino.busy(fetchBtn, true);
        status.textContent = 'Fetching…';
        results.innerHTML = '<p class="rc-empty">Loading…</p>';
        filterBox.value = '';

        try {
            await fetchFeed(source);
            tickCountdowns();
        } catch (err) {
            console.error('[Racing Error]', err);
            showError(err.message);
        } finally {
            Puntino.busy(fetchBtn, false);
        }
    }

    // --- Render: Ladbrokes meetings (normalised by the server) ---
    // meetings: [{ id, name, country, state, disc, races: [{ id, number, start, status }] }]
    function renderFeed(source, meetings, date) {
        odds = { source, date, byId: {} };
        const rows = meetings.map(m => {
            const races = [...(m.races || [])].sort((a, b) => (a.number ?? 0) - (b.number ?? 0));
            const next  = races.find(r => !DONE_STATUS.test(r.status || ''));
            const allAbandoned = races.length > 0 && races.every(r => /abandon|annul/i.test(r.status || ''));
            const badge = allAbandoned ? '<span class="badge rc-b-closed">Abandoned</span>'
                : next ? '<span class="badge rc-b-open">Open</span>'
                : '<span class="badge rc-b-results">Finished</span>';

            // Form guide link for this meeting, optionally on a given race
            const formHref = raceId => {
                const q = new URLSearchParams({ source, date: m.date || date, meeting: m.id }); // the meeting's own date
                if (source === 'ladbrokes') q.set('category', m.disc);
                if (raceId) q.set('race', raceId);
                return `${FORM_URL}?${q}`;
            };
            const country = [m.state && m.state !== m.country ? m.state : '', m.country].filter(Boolean).join(', ');

            return {
                href: formHref(next?.id),
                disc: m.disc,
                country,
                course: m.name,
                // "/N" = last race number
                race: next ? `R${esc(next.number)}<span class="muted-cell">/${esc(races.at(-1)?.number ?? races.length)}</span>` : '—',
                startMs: next?.start ? Date.parse(next.start) : NaN,
                badge,
                oddsId: next?.id ?? '',                     // the race the row opens, checked for odds
            };
        });
        renderTable(rows);
    }

    // --- The table, soonest start first ---
    let listed = [];

    function renderTable(rows) {
        listed = rows;
        const counts = {};
        rows.forEach(r => { counts[r.disc] = (counts[r.disc] || 0) + 1; });

        // Soonest upcoming first, then races already started (most recent first), then closed / no time
        const now  = Date.now();
        const rank = r => !Number.isFinite(r.startMs) ? 2 : r.startMs > now ? 0 : 1;
        rows.sort((a, b) => rank(a) - rank(b)
            || (rank(a) === 0 ? a.startMs - b.startMs : rank(a) === 1 ? b.startMs - a.startMs : 0)
            || String(a.course).localeCompare(String(b.course)));

        const body = rows.map(r => `<tr data-disc="${esc(r.disc)}" data-search="${esc((r.country + ' ' + r.course).toLowerCase())}" data-href="${esc(r.href)}" class="rc-row-link" tabindex="0" title="Open the form guide for ${esc(r.course)}">
                <td class="rc-c-type"><span class="rc-type rc-type-${esc(r.disc)}">${esc(TYPE_LABEL[r.disc] || r.disc)}</span></td>
                <td class="rc-c-country">${esc(r.country)}</td>
                <td class="rc-course">${esc(r.course)}</td>
                <td class="rc-c-race num">${r.race}</td>
                <td class="rc-c-time num">${countdownCell(r.startMs)}</td>
                <td class="rc-c-status"${r.oddsId ? ` data-odds-id="${esc(r.oddsId)}"` : ''}>${r.badge}</td>
                <td class="rc-go">Form <span aria-hidden="true">→</span></td>
            </tr>`).join('');

        results.innerHTML = rows.length === 0
            ? `<p class="rc-empty">No meetings racing within ${HOURS} hours of now.</p>`
            : `
            <h2 class="rc-title">Next races <span class="rc-count" id="shownCount"></span></h2>
            <div class="table-wrap"><table class="table rc-table">
                <thead><tr><th>Type</th><th>Country</th><th>Course</th><th class="num">Next race</th><th class="num">Starts in</th><th>Status</th><th><span class="sr-only">Form</span></th></tr></thead>
                <tbody>${body}</tbody>
            </table></div>
            <p id="noTypes" class="rc-empty" hidden>Nothing to show. Tick Thoroughbred, Greyhound or Harness above, or clear the filter.</p>`;

        filterBox.hidden = false;
        typeFilter.hidden = false;
        typeFilter.querySelectorAll('[data-n]').forEach(el => {
            el.textContent = counts[el.dataset.n] || 0;
            // hide a type with no meetings today
            el.closest('label').hidden = !counts[el.dataset.n];
        });
        applyTypeFilter();
        paintOdds();
        checkOdds();
    }

    // --- Odds: is the next race priced? A race without odds has no tickets.
    // Every upcoming race is checked. Prices often go up late, so races starting within ODDS_SOON are rechecked
    // every ODDS_RECHECK_SOON, later ones every ODDS_RECHECK_LATER.
    const ODDS_SOON          = 60 * 60000;
    const ODDS_RECHECK_SOON  = 2 * 60000;
    const ODDS_RECHECK_LATER = 10 * 60000;
    let odds = { source: null, date: null, byId: {} }; // byId: { id: { has_odds, priced, field, at } | { pending } }
    let oddsRunning = false;

    async function checkOdds() {
        if (oddsRunning || !odds.source ) return;
        const now = Date.now();
        const recheck = r => (r.startMs - now <= ODDS_SOON ? ODDS_RECHECK_SOON : ODDS_RECHECK_LATER);
        const due = listed.filter(r => r.oddsId && Number.isFinite(r.startMs) && r.startMs > now - 2 * 60000
            && !(odds.byId[r.oddsId] && now - odds.byId[r.oddsId].at < recheck(r)))
            .sort((a, b) => a.startMs - b.startMs); // soonest first
        if (!due.length) return;

        oddsRunning = true;
        const { source, date } = odds;
        const queue = [...due];
        const worker = async () => {
            for (let r; (r = queue.shift());) {
                try {
                    const o = await getFeed({ source: 'lad_odds', id: r.oddsId });
                    if (odds.source !== source) return; // the user switched source meanwhile
                    odds.byId[r.oddsId] = { ...o, at: Date.now() };
                } catch (err) {
                    odds.byId[r.oddsId] = { failed: true, at: Date.now() };
                }
                paintOdds();
            }
        };
        try { await Promise.all([worker(), worker(), worker(), worker()]); } finally { oddsRunning = false; }
    }

    function paintOdds() {
        results.querySelectorAll('td[data-odds-id]').forEach(td => {
            const o = odds.byId[td.dataset.oddsId];
            td.querySelector('.rc-b-noodds')?.remove();
            if (!o || o.failed || o.has_odds) return;
            td.insertAdjacentHTML('beforeend', `<span class="badge rc-b-noodds" title="${esc(`${o.priced} of ${o.field} runners have a price. `
                + 'Tickets need a price for every runner.')}">No odds</span>`);
        });
    }
    setInterval(checkOdds, 30000);


    // --- Events ---
    filterBox.addEventListener('input', () => {
        const q = filterBox.value.trim().toLowerCase();
        results.querySelectorAll('[data-search]').forEach(el => {
            el.style.display = !q || el.dataset.search.includes(q) ? '' : 'none';
        });
        updateShownCount();
    });

    // Clicking a meeting row opens its form guide (Ctrl/⌘-click opens a new tab; external links still work)
    function openRow(e) {
        const tr = e.target.closest('tr[data-href]');
        if (!tr || e.target.closest('a')) return;
        if (e.type === 'keydown' && e.key !== 'Enter') return;
        if (e.ctrlKey || e.metaKey || e.button === 1) window.open(tr.dataset.href, '_blank');
        else window.location.href = tr.dataset.href;
    }
    results.addEventListener('click', openRow);
    results.addEventListener('auxclick', e => { if (e.button === 1) openRow(e); });
    results.addEventListener('keydown', openRow);

    fetchBtn.addEventListener('click', fetchData);
    typeBoxes.forEach(b => b.addEventListener('change', applyTypeFilter));

    // Load the default source (Ladbrokes) straight away
    fetchData();
})();
