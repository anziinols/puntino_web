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
    const RAS_BASE = 'https://www.racingandsports.com.au';
    const TYPE_LABEL = { T: 'Thoroughbred', G: 'Greyhound', H: 'Harness' };
    const DONE_STATUS = /final|closed|abandon|resulted|interrupted|arriv|fin_course|annul/i;

    const apiSelect  = document.getElementById('apiSelect');
    const fetchBtn   = document.getElementById('fetchBtn');
    const results    = document.getElementById('results');
    const raw        = document.getElementById('raw');
    const status     = document.getElementById('status');
    const filterBox  = document.getElementById('filter');
    const typeFilter = document.getElementById('typeFilter');
    const typeBoxes  = [...typeFilter.querySelectorAll('input[type=checkbox]')];
    const viewTabs   = document.getElementById('viewTabs');

    const todayLabel = document.getElementById('todayLabel');
    if (todayLabel) todayLabel.textContent = '· ' + new Date().toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short' });

    // Restore the user's race-type choice (per browser). The source always starts on the default (Ladbrokes).
    try {
        const saved = JSON.parse(localStorage.getItem('puntino_race_types') || 'null');
        if (Array.isArray(saved)) typeBoxes.forEach(b => { b.checked = saved.includes(b.value); });
        localStorage.removeItem('puntino_race_source'); // clear the old remembered source
    } catch {}

    // --- Helpers ---
    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    function link(url, label) {
        if (!url) return '';
        const full = url.startsWith('/') ? RAS_BASE + url : url;
        if (!/^https?:\/\//i.test(full)) return '';
        return `<a href="${esc(full)}" target="_blank" rel="noopener" class="link">${esc(label)}</a>`;
    }

    function showError(msg) {
        results.innerHTML = `<div class="flash flash-error rc-error">${esc(msg)}</div>`;
        status.textContent = 'Failed';
    }

    const price = p => (p == null ? '—' : Number(p).toFixed(2));

    function localDate() {
        const d = new Date();
        return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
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

    // Ladbrokes: one call per race type (T/H/G). PMU: one call; TROT = harness, flat/jumps = thoroughbred.
    async function fetchFeed(source) {
        const date = localDate();
        let meetings = [];
        const notes = [];

        if (source === 'ladbrokes') {
            const cats = ['T', 'H', 'G'];
            const res  = await Promise.allSettled(cats.map(c => getFeed({ source: 'lad_meetings', date, category: c })));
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
        } else {
            const payload = await getFeed({ source: 'pmu_meetings', date });
            raw.textContent = JSON.stringify(payload, null, 2);
            meetings = (payload.meetings || []).map(m => ({ ...m, disc: /TROT/i.test(m.group) ? 'H' : 'T' }));
        }

        renderFeed(source, meetings, date);
        loadAiSaved(source, date);
        status.textContent = notes.length ? `Partly loaded (${notes.length} type failed)` : 'Updated ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        if (notes.length) results.insertAdjacentHTML('afterbegin', `<div class="flash flash-error rc-error">${esc(notes.join('\n'))}</div>`);
    }

    async function fetchData() {
        const source = apiSelect.value;
        Puntino.busy(fetchBtn, true);
        status.textContent = 'Fetching…';
        results.innerHTML = '<p class="rc-empty">Loading…</p>';
        filterBox.value = '';
        ai = { source: null, date: null, ids: null }; // only Ladbrokes and PMU races can be analysed

        try {
            if (source === 'ladbrokes' || source === 'pmu') {
                await fetchFeed(source);
            } else {
                const payload = await getFeed({ source });
                raw.textContent = JSON.stringify(payload, null, 2);

                if (source === 'ras') {
                    renderRas(payload.data, Number(payload.age) || 0);
                    status.textContent = payload.cached ? 'Updated (cached < 1 min)' : 'Updated ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                } else {
                    renderBetfair(payload.markets);
                    status.textContent = 'Updated';
                }
            }
            tickCountdowns();
        } catch (err) {
            console.error('[Racing Error]', err);
            showError(err.message);
        } finally {
            Puntino.busy(fetchBtn, false);
        }
    }

    // --- Render: Racing and Sports ---
    // Shape: [ { Discipline, Countries: [ { CountryName, Meetings: [ { Course, RaceNumber, Remaining, ... } ] } ] } ]
    // ageSec: how old the (possibly cached) feed is, so "Remaining" is measured from fetch time
    function renderRas(data, ageSec = 0) {
        const fetchedAt = Date.now() - ageSec * 1000;
        if (!Array.isArray(data) || data.length === 0) {
            hideFilters();
            results.innerHTML = '<p class="rc-empty">No meetings returned for today.</p>';
            return;
        }

        const rows = [];
        const done = [];
        for (const d of data) {
            for (const c of d.Countries || []) {
                for (const m of c.Meetings || []) {
                    const badge = m.MeetingClosed
                        ? '<span class="badge rc-b-closed">Closed</span>'
                        : m.HasResults
                            ? '<span class="badge rc-b-results">Results in</span>'
                            : '<span class="badge rc-b-open">Open</span>';
                    // RAS "Remaining" = minutes until the meeting's next race
                    const mins = Number(m.Remaining);
                    const startMs = !m.MeetingClosed && m.Remaining !== null && m.Remaining !== '' && Number.isFinite(mins)
                        ? Math.round(fetchedAt + mins * 60000) : NaN;
                    const fgUrl = m.FormGuideUrl || m.PreMeetingUrl;
                    const href  = fgUrl ? `${FORM_URL}?${new URLSearchParams({ source: 'ras', meeting: String(fgUrl).replace(/\/R\d+\/?$/i, '') })}` : '';
                    rows.push({
                        disc: d.Discipline,
                        country: c.CountryName,
                        course: m.Course,
                        race: m.RaceNumber != null ? 'R' + esc(m.RaceNumber) : '—',
                        startMs,
                        badge,
                        href,
                        links: link(m.FormGuideUrl, 'Form guide ↗') + link(m.PDFUrl, 'PDF ↗') + link(m.ResultsUrl || m.PostMeetingUrl, 'Results ↗'),
                    });

                    // RAS only reports results per meeting, so a meeting with results is one "Results" row
                    if (m.HasResults || m.MeetingClosed) {
                        done.push({
                            disc: d.Discipline,
                            country: c.CountryName,
                            course: m.Course,
                            race: 'All races',
                            timeMs: NaN,
                            badge: m.MeetingClosed ? '<span class="badge rc-b-results">Final</span>' : '<span class="badge rc-b-open">In progress</span>',
                            href,
                            links: link(m.ResultsUrl || m.PostMeetingUrl, 'Results ↗'),
                        });
                    }
                }
            }
        }
        setData(rows, done);
    }

    // --- Render: Ladbrokes / PMU (normalised meetings from the server) ---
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
                const q = new URLSearchParams({ source, date, meeting: m.id });
                if (source === 'ladbrokes') q.set('category', m.disc);
                if (raceId) q.set('race', raceId);
                return `${FORM_URL}?${q}`;
            };
            const country = [m.state && m.state !== m.country ? m.state : '', m.country].filter(Boolean).join(', ');

            // Every race that has finished (or was abandoned) becomes a "Results" row
            races.filter(r => DONE_STATUS.test(r.status || '')).forEach(r => done.push({
                disc: m.disc,
                country,
                course: m.name,
                // Race number only; the full race name stays available on hover
                race: r.name ? `<span title="${esc(r.name)}">R${esc(r.number)}</span>` : `R${esc(r.number)}`,
                timeMs: r.start ? Date.parse(r.start) : NaN,
                badge: resultBadge(r.status),
                href: formHref(r.id),
                links: '',
                aiId: r.id,
            }));

            return {
                href: formHref(next?.id),
                disc: m.disc,
                country,
                course: m.name,
                // "/N" = last race number (PMU lists only the races it covers, e.g. R4–R10)
                race: next ? `R${esc(next.number)}<span class="muted-cell">/${esc(races.at(-1)?.number ?? races.length)}</span>` : '—',
                startMs: next?.start ? Date.parse(next.start) : NaN,
                badge,
                links: '',
                aiId: next?.id ?? '',                       // the race the row opens
                oddsId: next?.id ?? '',                     // checked for odds when it is close to the start
                aiMeeting: races.map(r => r.id).filter(Boolean), // every race at the meeting
            };
        });
        setData(rows, done);
    }

    function resultBadge(status) {
        if (/abandon|annul/i.test(status)) return '<span class="badge rc-b-closed">Abandoned</span>';
        if (/interim|fin_course/i.test(status)) return '<span class="badge rc-b-open">Interim</span>';
        if (/closed/i.test(status)) return '<span class="badge rc-b-closed">Awaiting result</span>';
        return '<span class="badge rc-b-results">Final</span>';
    }

    // --- Saved AI analyses: which races the user has kept an analysis for ---
    let ai = { source: null, date: null, ids: null }; // ids: Set once loaded, null while loading / failed

    async function loadAiSaved(source = ai.source, date = ai.date) {
        if (!AI_IDS_URL || !source) return;
        ai = { source, date, ids: null };
        try {
            const res = await fetch(`${AI_IDS_URL}?${new URLSearchParams({ source, date })}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const payload = await res.json();
            if (!res.ok || payload.error) throw new Error(payload.error || `HTTP ${res.status}`);
            if (ai.source !== source) return; // the user switched source meanwhile
            ai.ids = new Set((payload.ids || []).map(String));
            ai.reviewed = new Set((payload.reviewed || []).map(String));
        } catch (err) {
            console.warn('[Saved AI analyses]', err);
        }
        paintAi();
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
            td.innerHTML = main + reviewed + more;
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
        viewTabs.querySelector('[data-count="results"]').textContent = finished.length;
        viewTabs.hidden = false;
        renderTable();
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
        const rows = [...lists[view]];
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

        const hasLinks = rows.some(r => r.links);
        const hasAi = rows.some(r => 'aiId' in r); // Ladbrokes / PMU only
        const aiCell = r => `<td class="rc-c-ai" data-ai-id="${esc(r.aiId ?? '')}"${r.aiMeeting ? ` data-ai-meeting="${esc(r.aiMeeting.join(','))}"` : ''}></td>`;
        const go = isResults ? 'Result' : 'Form';
        const body = rows.map(r => `<tr data-disc="${esc(r.disc)}" data-search="${esc((r.country + ' ' + r.course).toLowerCase())}"${r.href ? ` data-href="${esc(r.href)}" class="rc-row-link" tabindex="0" title="Open the ${isResults ? 'result' : 'form guide'} for ${esc(r.course)}"` : ''}>
                <td class="rc-c-type"><span class="rc-type rc-type-${esc(r.disc)}">${esc(TYPE_LABEL[r.disc] || r.disc)}</span></td>
                <td class="rc-c-country">${esc(r.country)}</td>
                <td class="rc-course">${esc(r.course)}</td>
                <td class="rc-c-race${isResults ? '' : ' num'}">${r.race}</td>
                <td class="rc-c-time num">${isResults ? timeCell(r) : countdownCell(r.startMs)}</td>
                <td class="rc-c-status"${!isResults && r.oddsId ? ` data-odds-id="${esc(r.oddsId)}"` : ''}>${r.badge}</td>
                ${hasAi ? aiCell(r) : ''}
                ${hasLinks ? `<td class="rc-links">${r.links}</td>` : ''}
                <td class="rc-go">${r.href ? `${go} <span aria-hidden="true">→</span>` : ''}</td>
            </tr>`).join('');

        results.innerHTML = rows.length === 0
            ? `<p class="rc-empty">${isResults ? 'No races have finished yet today.' : 'No meetings returned for today.'}</p>`
            : `
            <h2 class="rc-title">${isResults ? 'Finished races' : 'Next races'} <span class="rc-count" id="shownCount"></span></h2>
            <div class="table-wrap"><table class="table rc-table">
                <thead><tr><th>Type</th><th>Country</th><th>Course</th><th${isResults ? '' : ' class="num"'}>${isResults ? 'Race' : 'Next race'}</th><th class="num">${isResults ? 'Finished' : 'Starts in'}</th><th>Status</th>${hasAi ? '<th>AI</th>' : ''}${hasLinks ? '<th>Links</th>' : ''}<th><span class="sr-only">${go}</span></th></tr></thead>
                <tbody>${body}</tbody>
            </table></div>
            <p id="noTypes" class="rc-empty" hidden>Nothing to show. Tick Thoroughbred, Greyhound or Harness above, or clear the filter.</p>`;

        filterBox.hidden = false;
        typeFilter.hidden = false;
        typeFilter.querySelectorAll('[data-n]').forEach(el => {
            el.textContent = counts[el.dataset.n] || 0;
            // hide a type this source never has (e.g. PMU has no greyhounds)
            el.closest('label').hidden = !counts[el.dataset.n];
        });
        applyTypeFilter();
        paintAi();
        paintOdds();
        checkOdds();
    }

    // --- Odds: is the next race priced? Races without odds can't be analysed (RaceAnalysisService::NO_ODDS).
    // Only races starting within ODDS_WINDOW are checked (prices often go up late), and rechecked every ODDS_RECHECK.
    const ODDS_WINDOW  = 60 * 60000;
    const ODDS_RECHECK = 2 * 60000;
    let odds = { source: null, date: null, byId: {} }; // byId: { id: { has_odds, priced, field, at } | { pending } }
    let oddsRunning = false;

    async function checkOdds() {
        if (oddsRunning || !odds.source || view !== 'upcoming') return;
        const now = Date.now();
        const due = lists.upcoming.filter(r => r.oddsId && Number.isFinite(r.startMs)
            && r.startMs - now <= ODDS_WINDOW && r.startMs > now - 2 * 60000
            && !(odds.byId[r.oddsId] && now - odds.byId[r.oddsId].at < ODDS_RECHECK));
        if (!due.length) return;

        oddsRunning = true;
        const { source, date } = odds;
        const queue = [...due];
        const worker = async () => {
            for (let r; (r = queue.shift());) {
                try {
                    const o = await getFeed({ source: source === 'pmu' ? 'pmu_odds' : 'lad_odds', date, id: r.oddsId });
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
                + 'The AI analysis needs prices for at least 75% of the runners, so it can\'t analyse this race yet.')}">No odds</span>`);
        });
    }
    setInterval(checkOdds, 30000);

    // --- Render: Betfair ---
    function renderBetfair(markets) {
        filterBox.hidden = false;
        typeFilter.hidden = true; // Betfair markets here are horse racing only
        viewTabs.hidden = true;   // upcoming markets only — no results
        if (!Array.isArray(markets) || markets.length === 0) {
            results.innerHTML = '<p class="rc-empty">No upcoming WIN markets found.</p>';
            return;
        }

        results.innerHTML = markets.map(m => {
            const when = m.startTime
                ? new Date(m.startTime).toLocaleString([], { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
                : '';
            const runners = [...(m.runners || [])]
                .sort((a, b) => (a.sortPriority ?? 99) - (b.sortPriority ?? 99))
                .map(r => `<tr>
                    <td>${esc(r.name)}</td>
                    <td class="num rc-back">${price(r.back)}</td>
                    <td class="num rc-lay">${price(r.lay)}</td>
                    <td>${esc(r.status)}</td>
                </tr>`).join('');

            return `<div class="rc-market" data-search="${esc((m.venue + ' ' + m.country).toLowerCase())}">
                <div class="rc-market-head">
                    <strong>${esc(m.venue)} (${esc(m.country)})</strong>
                    <span>${esc(m.marketName)}</span>
                    <span class="muted-cell">${esc(when)}</span>
                    <span class="badge rc-b-open">${esc(m.status || 'OPEN')}</span>
                    ${countdownCell(m.startTime ? Date.parse(m.startTime) : NaN)}
                </div>
                <div class="table-wrap"><table class="table rc-runners">
                    <thead><tr><th>Runner</th><th class="num">Back</th><th class="num">Lay</th><th>Status</th></tr></thead>
                    <tbody>${runners || '<tr><td colspan="4" class="muted-cell">No runners</td></tr>'}</tbody>
                </table></div>
            </div>`;
        }).join('');
    }

    function hideFilters() {
        filterBox.hidden = true;
        typeFilter.hidden = true;
        viewTabs.hidden = true;
    }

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
    apiSelect.addEventListener('change', hideFilters);
    viewTabs.querySelectorAll('[data-view]').forEach(b => b.addEventListener('click', () => setView(b.dataset.view)));
    typeBoxes.forEach(b => b.addEventListener('change', applyTypeFilter));

    // Load the default source (Ladbrokes) straight away
    fetchData();
})();
