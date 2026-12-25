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
    const AI_IDS_URL = root.dataset.aiSavedIdsUrl;
    const SETTLE_URL = root.dataset.settleUrl;
    const TYPE_LABEL = { T: 'Thoroughbred', G: 'Greyhound', H: 'Harness' };
    const DONE_STATUS = /final|closed|abandon|resulted|interrupted|arriv|fin_course|annul/i;

    const fetchBtn   = document.getElementById('fetchBtn');
    const results    = document.getElementById('results');
    const raw        = document.getElementById('raw');
    const status     = document.getElementById('status');
    const filterBox  = document.getElementById('filter');
    const typeFilter = document.getElementById('typeFilter');
    const typeBoxes  = [...typeFilter.querySelectorAll('input[type=checkbox]')];
    const viewTabs   = document.getElementById('viewTabs');

    // The dashboard shows races around now, not one calendar date, so it does not empty out when the date changes at
    // midnight: Results goes back PAST_HOURS, Upcoming lists meetings racing within NEXT_HOURS of now
    const PAST_HOURS = 24;
    const NEXT_HOURS = 12;

    const todayLabel = document.getElementById('todayLabel');
    if (todayLabel) todayLabel.textContent = `· last ${PAST_HOURS} h and next ${NEXT_HOURS} h`;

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

    // Today's UTC date: the saved-analyses lookup reads from two days before it to a day after, which covers the window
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
        if (count) count.textContent = `${shown} of ${rows.length} ${view === 'results' ? 'races' : 'meetings'}`;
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

    // Time since a race finished. The feeds give no finish time, only the off, so this counts from the off.
    function formatAgo(ms) {
        const m = Math.floor(ms / 60000);
        if (m < 1) return 'just now';
        if (m < 60) return `${m}m ago`;
        const h = Math.floor(m / 60);
        return h < 24 ? `${h}h ${String(m % 60).padStart(2, '0')}m ago` : `${Math.floor(h / 24)}d ago`;
    }

    function tickCountdowns() {
        const now = Date.now();
        root.querySelectorAll('.ago[data-since]').forEach(el => {
            el.textContent = formatAgo(now - Number(el.dataset.since));
        });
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

    // Ladbrokes (the only racing feed): one call per race type (T/H/G), for the races within the wider of the two windows
    async function fetchFeed(source) {
        const date = utcDate();
        const meetings = [];
        const notes = [];
        const cats = ['T', 'H', 'G'];
        const res  = await Promise.allSettled(cats.map(c => getFeed({ source: 'lad_meetings', hours: Math.max(PAST_HOURS, NEXT_HOURS), category: c })));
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
        loadAiSaved(source, date);
        status.textContent = notes.length ? `Partly loaded (${notes.length} type failed)` : 'Updated ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        if (notes.length) results.insertAdjacentHTML('afterbegin', `<div class="flash flash-error rc-error">${esc(notes.join('\n'))}</div>`);
    }

    async function fetchData() {
        const source = 'ladbrokes';
        Puntino.busy(fetchBtn, true);
        status.textContent = 'Fetching…';
        results.innerHTML = '<p class="rc-empty">Loading…</p>';
        filterBox.value = '';
        ai = { source: null, date: null, ids: null, failed: false };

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
        const done = [];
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

            // Every race that has finished (or was abandoned) within the window becomes a "Results" row.
            // Meetings come whole, so drop finished races that started before the window
            const windowStart = Date.now() - PAST_HOURS * 3600000;
            races.filter(r => DONE_STATUS.test(r.status || '') && !(r.start && Date.parse(r.start) < windowStart)).forEach(r => done.push({
                disc: m.disc,
                country,
                course: m.name,
                // Race number only; the full race name stays available on hover
                race: r.name ? `<span title="${esc(r.name)}">R${esc(r.number)}</span>` : `R${esc(r.number)}`,
                timeMs: r.start ? Date.parse(r.start) : NaN,
                badge: resultBadge(r.status),
                href: formHref(r.id),
                aiId: r.id,
                final: /final|resulted/i.test(r.status || ''),
            }));

            // The feed was read as far back as Results needs: leave meetings outside the Upcoming window out of that tab
            if (!races.some(r => r.start && Math.abs(Date.parse(r.start) - Date.now()) <= NEXT_HOURS * 3600000)) return null;

            return {
                href: formHref(next?.id),
                disc: m.disc,
                country,
                course: m.name,
                // "/N" = last race number
                race: next ? `R${esc(next.number)}<span class="muted-cell">/${esc(races.at(-1)?.number ?? races.length)}</span>` : '—',
                startMs: next?.start ? Date.parse(next.start) : NaN,
                badge,
                aiId: next?.id ?? '',                       // the race the row opens
                oddsId: next?.id ?? '',                     // checked for odds when it is close to the start
                aiMeeting: races.map(r => r.id).filter(Boolean), // every race at the meeting
            };
        }).filter(Boolean);
        setData(rows, done);
    }

    function resultBadge(status) {
        if (/abandon|annul/i.test(status)) return '<span class="badge rc-b-closed">Abandoned</span>';
        if (/interim|fin_course/i.test(status)) return '<span class="badge rc-b-open">Interim</span>';
        if (/closed/i.test(status)) return '<span class="badge rc-b-closed">Awaiting result</span>';
        return '<span class="badge rc-b-results">Final</span>';
    }

    // --- Saved AI analyses: which races the user has kept an analysis for ---
    let ai = { source: null, date: null, ids: null, failed: false }; // ids: Set once loaded, null while loading / failed

    // settle: afterwards, fetch the result of finished races that have none stored yet, then load once more
    async function loadAiSaved(source = ai.source, date = ai.date, settle = true) {
        if (!AI_IDS_URL || !source) return;
        // On the second load keep showing what is there until the new marks arrive
        const mine = ai = settle ? { source, date, ids: null, failed: false } : { ...ai };
        try {
            const res = await fetch(`${AI_IDS_URL}?${new URLSearchParams({ source, date })}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const payload = await res.json();
            if (!res.ok || payload.error) throw new Error(payload.error || `HTTP ${res.status}`);
            if (ai !== mine) return; // loaded again meanwhile
            ai.ids = new Set((payload.ids || []).map(String));
            ai.reviewed = new Set((payload.reviewed || []).map(String));
            ai.settled = new Set((payload.settled || []).map(String));
            ai.noOdds = new Set((payload.no_odds || []).map(String));
            ai.scores = payload.scores || {};
            ai.compare = payload.compare || {};
        } catch (err) {
            console.warn('[Saved AI analyses]', err);
            if (ai !== mine) return;
            ai.failed = !ai.ids;
        }
        const due = settle ? unsettledIds() : [];
        ai.checking = new Set(due);
        // The Results tab lists only races with a saved analysis: recount, and redraw it if it is showing
        countResults();
        if (view === 'results') redrawResults(); else paintAi();
        if (due.length) settleResults(due, mine);
    }

    // Redraw the table without losing the text filter
    function redrawResults() {
        renderTable();
        filterBox.dispatchEvent(new Event('input'));
    }

    // Final races with a saved analysis whose result is not stored yet, so there is no hit or miss for them
    function unsettledIds() {
        return SETTLE_URL ? (savedResults() || []).filter(r => r.final && !ai.settled.has(String(r.aiId))).map(r => String(r.aiId)) : [];
    }

    async function settleResults(ids, mine) {
        try {
            for (let i = 0; i < ids.length && ai === mine; i += 6) { // 6 = Analysis::MAX_SETTLE
                const res = await fetch(SETTLE_URL, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...Puntino.csrfHeaders() },
                    body: JSON.stringify({ races: ids.slice(i, i + 6) }),
                });
                const data = await res.json();
                if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
            }
        } catch (err) {
            console.warn('[Race results]', err);
        }
        if (ai === mine) loadAiSaved(mine.source, mine.date, false);
    }

    // Results tab: did our tips hit (the winner was pick 1 or pick 2), and which pick won
    function verdictCell(r) {
        const id = String(r.aiId);
        const s  = ai.scores?.[id];
        if (s) {
            return `<span class="badge an-b-${s.hit ? 'hit' : 'miss'}" title="${esc(s.detail)}">${esc(s.label)}</span>`
                + `<span class="rc-pick">${s.pick > 0 ? `Pick ${esc(s.pick)} won` : 'No pick won'}</span>`
                + (s.bets || []).map(b => ` <span class="badge an-b-hit">${esc(b)}</span>`).join('')
                + (ai.compare?.[id] ? `<span class="rc-pick">${ai.compare[id].map(c => `${esc(c.kind)}: <b title="${esc(c.label)}">${c.hit ? 'hit' : 'miss'}</b>`).join(' · ')}</span>` : '');
        }
        if (ai.checking?.has(id)) return '<span class="muted-cell">Checking…</span>';
        return `<span class="muted-cell" title="${ai.settled?.has(id) ? 'This race has no result to score' : 'The result is not in yet'}">—</span>`;
    }

    // Results tab: totals over every scored race listed
    function tipsSummary(rows) {
        const scored = rows.map(r => ai.scores?.[String(r.aiId)]).filter(Boolean);
        if (!scored.length) return '';
        const hits = scored.filter(s => s.hit).length;
        const judged = scored.filter(s => s.missed !== null);
        const missed = judged.length ? Math.round(10 * judged.reduce((sum, s) => sum + s.missed, 0) / judged.length) / 10 : null;
        const won  = b => scored.filter(s => (s.bets || []).includes(b)).length;
        const n    = (count, one, many) => `<b>${count}</b> ${count === 1 ? one : many}`;
        return `<p class="an-rule" title="Missed: how far all the tips, value and roughie included, missed the first four places (first three with 3 tips), any order; 100% = all missed. Hit: the rest of the 100%. Quinella: picks 1 and 2 ran first and second, any order. Trifecta: picks 1, 2, 3 ran 1st, 2nd, 3rd in that order. Boxed trifecta: the same three in any order.">
            Our tips over ${scored.length} scored race${scored.length === 1 ? '' : 's'}: ${n(hits, 'hit', 'hits')}, ${n(scored.length - hits, 'miss', 'misses')}${missed === null ? '' : ` · on average <b>${+(100 - missed).toFixed(1)}%</b> hit, <b>${missed}%</b> missed`}
            · ${n(won('Quinella'), 'quinella', 'quinellas')} · ${n(won('Trifecta'), 'trifecta', 'trifectas')} · ${n(won('Trifecta') + won('Boxed trifecta'), 'boxed trifecta', 'boxed trifectas')}</p>`;
    }

    function paintAi() {
        results.querySelectorAll('td[data-ai-id]').forEach(td => {
            if (!ai.ids) { td.innerHTML = ''; return; }
            const id = td.dataset.aiId;
            const others = (td.dataset.aiMeeting || '').split(',').filter(x => x && x !== id && ai.ids.has(x)).length;
            const main = !id ? ''
                : ai.ids.has(id)
                    ? '<span class="rc-ai rc-ai-on" title="You have a saved AI analysis for this race">'
                        + '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/></svg>AI saved</span>'
                    : '<span class="rc-ai rc-ai-off" title="No saved AI analysis for this race">No AI</span>';
            const reviewed = id && ai.reviewed?.has(id)
                ? '<span class="rc-ai rc-ai-reviewed" title="A post-race AI review of your analysis is available">✓ Reviewed</span>'
                : '';
            const more = others
                ? `<span class="rc-ai-more" title="${others} other race${others > 1 ? 's' : ''} at this meeting ${others > 1 ? 'have' : 'has'} a saved AI analysis">+${others}</span>`
                : '';
            const noOdds = id && ai.noOdds?.has(id)
                ? '<span class="badge rc-b-noodds" title="Your analysis of this race was made without odds">No odds</span>'
                : '';
            td.innerHTML = main + noOdds + reviewed + more;
        });
    }

    // Coming back from the form guide (browser back) shows the page from cache: refresh the marks
    window.addEventListener('pageshow', e => { if (e.persisted) loadAiSaved(); });

    // --- Upcoming / Results tabs ---
    let view = 'upcoming';
    let lists = { upcoming: [], results: [] };

    function setData(upcoming, finished) {
        lists = { upcoming, results: finished };
        viewTabs.querySelector('[data-count="upcoming"]').textContent = upcoming.length;
        countResults();
        viewTabs.hidden = false;
        renderTable();
    }

    // Results = only finished races the user has a saved AI analysis for (null while the saved list loads)
    function savedResults() {
        return ai.ids ? lists.results.filter(r => ai.ids.has(String(r.aiId))) : null;
    }

    function countResults() {
        const shown = savedResults();
        viewTabs.querySelector('[data-count="results"]').textContent = shown ? shown.length : '…';
    }

    function setView(v) {
        view = v;
        viewTabs.querySelectorAll('[data-view]').forEach(b => b.setAttribute('aria-selected', String(b.dataset.view === v)));
        renderTable();
        filterBox.dispatchEvent(new Event('input')); // re-apply the text filter
        tickCountdowns();
    }

    // --- Shared table: Upcoming = soonest start first, Results = most recently finished first ---
    function renderTable() {
        const isResults = view === 'results';
        const saved = isResults ? savedResults() : null;
        if (isResults && saved === null) {
            results.innerHTML = `<p class="rc-empty">${ai.failed
                ? 'Your saved AI analyses could not be loaded, so results cannot be shown. Press Refresh to try again.'
                : 'Loading your saved AI analyses…'}</p>`;
            return;
        }
        const rows = isResults ? [...saved] : [...lists[view]];
        const counts = {};
        rows.forEach(r => { counts[r.disc] = (counts[r.disc] || 0) + 1; });

        const now = Date.now();
        if (isResults) {
            // Most recently finished first. Races finish in the order they start, so sort by the off; no time = last
            rows.sort((a, b) => (Number.isFinite(b.timeMs) ? b.timeMs : -Infinity) - (Number.isFinite(a.timeMs) ? a.timeMs : -Infinity)
                || String(a.course).localeCompare(String(b.course)));
        } else {
            // Soonest upcoming first, then races already started (most recent first), then closed / no time
            const rank = r => !Number.isFinite(r.startMs) ? 2 : r.startMs > now ? 0 : 1;
            rows.sort((a, b) => rank(a) - rank(b)
                || (rank(a) === 0 ? a.startMs - b.startMs : rank(a) === 1 ? b.startMs - a.startMs : 0)
                || String(a.course).localeCompare(String(b.course)));
        }

        const timeCell = r => {
            if (!Number.isFinite(r.timeMs)) return '<span class="muted-cell">—</span>';
            const off = esc(new Date(r.timeMs).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }));
            return `<span class="ago" data-since="${r.timeMs}" title="Off at ${off} (time counted from the off)">${formatAgo(now - r.timeMs)}</span>
                <span class="rc-off">Off ${off}</span>`;
        };

        const aiCell = r => `<td class="rc-c-ai" data-ai-id="${esc(r.aiId ?? '')}"${r.aiMeeting ? ` data-ai-meeting="${esc(r.aiMeeting.join(','))}"` : ''}></td>`;
        const go = isResults ? 'Result' : 'Form';
        const body = rows.map(r => `<tr data-disc="${esc(r.disc)}" data-search="${esc((r.country + ' ' + r.course).toLowerCase())}"${r.href ? ` data-href="${esc(r.href)}" class="rc-row-link" tabindex="0" title="Open the ${isResults ? 'result' : 'form guide'} for ${esc(r.course)}"` : ''}>
                <td class="rc-c-type"><span class="rc-type rc-type-${esc(r.disc)}">${esc(TYPE_LABEL[r.disc] || r.disc)}</span></td>
                <td class="rc-c-country">${esc(r.country)}</td>
                <td class="rc-course">${esc(r.course)}</td>
                <td class="rc-c-race${isResults ? '' : ' num'}">${r.race}</td>
                <td class="rc-c-time num">${isResults ? timeCell(r) : countdownCell(r.startMs)}</td>
                <td class="rc-c-status"${!isResults && r.oddsId ? ` data-odds-id="${esc(r.oddsId)}"` : ''}>${r.badge}</td>
                ${isResults ? `<td class="rc-c-verdict">${verdictCell(r)}</td>` : ''}
                ${aiCell(r)}
                <td class="rc-go">${r.href ? `${go} <span aria-hidden="true">→</span>` : ''}</td>
            </tr>`).join('');

        results.innerHTML = rows.length === 0
            ? `<p class="rc-empty">${isResults
                ? (lists.results.length ? `None of the races finished in the last ${PAST_HOURS} hours has a saved AI analysis yet. Save an analysis on the form guide and its result shows here.` : `No races have finished in the last ${PAST_HOURS} hours.`)
                : `No meetings racing within ${NEXT_HOURS} hours of now.`}</p>`
            : `
            <h2 class="rc-title">${isResults ? 'Finished races with a saved AI analysis' : 'Next races'} <span class="rc-count" id="shownCount"></span></h2>
            ${isResults ? tipsSummary(rows) : ''}
            <div class="table-wrap"><table class="table rc-table${isResults ? ' rc-table-results' : ''}">
                <thead><tr><th>Type</th><th>Country</th><th>Course</th><th${isResults ? '' : ' class="num"'}>${isResults ? 'Race' : 'Next race'}</th><th class="num">${isResults ? 'Finished' : 'Starts in'}</th><th>Status</th>${isResults ? '<th>Our tips</th>' : ''}<th>AI</th><th><span class="sr-only">${go}</span></th></tr></thead>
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
        paintAi();
        paintOdds();
        checkOdds();
    }

    // --- Odds: is the next race priced? Races without odds are analysed on the AI's own estimate.
    // Every upcoming race is checked. Prices often go up late, so races starting within ODDS_SOON are rechecked
    // every ODDS_RECHECK_SOON, later ones every ODDS_RECHECK_LATER.
    const ODDS_SOON          = 60 * 60000;
    const ODDS_RECHECK_SOON  = 2 * 60000;
    const ODDS_RECHECK_LATER = 10 * 60000;
    let odds = { source: null, date: null, byId: {} }; // byId: { id: { has_odds, priced, field, at } | { pending } }
    let oddsRunning = false;

    async function checkOdds() {
        if (oddsRunning || !odds.source || view !== 'upcoming') return;
        const now = Date.now();
        const recheck = r => (r.startMs - now <= ODDS_SOON ? ODDS_RECHECK_SOON : ODDS_RECHECK_LATER);
        const due = lists.upcoming.filter(r => r.oddsId && Number.isFinite(r.startMs) && r.startMs > now - 2 * 60000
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
                + 'With prices for fewer than 75% of the runners, an AI analysis is made without the market and marked "No odds".')}">No odds</span>`);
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
    viewTabs.querySelectorAll('[data-view]').forEach(b => b.addEventListener('click', () => setView(b.dataset.view)));
    typeBoxes.forEach(b => b.addEventListener('change', applyTypeFilter));

    // Load the default source (Ladbrokes) straight away
    fetchData();
})();
