/**
 * Form guide viewer.
 * Ported from dev_guide/bet_data/form_guide.html. Data comes from the app's own
 * racing/feed and racing/formguide-pdf endpoints (app/Controllers/RacingFeed.php).
 * Opened from a dashboard row with ?source=&date=&category=&meeting=&race=
 */
(() => {
    const root = document.getElementById('formGuide');
    if (!root) return;

    const FEED_URL  = root.dataset.feedUrl;
    const PDF_URL   = root.dataset.pdfUrl;
    const AI_URL    = root.dataset.aiUrl;
    const SAVE_URL  = root.dataset.aiSaveUrl;
    const SAVED_URL = root.dataset.aiSavedUrl;
    const AI_REASON = root.dataset.aiReason || ''; // empty = AI analysis available
    const REVIEW_URL    = root.dataset.aiReviewUrl;
    const REVIEW_REASON = root.dataset.aiReviewReason || ''; // empty = post-race review available
    const RAS_BASE  = 'https://www.racingandsports.com.au';
    const MAX_RACES = 12; // RAS feed has no race count, so offer R1..R12

    const NOTES = {
        ladbrokes: 'Ladbrokes: runners, barrier, jockey, trainer, weight, last 20 starts, form comments and odds. Times are in your local time zone.',
        pmu: 'PMU (France): runners, jockey/driver, trainer, weight, form string (musique: place + race type, e.g. 1p = 1st on flat, D = disqualified), career stats and recent runs.',
        ras: 'Racing and Sports: today only. Race buttons open the form guide on the RAS site; the meeting PDF is shown here if the server can fetch it.',
    };

    const sourceSel  = document.getElementById('source');
    const dateInput  = document.getElementById('date');
    const catSel     = document.getElementById('category');
    const meetingSel = document.getElementById('meeting');
    const reloadBtn  = document.getElementById('reloadBtn');
    const content    = document.getElementById('content');
    const status     = document.getElementById('status');
    const sourceNote = document.getElementById('sourceNote');
    const sourceSummary = document.getElementById('sourceSummary'); // only when opened from a record

    let meetings = [];
    let currentBlobUrl = null;
    let loadToken = 0; // ignore responses that arrive after the user moved on

    // --- Helpers ---
    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }
    function abs(url) {
        if (!url) return '';
        const full = url.startsWith('/') ? RAS_BASE + url : url;
        return /^https?:\/\//i.test(full) ? full : '';
    }
    const safeImg = url => (/^https:\/\//i.test(url || '') ? url : '');
    function pathOf(url) {
        try { return new URL(abs(url)).pathname.replace(/\/+$/, ''); } catch { return ''; }
    }
    function todayStr() {
        const d = new Date();
        return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    }
    function timeStr(iso) {
        if (!iso) return '';
        const d = new Date(iso);
        return isNaN(d) ? '' : d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }
    async function getJson(params) {
        const res = await fetch(`${FEED_URL}?${new URLSearchParams(params)}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        let payload;
        try { payload = await res.json(); }
        catch { throw new Error(`The server returned HTTP ${res.status} with a non-JSON response.\nYour session may have expired — reload the page and sign in again.`); }
        if (!res.ok || payload.error) throw new Error(payload.error || `HTTP ${res.status}`);
        return payload;
    }
    function showError(where, err) {
        console.error('[Form guide Error]', err);
        where.innerHTML = `<div class="flash flash-error rc-error">${esc(err.message)}</div>`;
        status.textContent = 'Failed';
    }
    // Keep the address bar in step so the page can be refreshed, bookmarked or shared
    function setUrl(extra) {
        const p = new URLSearchParams({ source: sourceSel.value });
        if (sourceSel.value !== 'ras') p.set('date', dateInput.value);
        if (sourceSel.value === 'ladbrokes') p.set('category', catSel.value);
        for (const [k, v] of Object.entries(extra || {})) if (v) p.set(k, v);
        history.replaceState(null, '', '?' + p);
    }

    // --- Source / controls ---
    function syncControls() {
        const s = sourceSel.value;
        dateInput.hidden = s === 'ras';
        catSel.hidden = s !== 'ladbrokes';
        sourceNote.textContent = NOTES[s];
        if (sourceSummary) {
            const opt = el => el.options[el.selectedIndex]?.text.replace(/\s*\(.*\)$/, '') || '';
            const date = s === 'ras' ? '' : new Date(dateInput.value + 'T00:00').toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
            sourceSummary.textContent = [opt(sourceSel), date, s === 'ladbrokes' ? opt(catSel) : ''].filter(Boolean).join(' · ');
        }
    }

    async function loadMeetings(wanted) {
        const token = ++loadToken;
        if (currentBlobUrl) { URL.revokeObjectURL(currentBlobUrl); currentBlobUrl = null; }
        Puntino.busy(reloadBtn, true);
        meetingSel.disabled = true;
        meetingSel.innerHTML = '<option>Loading meetings…</option>';
        content.innerHTML = '<p class="rc-empty">Select a meeting to view its form guide.</p>';
        status.textContent = 'Loading meetings…';
        const s = sourceSel.value;
        try {
            if (s === 'ras') {
                const payload = await getJson({ source: 'ras' });
                if (token !== loadToken) return;
                meetings = [];
                for (const d of payload.data || []) {
                    for (const c of d.Countries || []) {
                        for (const m of c.Meetings || []) {
                            if (!m.FormGuideUrl && !m.PreMeetingUrl) continue;
                            meetings.push({ ...m, key: pathOf(rasBase(m)), name: m.Course,
                                group: d.DisciplineFullText || d.Discipline, country: c.CountryName });
                        }
                    }
                }
            } else {
                const params = { source: s === 'ladbrokes' ? 'lad_meetings' : 'pmu_meetings', date: dateInput.value };
                if (s === 'ladbrokes') params.category = catSel.value;
                const payload = await getJson(params);
                if (token !== loadToken) return;
                meetings = (payload.meetings || []).map(m => ({ ...m, key: m.id,
                    group: s === 'ladbrokes' ? m.country : (m.group || 'Other') }));
                meetings.sort((a, b) => String(a.group).localeCompare(b.group) || String(a.name).localeCompare(b.name));
            }
            fillSelect(wanted);
            status.textContent = `${meetings.length} meetings`;
        } catch (err) {
            if (token === loadToken) { showError(content, err); meetingSel.innerHTML = '<option>No meetings</option>'; }
        } finally {
            if (token === loadToken) Puntino.busy(reloadBtn, false);
        }
    }

    function fillSelect(wanted) {
        const groups = {};
        meetings.forEach((m, i) => {
            const label = sourceSel.value === 'ras'
                ? `${m.country} – ${m.name}${m.MeetingClosed ? ' (closed)' : ''}`
                : `${m.name}${m.state && m.state !== m.country ? ' (' + m.state + ')' : ''}${m.country && sourceSel.value === 'pmu' ? ' · ' + m.country : ''}`;
            (groups[m.group] ??= []).push(`<option value="${i}">${esc(label)}</option>`);
        });
        meetingSel.innerHTML = '<option value="">— Select a meeting —</option>' +
            Object.entries(groups).map(([g, opts]) => `<optgroup label="${esc(g)}">${opts.join('')}</optgroup>`).join('');
        meetingSel.disabled = meetings.length === 0;

        if (wanted?.meeting) {
            const key = sourceSel.value === 'ras' ? pathOf(wanted.meeting) : wanted.meeting;
            const idx = meetings.findIndex(m => m.key === key);
            if (idx >= 0) { meetingSel.value = String(idx); openMeeting(meetings[idx], wanted.race); return; }
        }
        setUrl();
    }

    function openMeeting(m, race) {
        if (sourceSel.value === 'ras') showRasMeeting(m);
        else showFeedMeeting(m, race);
    }

    // ================= Ladbrokes / PMU (full form guide) =================
    function showFeedMeeting(m, wantedRace) {
        const now = Date.now();
        const races = m.races || [];
        const next = races.find(r => r.start && new Date(r.start).getTime() > now && !/final|abandon|resulted|arrivee|fin/i.test(r.status));
        const pick = races.find(r => r.id === wantedRace) || next || races[0];

        const buttons = races.map(r => {
            const past = r.start && new Date(r.start).getTime() < now;
            const cls = ['fg-race', r === next ? 'next' : '', past ? 'past' : ''].join(' ');
            return `<button type="button" class="${cls}" data-race="${esc(r.id)}" title="${esc(r.name)} · ${esc(timeStr(r.start))}${r.distance ? ' · ' + esc(r.distance) + 'm' : ''}">R${esc(r.number)}</button>`;
        }).join('');

        content.innerHTML = `
            <div class="fg-meeting-head">
                <strong>${esc(m.name)}</strong>
                <span class="muted-cell">${esc([m.state, m.country].filter(Boolean).join(', '))}${m.track ? ' · Track ' + esc(m.track) : ''}</span>
                ${next ? `<span class="fg-next">Next: <b>R${esc(next.number)}</b> at ${esc(timeStr(next.start))}</span>` : ''}
            </div>
            <div class="fg-races"><span class="fg-label">Races</span>${buttons || '<span class="muted-cell">No races listed</span>'}</div>
            <div id="raceArea"></div>`;

        content.querySelectorAll('.fg-race[data-race]').forEach(b =>
            b.addEventListener('click', () => loadRace(m, races.find(r => String(r.id) === b.dataset.race))));
        if (pick) loadRace(m, pick);
        else setUrl({ meeting: m.key });
    }

    async function loadRace(m, race) {
        const area = document.getElementById('raceArea');
        if (!area || !race) return;
        content.querySelectorAll('.fg-race[data-race]').forEach(b => b.classList.toggle('active', b.dataset.race === String(race.id)));
        setUrl({ meeting: m.key, race: race.id });
        area.innerHTML = '<p class="rc-empty">Loading form guide…</p>';
        status.textContent = `Loading R${race.number}…`;
        const token = loadToken;
        try {
            const payload = await getJson(sourceSel.value === 'ladbrokes'
                ? { source: 'lad_race', id: race.id }
                : { source: 'pmu_race', id: race.id, date: dateInput.value });
            if (token !== loadToken || !document.body.contains(area)) return;
            renderRace(area, { ...payload.race, id: race.id });
            status.textContent = 'Form guide loaded';
        } catch (err) {
            if (token === loadToken) showError(area, err);
        }
    }

    const ordinal = n => n + ({ 1: 'st', 2: 'nd', 3: 'rd' }[n % 100 > 10 && n % 100 < 14 ? 0 : n % 10] || 'th');

    // Finishing order (top 4) + dividends for a race that has run
    function resultBlock(r, runners) {
        const placed = runners.filter(x => x.position).sort((a, b) => a.position - b.position);
        if (!placed.length) return '';

        const podium = placed.slice(0, 4).map(x => `
            <li class="fg-place fg-place-${x.position <= 3 ? x.position : 'n'}">
                <span class="fg-pos">${esc(ordinal(x.position))}</span>
                ${safeImg(x.silk) ? `<img class="fg-silk" src="${esc(safeImg(x.silk))}" alt="" loading="lazy">` : ''}
                <span class="fg-place-name"><b>${esc(x.number)}.</b> ${esc(x.name)}</span>
                <span class="fg-place-note">${esc(x.note || '')}${x.odds != null ? `${x.note ? ' · ' : ''}${Number(x.odds).toFixed(2)}` : ''}</span>
            </li>`).join('');

        const divs = (r.dividends || []).map(d => `
            <tr><td>${esc(d.label)}</td><td class="num fg-form">${esc(d.runners)}</td><td class="num fg-odds">${esc(d.amount)}</td></tr>`).join('');

        return `
            <div class="fg-result">
                <h3 class="fg-result-title">Result</h3>
                <ol class="fg-podium">${podium}</ol>
                ${divs ? `<details class="fg-dividends">
                    <summary>Dividends (${(r.dividends || []).length})</summary>
                    <div class="table-wrap"><table class="table">
                        <thead><tr><th>Bet</th><th class="num">Runners</th><th class="num">Pays</th></tr></thead>
                        <tbody>${divs}</tbody>
                    </table></div>
                </details>` : ''}
            </div>`;
    }

    // Runner name, with the expand caret glued to its last word so it never wraps onto a line of its own
    function horseName(name, caret) {
        const n = esc(name);
        if (!caret) return n;
        const cut = n.lastIndexOf(' ') + 1;
        return `${n.slice(0, cut)}<span class="nowrap">${n.slice(cut)}&nbsp;<span class="fg-caret">▸</span></span>`;
    }

    function renderRace(area, r) {
        const resulted = runners => runners.some(x => x.position);
        let runners = r.runners || [];
        const isResulted = resulted(runners);
        // Once the race has run, list runners in finishing order (unplaced / scratched last)
        if (isResulted) runners = [...runners].sort((a, b) => (a.position || 999) - (b.position || 999) || (a.number ?? 99) - (b.number ?? 99));

        const hasBarrier = runners.some(x => x.barrier != null && x.barrier !== '');
        const hasOdds    = runners.some(x => x.odds != null);
        const cols = 7 + (hasBarrier ? 1 : 0) + (hasOdds ? 1 : 0) + (isResulted ? 1 : 0);

        const rows = runners.map((x, i) => {
            const silk = safeImg(x.silk);
            const parts = [];
            if (x.comment) parts.push(`<p class="fg-comment-runner">${esc(x.comment)}</p>`);
            if (x.details?.length) parts.push(`<ul class="fg-details">${x.details.map(d => `<li>${esc(d)}</li>`).join('')}</ul>`);
            if (x.recent?.length) parts.push(`<div class="table-wrap fg-recent"><table class="table">
                <thead><tr><th>Date</th><th>Track</th><th>Race</th><th class="num">Dist</th><th class="num">Place</th></tr></thead>
                <tbody>${x.recent.map(p => `<tr><td>${esc(p.date)}</td><td>${esc(p.track)}</td><td>${esc(p.race)}</td>
                    <td class="num">${p.distance ? esc(p.distance) + 'm' : ''}</td>
                    <td class="num">${esc(p.place)}${p.field ? '/' + esc(p.field) : ''}</td></tr>`).join('')}</tbody></table></div>`);

            const detail = parts.length ? `<tr class="fg-detail" id="d${i}" hidden><td colspan="${cols}">${parts.join('')}</td></tr>` : '';
            // Phones hide the barrier / form / weight / jockey / trainer columns and show them here, under the name
            const meta = [
                hasBarrier && x.barrier != null && x.barrier !== '' ? `<span><i>Bar</i> ${esc(x.barrier)}</span>` : '',
                x.weight ? `<span><i>Wt</i> ${esc(x.weight)}</span>` : '',
                x.form ? `<span class="fg-form">${esc(x.form)}</span>` : '',
            ].filter(Boolean).join('');
            const people = [x.jockey ? `<span><i>J</i> ${esc(x.jockey)}</span>` : '', x.trainer ? `<span><i>T</i> ${esc(x.trainer)}</span>` : ''].join('');
            const metaSm = meta || people ? `<div class="fg-meta-sm">${meta ? `<div>${meta}</div>` : ''}${people ? `<div>${people}</div>` : ''}</div>` : '';
            return `<tr class="fg-runner${x.scratched ? ' scratched' : ''}${parts.length ? ' has-detail' : ''}${x.position && x.position <= 3 ? ' fg-top fg-top-' + x.position : ''}" data-detail="${parts.length ? 'd' + i : ''}"${parts.length ? ' tabindex="0" aria-expanded="false"' : ''}>
                    ${isResulted ? `<td class="num fg-fin">${x.position ? esc(ordinal(x.position)) : (x.scratched ? 'Scr' : '—')}</td>` : ''}
                    <td class="num fg-c-num">${esc(x.number)}</td>
                    <td class="fg-c-silk">${silk ? `<img class="fg-silk" src="${esc(silk)}" alt="" loading="lazy">` : ''}</td>
                    <td class="fg-c-runner"><span class="fg-horse">${horseName(x.name, parts.length > 0)}</span>
                        <div class="fg-sub">${esc([x.age && x.age + 'yo', x.sex].filter(Boolean).join(' '))}</div>${metaSm}</td>
                    ${hasBarrier ? `<td class="num fg-hide-m">${esc(x.barrier ?? '')}</td>` : ''}
                    <td class="fg-form fg-hide-m">${esc(x.form || '—')}</td>
                    <td class="hide-sm">${esc(x.jockey)}</td>
                    <td class="hide-sm">${esc(x.trainer)}</td>
                    <td class="num fg-hide-m">${esc(x.weight)}</td>
                    ${hasOdds ? `<td class="num fg-odds">${x.odds != null ? Number(x.odds).toFixed(2) : '—'}</td>` : ''}
                </tr>${detail}`;
        }).join('');

        area.innerHTML = `
            <div class="fg-race-head">
                <div class="fg-race-title">
                    <h2>${esc(r.title)}</h2>
                    <button type="button" class="btn-ai" id="aiBtn" hidden${AI_REASON ? ` disabled aria-describedby="aiReason" title="${esc(AI_REASON)}"` : ''}>${AI_ICON} AI analysis</button>
                </div>
                ${AI_REASON ? `<p class="ai-unavailable" id="aiReason" hidden>${esc(AI_REASON)}</p>` : ''}
                <div class="fg-chips">
                    ${r.start ? `<span class="fg-chip">${esc(timeStr(r.start))}</span>` : ''}
                    ${r.distance ? `<span class="fg-chip">${esc(r.distance)}m</span>` : ''}
                    ${r.status ? `<span class="fg-chip">${esc(r.status)}</span>` : ''}
                    ${(r.info || []).map(i => `<span class="fg-chip">${esc(i)}</span>`).join('')}
                </div>
            </div>
            ${resultBlock(r, runners)}
            <div id="aiArea" aria-live="polite"></div>
            ${r.comment ? `<div class="fg-comment">${esc(r.comment)}</div>` : ''}
            <p class="fg-hint">${isResulted ? 'Runners in finishing order. ' : ''}Select a runner for details${runners.some(x => x.recent?.length) ? ' and recent runs' : ''}.</p>
            <div class="table-wrap"><table class="table fg-runners">
                <thead><tr>${isResulted ? '<th class="num">Fin</th>' : ''}<th class="num">#</th><th><span class="sr-only">Silk</span></th><th>Runner</th>${hasBarrier ? '<th class="num fg-hide-m">Bar</th>' : ''}
                    <th class="fg-hide-m">Form</th><th class="hide-sm">Jockey</th><th class="hide-sm">Trainer</th><th class="num fg-hide-m">Wt</th>${hasOdds ? '<th class="num">Odds</th>' : ''}</tr></thead>
                <tbody>${rows || `<tr><td colspan="${cols}" class="muted-cell">No runners</td></tr>`}</tbody>
            </table></div>`;

        const toggle = tr => {
            const d = tr.dataset.detail && document.getElementById(tr.dataset.detail);
            if (!d) return;
            d.hidden = !d.hidden;
            tr.classList.toggle('open', !d.hidden);
            tr.setAttribute('aria-expanded', String(!d.hidden));
        };
        const aiBtn = area.querySelector('#aiBtn');
        if (aiBtn && !AI_REASON) aiBtn.addEventListener('click', () => runAnalysis(area, r, isResulted, false));
        showSavedAnalysis(area, r, isResulted);

        area.querySelectorAll('tr.fg-runner.has-detail').forEach(tr => {
            tr.addEventListener('click', () => toggle(tr));
            tr.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(tr); } });
        });
    }

    // ================= AI analysis (feature: race_analysis) =================
    const AI_ICON = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/></svg>';

    // POST JSON with the session's CSRF token (layout meta tag, see public/js/app.js)
    async function postJson(url, payload) {
        const res = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
                ...Puntino.csrfHeaders() },
            body: JSON.stringify(payload),
        });
        let data;
        try { data = await res.json(); }
        catch { throw new Error(`The server returned HTTP ${res.status}. Your session may have expired — reload the page.`); }
        if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
        return data;
    }

    async function runAnalysis(area, r, isResulted, force) {
        const box = area.querySelector('#aiArea');
        const btn = area.querySelector('#aiBtn');
        if (!box) return;
        Puntino.busy(btn, true);
        box.innerHTML = `<div class="ai-panel ai-loading"><span class="ai-spinner" aria-hidden="true"></span>
            Analysing ${esc(r.title)}… this can take up to a minute.</div>`;
        const race = { source: sourceSel.value, race: r.id, date: dateInput.value };

        try {
            const data = await postJson(AI_URL, { ...race, force });
            if (!document.body.contains(box)) return;
            box.innerHTML = aiResult(data, isResulted);
            wirePanel(box, area, r, isResulted);
        } catch (err) {
            console.error('[Form guide AI Error]', err);
            box.innerHTML = `<div class="flash flash-error rc-error">AI analysis failed: ${esc(err.message)}</div>`;
        } finally {
            Puntino.busy(btn, false);
        }
    }

    // Re-run and Save buttons of a rendered analysis panel
    function wirePanel(box, area, r, isResulted) {
        const race = { source: sourceSel.value, race: r.id, date: dateInput.value };
        box.querySelector('[data-ai-rerun]')?.addEventListener('click', e => {
            Puntino.busy(e.currentTarget, true);
            runAnalysis(area, r, isResulted, true);
        });
        box.querySelector('[data-ai-save]')?.addEventListener('click', async e => {
            const ok = await saveAnalysis(e.currentTarget, race);
            if (ok && isResulted) showSavedAnalysis(area, r, isResulted); // saved after the race: offer the review
        });
        box.querySelector('[data-ai-review]')?.addEventListener('click', e => runReview(e.currentTarget, box, r));
    }

    // The user's saved analysis is always shown, whatever the race status, in place of the
    // AI analysis button. The button (rendered hidden) comes back only when nothing is saved.
    async function showSavedAnalysis(area, r, isResulted) {
        const box = area.querySelector('#aiArea');
        const reveal = () => area.querySelectorAll('#aiBtn, #aiReason').forEach(el => { el.hidden = false; });
        try {
            const res = await fetch(`${SAVED_URL}?${new URLSearchParams({ source: sourceSel.value, race: r.id })}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const data = await res.json();
            if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
            if (!document.body.contains(box)) return;
            if (!data.saved) return reveal();
            box.innerHTML = aiResult(data.saved, isResulted, true);
            wirePanel(box, area, r, isResulted);
            area.querySelector('#aiBtn')?.remove();
            area.querySelector('#aiReason')?.remove();
        } catch (err) {
            console.error('[Form guide AI Error]', err);
            reveal();
        }
    }

    async function saveAnalysis(btn, race) {
        Puntino.busy(btn, true);
        try {
            await postJson(SAVE_URL, race);
            Puntino.busy(btn, false);
            markSaved(btn);
            return true;
        } catch (err) {
            console.error('[Form guide AI Error]', err);
            Puntino.busy(btn, false);
            Puntino.showError(`Could not save the analysis: ${err.message}`);
            return false;
        }
    }

    function markSaved(btn) {
        btn.disabled = true;
        btn.textContent = '✓ Saved';
        btn.title = 'This analysis is saved';
    }

    // savedView: the user's saved analysis (Saved badge, full date). On a race that has run it is
    // read-only: no Save / Re-run.
    function aiResult(d, isResulted, savedView = false) {
        const actions = !(savedView && isResulted);
        const a = d.analysis;
        const runner = x => `<b>#${esc(x.number)} ${esc(x.name)}</b>`;
        // Tip decision model: green dot on the tip most likely to be a hit, hit % on every scored tip
        const dec = a.decision?.probabilities ? a.decision : null;
        const prob = x => dec?.probabilities?.[x.number];
        const likely = x => dec && String(x.number) === String(dec.likely)
            ? `<span class="ai-likely-dot" title="Likely hit: ${esc(prob(x))}% chance to win (tip decision model)" aria-label="Likely hit"></span>` : '';
        const hitPct = x => prob(x) !== undefined ? `<span class="ai-hit-prob">${esc(prob(x))}% hit</span>` : '';
        // Market baseline: the odds-implied chance and the AI's adjustment to it (analyses made before it have neither)
        const marketNote = x => x.market_pct != null
            ? ` <span class="muted-cell">(market ${esc(x.market_pct)}%${x.adjust ? `, AI ${x.adjust > 0 ? '+' : ''}${esc(x.adjust)}` : ''})</span>` : '';
        const picks = a.picks.map((p, i) => `
            <li class="ai-pick ai-pick-${i + 1}">
                <span class="ai-rank">${i + 1}</span>
                <div>
                    <div class="ai-pick-head">${likely(p)}${runner(p)}
                        ${p.confidence ? `<span class="badge ai-conf ai-conf-${esc(p.confidence)}">${esc(p.confidence)} confidence</span>` : ''}
                        ${p.win_chance ? `<span class="ai-chance">${esc(p.win_chance)} to win${marketNote(p)}</span>` : ''}
                        ${hitPct(p)}
                    </div>
                    <p>${esc(p.reason)}</p>
                </div>
            </li>`).join('');
        const special = (label, x, cls) => x ? `<div class="ai-special ${cls}"><span class="fg-label">${label}</span>${likely(x)}${runner(x)} ${hitPct(x)}<p>${esc(x.reason)}</p></div>` : '';
        const decision = dec ? `<p class="ai-decision"><span class="ai-likely-dot"></span>
            <span><b>Likely hit:</b> #${esc(dec.likely)} · ${esc(dec.probabilities[dec.likely])}% chance to win${dec.other != null ? ` · ${esc(dec.other)}% an untipped runner wins` : ''}
            <span class="muted-cell">(decision model: ${esc(dec.model)}${dec.confidence != null ? `, ${esc(dec.confidence)}% confidence` : ''}${dec.raw?.probabilities?.[dec.likely] != null ? `; calibrated from ${esc(dec.raw.probabilities[dec.likely])}%${dec.market?.[dec.likely] != null ? `, market ${esc(dec.market[dec.likely])}%` : ''}` : ''})</span></span></p>` : '';
        const list = (title, items, cls) => items.length ? `<div class="ai-list ${cls}"><h4>${title}</h4><ul>${items.map(i => `<li>${i}</li>`).join('')}</ul></div>` : '';
        const when = savedView
            ? new Date(d.generatedAt).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
            : new Date(d.generatedAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

        // Post-race review: only for a saved analysis of a race that has run
        const reviewable = savedView && isResulted;
        const reviewSlot = !reviewable ? ''
            : `<div class="ai-review-slot">${d.review ? reviewHtml(d.review)
                : REVIEW_REASON ? `<p class="ai-note">${esc(REVIEW_REASON)}</p>`
                : `<div class="ai-review-cta"><p>Results are in. Review this analysis against the result to see where it went right or wrong, and get recommendations.</p>
                    <button type="button" class="btn-gold btn-inline" data-ai-review>${AI_ICON} Review analysis</button></div>`}</div>`;

        return `
            <div class="ai-panel">
                <div class="ai-head">
                    <h3>${AI_ICON} AI analysis &amp; tips</h3>
                    <span class="muted-cell">${savedView ? '<span class="badge ai-saved-badge">Saved</span> ' : ''}${d.review ? '<span class="badge ai-reviewed-badge" title="A post-race review of this analysis is available below">✓ Reviewed</span> ' : ''}${esc(d.model)} · ${when}${d.cached ? ' · cached result' : ''}</span>
                    ${actions ? `<span class="ai-actions">
                        <button type="button" class="btn-gold btn-inline ai-save" data-ai-save
                            ${d.saved ? 'disabled title="This analysis is saved">✓ Saved' : 'title="Keep this analysis">Save'}</button>
                        ${AI_REASON ? '' : '<button type="button" class="btn-ghost ai-rerun" data-ai-rerun>Re-run</button>'}
                    </span>` : ''}
                </div>
                ${isResulted ? `<p class="ai-note">This race has already run. The AI was not shown the result, so compare its tips with the result above.${savedView ? '' : ' Save the analysis to get an AI review of it against the result.'}</p>` : ''}
                ${a.summary ? `<p class="ai-summary">${esc(a.summary)}</p>` : ''}
                ${decision}
                <ol class="ai-picks">${picks}</ol>
                <div class="ai-specials">
                    ${a.baseline && !a.value ? `<div class="ai-special ai-value"><span class="fg-label">Value</span><p>No value bet: no runner's price beats its rated chance by enough.</p></div>` : special('Value', a.value, 'ai-value')}
                    ${special('Roughie', a.roughie, 'ai-roughie')}
                </div>
                <div class="ai-lists">
                    ${list('Suggested bets', a.bets.map(esc), 'ai-bets')}
                    ${list('Risks to avoid', a.avoid.map(x => `${runner(x)} — ${esc(x.reason)}`), 'ai-avoid')}
                    ${list('Watch out for', a.warnings.map(esc), 'ai-warn')}
                </div>
                <p class="ai-disclaimer">AI tips are an opinion based on the form shown here, not a guarantee. Bet responsibly.</p>
                ${reviewSlot}
            </div>`;
    }

    // ================= AI analysis review (feature: race_review) =================
    function reviewHtml(d) {
        const rv = d.review || {};
        const hit = rv.verdict === 'hit';
        const ul = (title, items, cls) => items?.length ? `<div class="ai-list ${cls}"><h4>${title}</h4><ul>${items.map(i => `<li>${esc(i)}</li>`).join('')}</ul></div>` : '';
        const place = p => p ? ({ 1: '1st', 2: '2nd', 3: '3rd' }[p] || `${p}th`) : 'unplaced';
        const tips = (rv.tips || []).map(t => `
            <li><span class="badge ai-rv-${esc(t.verdict || 'none')}">${esc(t.verdict || '—')}</span>
                <b>#${esc(t.number)} ${esc(t.name)}</b> <span class="muted-cell">finished ${place(rv.positions?.[t.number])}</span>
                <p>${esc(t.comment)}</p></li>`).join('');
        const winner = rv.winner ? `#${esc(rv.winner.number)} ${esc(rv.winner.name)}` : 'the winner';
        const when = new Date(d.reviewedAt).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

        return `
            <div class="ai-review">
                <div class="ai-head">
                    <h3>${AI_ICON} Analysis review</h3>
                    <span class="muted-cell">${esc(d.model)} · ${when}</span>
                    ${REVIEW_REASON ? '' : '<span class="ai-actions"><button type="button" class="btn-ghost" data-ai-review>Review again</button></span>'}
                </div>
                <p class="ai-verdict ${hit ? 'ai-verdict-hit' : 'ai-verdict-miss'}">
                    <b>${hit ? 'HIT' : 'MISS'}</b> — ${winner} won${hit ? ` (tipped as ${esc(rv.caughtBy)})` : ', not tipped'}.
                    ${rv.likelyWon === true ? ' The green-dot likely hit won.' : rv.likelyWon === false ? ' The green-dot likely hit did not win.' : ''}
                </p>
                ${rv.summary ? `<p class="ai-summary">${esc(rv.summary)}</p>` : ''}
                ${rv.winner_missed ? `<div class="ai-special"><span class="fg-label">${hit ? 'Why the winner won' : 'Why we missed the winner'}</span><p>${esc(rv.winner_missed)}</p></div>` : ''}
                ${tips ? `<div class="ai-list"><h4>Tips, one by one</h4><ul class="ai-rv-tips">${tips}</ul></div>` : ''}
                <div class="ai-lists">
                    ${ul('What went right', rv.went_right, 'ai-bets')}
                    ${ul('Where it went wrong', rv.went_wrong, 'ai-avoid')}
                    ${rv.luck ? ul('Luck / unknowable', [rv.luck], 'ai-warn') : ''}
                </div>
                <div class="ai-lists">
                    ${ul('Recommendations', rv.recommendations, 'ai-rv-recs')}
                    ${ul('Lessons for next time', rv.lessons, 'ai-rv-lessons')}
                </div>
            </div>`;
    }

    async function runReview(btn, box, r) {
        const slot = box.querySelector('.ai-review-slot');
        Puntino.busy(btn, true);
        try {
            const data = await postJson(REVIEW_URL, { source: sourceSel.value, race: r.id });
            if (!document.body.contains(slot)) return;
            slot.innerHTML = reviewHtml(data.review);
            slot.querySelector('[data-ai-review]')?.addEventListener('click', e => runReview(e.currentTarget, box, r));
            const meta = box.querySelector('.ai-head .muted-cell');
            if (meta && !meta.querySelector('.ai-reviewed-badge')) {
                meta.insertAdjacentHTML('afterbegin', '<span class="badge ai-reviewed-badge" title="A post-race review of this analysis is available below">✓ Reviewed</span> ');
            }
        } catch (err) {
            console.error('[Form guide AI review Error]', err);
            Puntino.busy(btn, false);
            Puntino.showError(`The analysis review failed: ${err.message}`);
        }
    }

    // ================= Racing and Sports (links + PDF) =================
    function rasBase(m) {
        return (abs(m.FormGuideUrl) || abs(m.PreMeetingUrl)).replace(/\/R\d+\/?$/i, '');
    }
    function rasNextRace(m) {
        const match = /\/R(\d+)\/?$/i.exec(m.FormGuideUrl || '');
        return match ? Number(match[1]) : (Number(m.RaceNumber) || null);
    }

    function showRasMeeting(m) {
        if (currentBlobUrl) { URL.revokeObjectURL(currentBlobUrl); currentBlobUrl = null; }
        const base = rasBase(m);
        const next = rasNextRace(m);
        const badge = m.MeetingClosed ? '<span class="badge rc-b-closed">Closed</span>'
            : m.HasResults ? '<span class="badge rc-b-results">Results in</span>'
            : '<span class="badge rc-b-open">Open</span>';

        const races = Array.from({ length: Math.max(MAX_RACES, next || 0) }, (_, i) => {
            const n = i + 1;
            const cls = n === next ? 'fg-race active' : (next && n < next ? 'fg-race past' : 'fg-race');
            return `<a class="${cls}" href="${esc(base + '/R' + n)}" target="_blank" rel="noopener"
                       title="Open race ${n} form guide on Racing and Sports">R${n}</a>`;
        }).join('');

        const results = abs(m.ResultsUrl || m.PostMeetingUrl);
        const pdf = abs(m.PDFUrl);
        content.innerHTML = `
            <div class="fg-meeting-head">
                <strong>${esc(m.name)}</strong>
                <span class="muted-cell">${esc(m.country)} · ${esc(m.group)}</span>
                ${badge}
                ${next ? `<span class="fg-next">Next race: <b>R${esc(next)}</b></span>` : ''}
            </div>
            <div class="fg-races"><span class="fg-label">Race form</span>${races}</div>
            <div class="fg-actions">
                <a class="btn-ghost" href="${esc(base)}" target="_blank" rel="noopener">Open meeting on website ↗</a>
                ${pdf ? `<a class="btn-ghost" href="${esc(pdf)}" target="_blank" rel="noopener">Open PDF on website ↗</a>` : ''}
                ${results ? `<a class="btn-ghost" href="${esc(results)}" target="_blank" rel="noopener">Results ↗</a>` : ''}
            </div>
            <div id="pdfArea"><div class="fg-placeholder">${pdf ? 'Loading race field PDF…' : 'No printable form guide for this meeting.'}</div></div>`;

        setUrl({ meeting: m.key });
        if (pdf) loadPdf(pdf, m);
    }

    async function loadPdf(pdfUrl, m) {
        const area = document.getElementById('pdfArea');
        const token = loadToken;
        status.textContent = 'Loading form guide…';
        try {
            const res = await fetch(`${PDF_URL}?path=${encodeURIComponent(pathOf(pdfUrl))}`);
            const type = res.headers.get('Content-Type') || '';
            if (!res.ok || !type.includes('pdf')) {
                let msg = `HTTP ${res.status}`;
                try { msg = (await res.json()).error || msg; } catch {}
                throw new Error(msg);
            }
            const blob = await res.blob();
            if (token !== loadToken || meetings[meetingSel.value] !== m) return;
            currentBlobUrl = URL.createObjectURL(blob);
            area.innerHTML = `<iframe class="fg-viewer" src="${currentBlobUrl}" title="Form guide for ${esc(m.name)}"></iframe>`;
            status.textContent = 'Form guide loaded';
        } catch (err) {
            if (token !== loadToken) return;
            console.error('[Form guide Error]', err);
            area.innerHTML = `<div class="flash flash-error rc-error">Could not load the form guide here: ${esc(err.message)}</div>
                <p class="fg-hint">Use the race buttons or “Open PDF on website” above, or switch Source to Ladbrokes or PMU for a full form guide.</p>`;
            status.textContent = 'PDF unavailable';
        }
    }

    // --- Events / init ---
    meetingSel.addEventListener('change', () => {
        loadToken++;
        const m = meetings[meetingSel.value];
        if (m) openMeeting(m);
        else { content.innerHTML = '<p class="rc-empty">Select a meeting to view its form guide.</p>'; setUrl(); }
    });
    sourceSel.addEventListener('change', () => { syncControls(); loadMeetings(); });
    dateInput.addEventListener('change', () => loadMeetings());
    catSel.addEventListener('change', () => loadMeetings());
    reloadBtn.addEventListener('click', () => {
        const m = meetings[meetingSel.value];
        loadMeetings(m ? { meeting: m.key } : null);
    });

    (function init() {
        const q = new URLSearchParams(location.search);
        const src = q.get('source') || (q.get('meeting') ? 'ras' : 'ladbrokes');
        if ([...sourceSel.options].some(o => o.value === src)) sourceSel.value = src;
        dateInput.value = /^\d{4}-\d{2}-\d{2}$/.test(q.get('date') || '') ? q.get('date') : todayStr();
        if (['T', 'H', 'G'].includes(q.get('category'))) catSel.value = q.get('category');
        syncControls();
        loadMeetings({ meeting: q.get('meeting'), race: q.get('race') });
    })();
})();
