/**
 * Form guide viewer.
 * Ported from dev_guide/bet_data/form_guide.html. Data comes from the app's own
 * racing/feed endpoint (app/Controllers/RacingFeed.php). Ladbrokes is the only source.
 * Opened from a dashboard row with ?date=&category=&meeting=&race= (source=ladbrokes is kept in the link)
 */
(() => {
    const root = document.getElementById('formGuide');
    if (!root) return;

    const FEED_URL  = root.dataset.feedUrl;
    const AI_URL    = root.dataset.aiUrl;
    const SAVE_URL  = root.dataset.aiSaveUrl;
    const SAVED_URL = root.dataset.aiSavedUrl;
    const AI_REASON = root.dataset.aiReason || ''; // empty = AI analysis available
    const REVIEW_URL    = root.dataset.aiReviewUrl;
    const REVIEW_REASON = root.dataset.aiReviewReason || ''; // empty = post-race review available
    const SOURCE    = 'ladbrokes'; // the only racing feed
    const NOTE      = 'Ladbrokes: runners, barrier, jockey, trainer, weight, last 20 starts, form comments and odds. Times are in your local time zone.';

    const dateInput  = document.getElementById('date');
    const catSel     = document.getElementById('category');
    const meetingSel = document.getElementById('meeting');
    const reloadBtn  = document.getElementById('reloadBtn');
    const content    = document.getElementById('content');
    const status     = document.getElementById('status');
    const sourceNote = document.getElementById('sourceNote');
    const sourceSummary = document.getElementById('sourceSummary'); // only when opened from a record

    let meetings = [];
    let loadToken = 0; // ignore responses that arrive after the user moved on

    // --- Helpers ---
    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }
    const safeImg = url => (/^https:\/\//i.test(url || '') ? url : '');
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
        const p = new URLSearchParams({ source: SOURCE, date: dateInput.value, category: catSel.value });
        for (const [k, v] of Object.entries(extra || {})) if (v) p.set(k, v);
        history.replaceState(null, '', '?' + p);
    }

    // --- Source / controls ---
    function syncControls() {
        sourceNote.textContent = NOTE;
        if (sourceSummary) {
            const date = new Date(dateInput.value + 'T00:00').toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
            sourceSummary.textContent = ['Ladbrokes', date, catSel.options[catSel.selectedIndex]?.text || ''].filter(Boolean).join(' · ');
        }
    }

    async function loadMeetings(wanted) {
        const token = ++loadToken;
        Puntino.busy(reloadBtn, true);
        meetingSel.disabled = true;
        meetingSel.innerHTML = '<option>Loading meetings…</option>';
        content.innerHTML = '<p class="rc-empty">Select a meeting to view its form guide.</p>';
        status.textContent = 'Loading meetings…';
        try {
            const payload = await getJson({ source: 'lad_meetings', date: dateInput.value, category: catSel.value });
            if (token !== loadToken) return;
            meetings = (payload.meetings || []).map(m => ({ ...m, key: m.id, group: m.country }));
            meetings.sort((a, b) => String(a.group).localeCompare(b.group) || String(a.name).localeCompare(b.name));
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
            const label = `${m.name}${m.state && m.state !== m.country ? ' (' + m.state + ')' : ''}`;
            (groups[m.group] ??= []).push(`<option value="${i}">${esc(label)}</option>`);
        });
        meetingSel.innerHTML = '<option value="">— Select a meeting —</option>' +
            Object.entries(groups).map(([g, opts]) => `<optgroup label="${esc(g)}">${opts.join('')}</optgroup>`).join('');
        meetingSel.disabled = meetings.length === 0;

        if (wanted?.meeting || wanted?.race) { // a notification link has only the race
            const idx = meetings.findIndex(m => wanted.meeting ? m.key === wanted.meeting : (m.races || []).some(x => x.id === wanted.race));
            if (idx >= 0) { meetingSel.value = String(idx); showFeedMeeting(meetings[idx], wanted.race); return; }
        }
        setUrl();
    }

    // ================= Meeting and race form guide =================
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
                <span class="muted-cell">${esc([...new Set([m.state, m.country].filter(Boolean))].join(', '))}</span>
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
            const payload = await getJson({ source: 'lad_race', id: race.id });
            if (token !== loadToken || !document.body.contains(area)) return;
            renderRace(area, { ...payload.race, id: race.id, meetingTrack: m.track, profileMatch: payload.profile_match || null, reload: () => loadRace(m, race) });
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

    // One runner's profile match score: +n matches past winners, -n does not; ★ on the best match
    function matchCell(pm, x) {
        const m = pm.runners[String(x.number)];
        if (!m || x.scratched) return '<td class="num fg-c-match"><span class="muted-cell">—</span></td>';
        const s = Number(m.score) || 0;
        // Ties share the star: every runner on the top score
        const top  = pm.best != null ? Number(pm.runners[String(pm.best)]?.score) : NaN;
        const best = Number.isFinite(top) && s === top;
        const tip = [
            m.for?.length ? 'Won more often than chance: ' + m.for.join(', ') : '',
            m.against?.length ? 'Won less often than chance: ' + m.against.join(', ') : '',
        ].filter(Boolean).join('\n') || 'No trait that won clearly more or less often than chance';
        const cls = s > 0 ? 'fg-match-up' : s < 0 ? 'fg-match-down' : 'fg-match-zero';
        return `<td class="num fg-c-match" title="${esc((best ? 'Best profile match\n' : '') + tip)}">
            <span class="fg-match ${cls}${best ? ' fg-match-best' : ''}">${best ? '<span aria-label="Best match">★</span> ' : ''}${s > 0 ? '+' : s < 0 ? '−' : ''}${Math.abs(s).toFixed(1)}</span></td>`;
    }

    function renderRace(area, r) {
        const resulted = runners => runners.some(x => x.position);
        let runners = r.runners || [];
        const isResulted = resulted(runners);
        // Once the race has run, list runners in finishing order (unplaced / scratched last)
        if (isResulted) runners = [...runners].sort((a, b) => (a.position || 999) - (b.position || 999) || (a.number ?? 99) - (b.number ?? 99));

        // Greyhounds: the number is the box, so "Bar" says it twice, unless a reserve runs from another box
        const boxIsNumber = r.discipline === 'G' && runners.every(x => x.barrier == null || x.barrier === '' || String(x.barrier) === String(x.number));
        const hasBarrier = !boxIsNumber && runners.some(x => x.barrier != null && x.barrier !== '');
        // The current price has its own column: "Price moves: opened $4.8, now $6 (drifted)" keeps only the rest
        const detailText = (d, x) => {
            const p = /^Price moves: opened (\$[\d.]+), now \$([\d.]+)(.*)$/.exec(d);
            return p && x.odds != null && Math.abs(Number(p[2]) - Number(x.odds)) < 0.005 ? `Price moves: opened ${p[1]}${p[3]}` : d;
        };
        const hasOdds    = runners.some(x => x.odds != null);
        // Profile match score per runner (server: RaceProfileModel::profileScores), null with too few past races
        const pm       = r.profileMatch?.runners ? r.profileMatch : null;
        const cols = 7 + (hasBarrier ? 1 : 0) + (hasOdds ? 1 : 0) + (isResulted ? 1 : 0) + (pm ? 1 : 0);

        const rows = runners.map((x, i) => {
            const silk = safeImg(x.silk);
            const parts = [];
            if (x.comment) parts.push(`<p class="fg-comment-runner">${esc(x.comment)}</p>`);
            if (x.details?.length) parts.push(`<ul class="fg-details">${x.details.map(d => `<li>${esc(detailText(d, x))}</li>`).join('')}</ul>`);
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
                    ${pm ? matchCell(pm, x) : ''}
                </tr>${detail}`;
        }).join('');

        area.innerHTML = `
            <div class="fg-race-head">
                <div class="fg-race-title">
                    <h2>${esc(String(r.title || '').replace(/^R(\d+) Race \1(?:\s*-\s*|$)/, 'R$1 ').trim())}</h2>
                    <button type="button" class="btn-ai" id="aiBtn" hidden${AI_REASON ? ` disabled aria-describedby="aiReason" title="${esc(AI_REASON)}"` : ''}>${AI_ICON} AI analysis</button>
                </div>
                ${AI_REASON ? `<p class="ai-unavailable" id="aiReason" hidden>${esc(AI_REASON)}</p>` : ''}
                <div class="fg-chips">
                    ${r.start ? `<span class="fg-chip">${esc(timeStr(r.start))}</span>` : ''}
                    ${r.distance ? `<span class="fg-chip">${esc(r.distance)}m</span>` : ''}
                    ${r.status ? `<span class="fg-chip">${esc(r.status)}</span>` : ''}
                    ${r.meetingTrack && !(r.info || []).some(i => i.startsWith('Track:')) ? `<span class="fg-chip">Track: ${esc(r.meetingTrack)}</span>` : ''}
                    ${(r.info || []).map(i => `<span class="fg-chip">${esc(i)}</span>`).join('')}
                </div>
            </div>
            ${resultBlock(r, runners)}
            <div id="aiArea" aria-live="polite"></div>
            ${r.comment ? `<div class="fg-comment">${esc(r.comment)}</div>` : ''}
            <p class="fg-hint">${isResulted ? 'Runners in finishing order. ' : ''}Select a runner for details${runners.some(x => x.recent?.length) ? ' and recent runs' : ''}.</p>
            <div class="table-wrap"><table class="table fg-runners">
                <thead><tr>${isResulted ? '<th class="num">Fin</th>' : ''}<th class="num"${boxIsNumber ? ' title="Runner number and box">Box' : '>#'}</th><th><span class="sr-only">Silk</span></th><th>Runner</th>${hasBarrier ? '<th class="num fg-hide-m">Bar</th>' : ''}
                    <th class="fg-hide-m">Form</th><th class="hide-sm">Jockey</th><th class="hide-sm">Trainer</th><th class="num fg-hide-m">Wt</th>${hasOdds ? '<th class="num">Odds</th>' : ''}${pm ? '<th class="num fg-c-match" title="Profile match: how well the runner\'s type and traits match the winners of past races like this one">Match</th>' : ''}</tr></thead>
                <tbody>${rows || `<tr><td colspan="${cols}" class="muted-cell">No runners</td></tr>`}</tbody>
            </table></div>
            ${pm ? `<p class="fg-hint fg-match-note"><b>Match</b> = how well each runner's type and traits match the winners of ${esc(pm.races)} past reviewed races
                (${esc(pm.basis)}): traits that won more often than chance add to it, traits that won less often take away.
                ${pm.best ? '★ marks the best match (runners level on the top score share it). ' : ''}Small samples, so it is a guide only: it does not change the AI's win chances.</p>` : ''}`;

        const toggle = tr => {
            const d = tr.dataset.detail && document.getElementById(tr.dataset.detail);
            if (!d) return;
            d.hidden = !d.hidden;
            tr.classList.toggle('open', !d.hidden);
            tr.setAttribute('aria-expanded', String(!d.hidden));
        };
        const aiBtn = area.querySelector('#aiBtn');
        if (aiBtn && !AI_REASON) aiBtn.addEventListener('click', () => startAnalysis(area, r, isResulted, false));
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

    // Enough prices for the analysis to start from the market (server: MarketOdds::chances, 75% of the field)
    function hasMarket(r) {
        const field = (r.runners || []).filter(x => !x.scratched && x.number != null);
        return field.length > 0 && field.filter(x => Number(x.odds) > 1).length >= 0.75 * field.length;
    }

    // Pop-up: analyse with or without the odds. Resolves to 'with', 'without', or '' when closed
    function askOdds(rerun) {
        return new Promise(resolve => {
            const dlg = document.createElement('dialog');
            dlg.className = 'ai-odds-dialog';
            dlg.setAttribute('aria-labelledby', 'aiOddsTitle');
            dlg.innerHTML = `<form method="dialog" data-no-ajax>
                <h3 id="aiOddsTitle">${rerun ? 'Re-run' : 'Run'} the AI analysis</h3>
                <p>This race has odds. Should the AI use them?</p>
                <button class="ai-odds-choice" value="with"><b>With odds</b><span>Starts from the market and adjusts it on the form.</span></button>
                <button class="ai-odds-choice" value="without"><b>Without odds</b><span>Hides the odds from the AI: it rates the runners on form alone. Marked "No odds".</span></button>
                ${rerun ? '<p class="muted-cell">The new analysis replaces the saved one.</p>' : ''}
                <button class="btn-ghost" value="">Cancel</button>
            </form>`;
            dlg.addEventListener('click', e => { if (e.target === dlg) dlg.close(''); }); // the backdrop
            dlg.addEventListener('close', () => { dlg.remove(); resolve(dlg.returnValue); });
            document.body.appendChild(dlg);
            dlg.showModal();
        });
    }

    // The AI analysis and Re-run buttons: asks about the odds first, but only when the race has them
    async function startAnalysis(area, r, isResulted, force) {
        const choice = hasMarket(r) ? await askOdds(force) : 'with';
        if (choice) runAnalysis(area, r, isResulted, force, choice === 'without');
    }

    async function runAnalysis(area, r, isResulted, force, withoutOdds) {
        const box = area.querySelector('#aiArea');
        const btn = area.querySelector('#aiBtn');
        if (!box) return;
        if (btn) btn.hidden = true; // the panel takes its place; it comes back only if the analysis fails
        box.innerHTML = `<div class="ai-panel ai-loading"><span class="ai-spinner" aria-hidden="true"></span>
            Analysing ${esc(r.title)}${withoutOdds ? ' without odds' : ''}… this can take up to a minute.</div>`;
        const race = { source: SOURCE, race: r.id, date: dateInput.value, without_odds: withoutOdds };

        let data;
        try {
            data = await postJson(AI_URL, { ...race, force });
        } catch (err) {
            console.error('[Form guide AI Error]', err);
            if (!document.body.contains(box)) return;
            box.innerHTML = `<div class="flash flash-error rc-error">AI analysis failed: ${esc(err.message)}</div>`;
            if (btn) btn.hidden = false;
            return;
        }
        if (!document.body.contains(box)) return;
        box.innerHTML = aiResult(data, isResulted);
        wirePanel(box, area, r, isResulted, withoutOdds, data.analysis);
        btn?.remove();
        area.querySelector('#aiReason')?.remove();

        // Every analysis is saved as soon as it is made (a re-run replaces the earlier save). If saving fails,
        // the panel's Save button stays for a manual retry
        if (await saveAnalysis(box.querySelector('[data-ai-save]'), race)) showSavedAnalysis(area, r, isResulted);
    }

    // Re-run and Save buttons of a rendered analysis panel
    function wirePanel(box, area, r, isResulted, withoutOdds, analysis) {
        const race = { source: SOURCE, race: r.id, date: dateInput.value, without_odds: withoutOdds };
        box.querySelector('[data-ai-rerun]')?.addEventListener('click', () => startAnalysis(area, r, isResulted, true));
        box.querySelector('[data-ai-save]')?.addEventListener('click', async e => {
            const ok = await saveAnalysis(e.currentTarget, race);
            if (ok && isResulted) showSavedAnalysis(area, r, isResulted); // saved after the race: offer the review
        });
        box.querySelector('[data-ai-review]')?.addEventListener('click', e => runReview(e.currentTarget, box, r, analysis));
    }

    // The user's saved analysis is always shown, whatever the race status, in place of the
    // AI analysis button. The button (rendered hidden) comes back only when nothing is saved.
    async function showSavedAnalysis(area, r, isResulted) {
        const box = area.querySelector('#aiArea');
        const reveal = () => area.querySelectorAll('#aiBtn, #aiReason').forEach(el => { el.hidden = false; });
        try {
            const res = await fetch(`${SAVED_URL}?${new URLSearchParams({ source: SOURCE, race: r.id })}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const data = await res.json();
            if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
            if (!document.body.contains(box)) return;
            if (!data.saved) return reveal();
            box.innerHTML = aiResult(data.saved, isResulted, true);
            wirePanel(box, area, r, isResulted, false, data.saved.analysis);
            area.querySelector('#aiBtn')?.remove();
            area.querySelector('#aiReason')?.remove();
            if (!isResulted) watchScratchings(box, r, data.saved);
        } catch (err) {
            console.error('[Form guide AI Error]', err);
            reveal();
        }
    }

    // --- Scratchings since the analysis (server: FieldChanges, kept in analysis.scratchings) ---
    const WATCH_MS = 60000; // the server keeps the feed for a minute too
    let watchTimer = 0;

    const pendingChanges = d => (d?.analysis?.scratchings || []).filter(c => !c.included);
    const pendingKey = d => pendingChanges(d).map(c => `${c.number}:${c.change}`).sort().join(',');
    const changeText = c => `#${c.number} ${c.name} ${c.change === 'reinstated' ? 'is back in the race' : 'was scratched'}`;

    // While the race is open on screen, ask every minute whether a runner was scratched since the analysis;
    // on a change, notify and reload the race so the runners and the warning are up to date
    function watchScratchings(box, r, shown) {
        clearInterval(watchTimer);
        const timer = watchTimer = setInterval(async () => {
            const over = r.start && Date.now() > new Date(r.start).getTime() + 15 * 60000;
            if (!document.body.contains(box) || over) return clearInterval(timer);
            // not in a background tab, nor while a re-run is on its way
            if (document.hidden || box.querySelector('.ai-loading')) return;
            try {
                const res = await fetch(`${SAVED_URL}?${new URLSearchParams({ source: SOURCE, race: r.id })}`, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                const data = await res.json();
                if (!res.ok || !data.saved || timer !== watchTimer || !document.body.contains(box) || box.querySelector('.ai-loading')) return;
                const rerun = data.saved.generatedAt !== shown.generatedAt; // re-run in another tab or device
                if (!rerun && pendingKey(data.saved) === pendingKey(shown)) return;
                clearInterval(timer);
                if (rerun) return r.reload?.();
                const fresh = pendingChanges(data.saved);
                Puntino.notify(fresh.length
                    ? `${r.title}: ${fresh.map(changeText).join('; ')} since your AI analysis. Re-run it to take this into account.`
                    : `${r.title}: the field is back to what your AI analysis was made on.`);
                r.reload?.();
            } catch (err) {
                console.warn('[Form guide] Scratchings check failed', err); // tried again in a minute
            }
        }, WATCH_MS);
    }

    // The warning (changes the analysis did not know) and the record of those a re-run took into account
    function scratchingsHtml(a, isResulted) {
        const log = a.scratchings || [];
        const items = list => `<ul>${list.map(c => `<li><b>${esc(changeText(c))}</b>${c.role ? ` — it was ${esc(c.role)}` : ''}
            <span class="muted-cell">(noted ${esc(new Date(c.noted_at).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }))})</span>
            ${(c.effects || []).map(e => `<br>${esc(e)}`).join('')}</li>`).join('')}</ul>`;
        const late = log.filter(c => !c.included);
        const done = log.filter(c => c.included);
        return (late.length ? `<div class="ai-changes ai-changes-late" role="status"><h4>⚠ The field changed after this analysis</h4>${items(late)}
                <p>${isResulted ? 'The tips below were made without knowing this. The review takes it into account.'
                    : `The tips below do not take this into account.${AI_REASON ? '' : ' Re-run the analysis to update them.'}`}</p></div>` : '')
            + (done.length ? `<div class="ai-changes"><h4>Re-run after changes to the field</h4>${items(done)}
                <p>The tips below take this into account. Roles are from the earlier analysis.</p></div>` : '');
    }

    async function saveAnalysis(btn, race) {
        Puntino.busy(btn, true);
        try {
            await postJson(SAVE_URL, race);
            Puntino.busy(btn, false);
            markSaved(btn);
            Puntino.bell?.refresh(); // a re-run deals with an "odds are in" notification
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
        const noOdds = a.baseline === 'ai'; // server: RaceAnalysisService::madeWithoutOdds
        // Market baseline: the odds-implied chance and the AI's adjustment to it (analyses made before it have neither)
        const marketNote = x => x.market_pct != null
            ? ` <span class="muted-cell">(market ${esc(x.market_pct)}%${x.adjust ? `, AI ${x.adjust > 0 ? '+' : ''}${esc(x.adjust)}` : ''})</span>` : '';
        // Guidelines (G…), past-race case notes (C…) and winner profiles (P) the analysis cited; older analyses have none
        const refs = Object.fromEntries((a.references || []).map(r => [r.ref, r]));
        const refKind = { guideline: 'House guideline', case: 'Past race review', profiles: 'Winner profiles' };
        const refChips = list => (list || []).length ? `<span class="ai-refs">${list.map(id => `<span class="ai-ref ai-ref-${esc(refs[id]?.kind || 'other')}"
            title="${esc((refKind[refs[id]?.kind] || 'Reference') + (refs[id] ? ': ' + refs[id].text : ''))}">${esc(id)}</span>`).join('')}</span>` : '';
        // What the value or roughie reason adds to another reason for the same runner
        const extraReason = (x, p) => {
            const said = String(p.reason || '').trim(), t = String(x.reason || '').trim();
            return t.startsWith(said) ? t.slice(said.length).trim() : t;
        };
        // a.measured: every point has a figure from the race data, so an empty side means that none was found
        const none = '<p class="muted-cell">Nothing measurable in the race data.</p>';
        const points = x => (x.advantages?.length || x.risks?.length) ? `<div class="ai-points">
                ${x.advantages?.length ? `<div class="ai-pros"><h5>Advantages</h5><ul>${x.advantages.map(s => `<li>${esc(s)}</li>`).join('')}</ul></div>` : a.measured ? `<div class="ai-pros"><h5>Advantages</h5>${none}</div>` : ''}
                ${x.risks?.length ? `<div class="ai-cons"><h5>Risks</h5><ul>${x.risks.map(s => `<li>${esc(s)}</li>`).join('')}</ul></div>` : a.measured ? `<div class="ai-cons"><h5>Risks</h5>${none}</div>` : ''}
            </div>` : '';
        // Value or roughie that is already a pick: a tag and its reason on that pick, not a second box with the same points
        const isPick = x => x && a.picks.some(p => String(p.number) === String(x.number));
        const alsoAs = p => [['Value', a.value], ['Roughie', a.roughie]].filter(([, x]) => x && String(x.number) === String(p.number));
        // The heading already has the chances: keep only who it is ahead of and behind
        const rankWhy = p => { const t = String(p.rank_reason || '').replace(/^Ranked \w+: final win chance [\d.]+%(?: \([^)]*\))?\.\s*/, ''); return t === p.reason ? '' : t; };
        const withPoints = (x, others) => ({ ...x, ...Object.fromEntries(['advantages', 'risks'].map(k => [k, [...new Set([x, ...others].flatMap(o => o[k] || []))]])) });
        const picks = a.picks.map((p, i) => `
            <li class="ai-pick ai-pick-${i + 1}">
                <span class="ai-rank">${i + 1}</span>
                <div>
                    <div class="ai-pick-head">${runner(p)}
                        ${p.confidence ? `<span class="badge ai-conf ai-conf-${esc(p.confidence)}">${esc(p.confidence)} confidence</span>` : ''}
                        ${p.win_chance ? `<span class="ai-chance">${esc(p.win_chance)} to win${marketNote(p)}</span>` : ''}
                        ${alsoAs(p).map(([label]) => `<span class="badge ai-also">Also ${label.toLowerCase()}</span>`).join('')}
                        ${refChips([...new Set([...(p.refs || []), ...alsoAs(p).flatMap(([, x]) => x.refs || [])])])}
                    </div>
                    ${rankWhy(p) ? `<p class="ai-rank-why">${esc(rankWhy(p))}</p>` : ''}
                    <p>${esc(p.reason)}</p>
                    ${alsoAs(p).map(([label, x]) => extraReason(x, p) ? `<p><b>${label}:</b> ${esc(extraReason(x, p))}</p>` : '').join('')}
                    ${points(withPoints(p, alsoAs(p).map(([, x]) => x)))}
                </div>
            </li>`).join('');
        const sameTip = a.value && a.roughie && String(a.value.number) === String(a.roughie.number);
        const special = (label, x, cls, more = '') => x ? `<div class="ai-special ${cls}"><span class="fg-label">${label}</span>${runner(x)} ${refChips(x.refs)}<p>${esc(x.reason)}</p>${more ? `<p>${esc(more)}</p>` : ''}${points(x)}</div>` : '';
        // Each guideline once: its importance (0-10), why, and what it did. Those not used are folded away
        const cited = Object.fromEntries((a.references || []).map(r => [r.ref, r]));
        const scored = new Set((a.guideline_scores || []).map(g => g.ref));
        const forRunners = list => list?.length ? ` · for ${list.map(n => '#' + esc(n)).join(', ')}` : '';
        const guideline = g => {
            const c = cited[g.ref];
            const notes = [...new Set([g.why, c?.how].filter(Boolean))];
            return `<li>${pointsBadge(g.points)} <span class="ai-ref ai-ref-guideline">${esc(g.ref)}</span> ${esc(g.text)}
                ${notes.map(n => `<br><span>${esc(n)}</span>`).join('')}
                ${g.used ? `<br><span class="muted-cell">Used in the ratings${forRunners([...new Set([...(g.runners || []), ...(c?.runners || [])].map(String))])}</span>` : ''}
                ${g.used && g.points !== null && g.points <= 3 ? '<span class="badge badge-error" title="The AI cited it although it gave it 3 points or fewer">Used despite low points</span>' : ''}</li>`;
        };
        const byPoints = [...(a.guideline_scores || [])].sort((x, y) => (y.points ?? -1) - (x.points ?? -1));
        const used   = byPoints.filter(g => g.used);
        const unused = byPoints.filter(g => !g.used);
        const scores = byPoints.length ? `<div class="ai-list ai-references"><h4>Guidelines used in this race</h4>
            ${used.length ? `<ul>${used.map(guideline).join('')}</ul>` : '<p class="muted-cell">None.</p>'}
            ${unused.length ? `<details class="ai-unused"><summary>${unused.length} guideline${unused.length > 1 ? 's' : ''} not used</summary><ul>${unused.map(guideline).join('')}</ul></details>` : ''}</div>` : '';
        const others = (a.references || []).filter(r => !scored.has(r.ref));
        const references = others.length ? `<div class="ai-list ai-references"><h4>What ${scored.size ? 'else ' : ''}this analysis drew on</h4><ul>${others.map(r => `
            <li>${refChips([r.ref])} <span class="muted-cell">${esc(refKind[r.kind] || 'Reference')}:</span> ${esc(r.text)}
                ${r.how ? `<br><span>${esc(r.how)}</span>` : ''}
                ${r.runners?.length ? `<br><span class="muted-cell">Cited${forRunners(r.runners)}</span>` : ''}</li>`).join('')}</ul></div>`
            : (!(a.references || []).length && a.picks.some(p => 'refs' in p) ? '<p class="ai-note">This analysis did not rely on any house guideline, past race review or winner profile.</p>' : '');
        const list = (title, items, cls) => items.length ? `<div class="ai-list ${cls}"><h4>${title}</h4><ul>${items.map(i => `<li>${i}</li>`).join('')}</ul></div>` : '';
        const when = savedView
            ? new Date(d.generatedAt).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
            : new Date(d.generatedAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

        // Post-race review: only for a saved analysis of a race that has run
        const reviewable = savedView && isResulted;
        const reviewSlot = !reviewable ? ''
            : `<div class="ai-review-slot">${d.review ? reviewHtml(d.review, a)
                : REVIEW_REASON ? `<p class="ai-note">${esc(REVIEW_REASON)}</p>`
                : `<div class="ai-review-cta"><p>Results are in. Review this analysis against the result to see where it went right or wrong, and get recommendations.</p>
                    <button type="button" class="btn-gold btn-inline" data-ai-review>${AI_ICON} Review analysis</button></div>`}</div>`;

        return `
            <div class="ai-panel">
                <div class="ai-head">
                    <h3>${AI_ICON} AI analysis &amp; tips</h3>
                    <span class="muted-cell">${savedView ? '<span class="badge ai-saved-badge">Saved</span> ' : ''}${noOdds ? `<span class="badge rc-b-noodds" title="${a.odds_withheld ? 'Analysed without odds by choice' : 'This race had no odds when it was analysed'}">No odds</span> ` : ''}${d.review ? '<span class="badge ai-reviewed-badge" title="A post-race review of this analysis is available below">✓ Reviewed</span> ' : ''}${esc(d.model)} · ${when}${d.cached ? ' · cached result' : ''}</span>
                    ${actions ? `<span class="ai-actions">
                        <button type="button" class="btn-gold btn-inline ai-save" data-ai-save
                            ${d.saved ? 'disabled title="This analysis is saved">✓ Saved' : 'title="Keep this analysis">Save'}</button>
                        ${AI_REASON ? '' : '<button type="button" class="btn-ghost ai-rerun" data-ai-rerun>Re-run</button>'}
                    </span>` : ''}
                </div>
                ${isResulted ? `<p class="ai-note">This race has already run. The AI was not shown the result, so compare its tips with the result above.${savedView ? '' : ' Save the analysis to get an AI review of it against the result.'}</p>` : ''}
                ${noOdds ? `<p class="ai-note"><b>${a.odds_withheld ? 'Analysed without odds, by choice.' : 'Analysed with no odds.'}</b> These tips are the AI's own estimate from the form, without the market to start from, and are usually less reliable.${actions && !AI_REASON && !a.odds_withheld ? ' Re-running it once prices are up replaces this analysis.' : ''}</p>` : ''}
                ${scratchingsHtml(a, isResulted)}
                ${a.summary ? `<p class="ai-summary">${esc(a.summary)}</p>` : ''}
                <ol class="ai-picks">${picks}</ol>
                <div class="ai-specials">
                    ${a.baseline && !a.value ? `<div class="ai-special ai-value"><span class="fg-label">Value</span><p>${noOdds ? 'No value bet: the analysis had no odds to compare with.' : "No value bet: no runner's price beats its rated chance by enough."}</p></div>` : isPick(a.value) ? '' : sameTip ? special('Value and roughie', withPoints(a.value, [a.roughie]), 'ai-value', extraReason(a.roughie, a.value)) : special('Value', a.value, 'ai-value')}
                    ${isPick(a.roughie) || sameTip ? '' : special('Roughie', a.roughie, 'ai-roughie')}
                </div>
                <div class="ai-lists">
                    ${list('Suggested bets', a.bets.map(esc), 'ai-bets')}
                    ${list('Risks to avoid', a.avoid.map(x => `${runner(x)} — ${esc(x.reason)}`), 'ai-avoid')}
                    ${list('Watch out for', a.warnings.map(esc), 'ai-warn')}
                </div>
                ${scores}
                ${references}
                <p class="ai-disclaimer">AI tips are an opinion based on the form shown here, not a guarantee. Bet responsibly.</p>
                ${reviewSlot}
            </div>`;
    }

    // ================= AI analysis review (feature: race_review) =================
    // a: the analysis it reviews, shown above it, so what stands there is not said again
    function reviewHtml(d, a = {}) {
        const rv = d.review || {};
        const hit = rv.verdict === 'hit';
        const ul = (title, items, cls) => items?.length ? `<div class="ai-list ${cls}"><h4>${title}</h4><ul>${items.map(i => `<li>${esc(i)}</li>`).join('')}</ul></div>` : '';
        const place = p => p ? ({ 1: '1st', 2: '2nd', 3: '3rd' }[p] || `${p}th`) : 'unplaced';
        const tips = (rv.tips || []).map(t => `
            <li><span class="badge ai-rv-${esc(t.verdict || 'none')}">${esc(t.verdict || '—')}</span>
                <b>#${esc(t.number)} ${esc(t.name)}</b> <span class="muted-cell">finished ${place(rv.positions?.[t.number])}</span>
                <p>${esc(t.comment)}</p></li>`).join('');
        const hitPct = rv.missed == null ? null : +(100 - rv.missed).toFixed(1); // server: HitRule::hitPct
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
                    <b>${hit ? 'HIT' : rv.missed == null ? 'MISS' : 'MISSED'}${rv.missed == null ? '' : ` ${esc(hit ? hitPct : rv.missed)}%`}</b> — ${winner} won, ${rv.caughtBy
                        ? `tipped as ${esc(rv.caughtBy)}` : 'not tipped'}${rv.score ? ' (a hit needs pick 1 or pick 2 to win)' : ''}.
                    ${rv.missed == null ? '' : `The % counts how many of all the tips, value and roughie included, ${hit ? 'made' : 'missed'} the first four places (first three with 3 tips), any order.`}
                </p>
                ${exoticsHtml(rv.exotics)}
                ${rv.summary ? `<p class="ai-summary">${esc(rv.summary)}</p>` : ''}
                ${preJumpHtml(rv, hit, a)}
                ${rv.winner_missed ? `<div class="ai-special"><span class="fg-label">${rv.caughtBy ? 'Why the winner won' : 'Why we missed the winner'}</span><p>${esc(rv.winner_missed)}</p></div>` : ''}
${profilesHtml(rv)}
                ${tips ? `<div class="ai-list"><h4>Tips, one by one</h4><ul class="ai-rv-tips">${tips}</ul></div>` : ''}
                <div class="ai-lists">
                    ${ul('What went right', rv.went_right, 'ai-bets')}
                    ${ul('Where it went wrong', rv.went_wrong, 'ai-avoid')}
                    ${rv.luck ? ul('Luck / unknowable', [rv.luck], 'ai-warn') : ''}
                </div>
                ${checksHtml(rv, a)}
                ${rv.errors?.length ? `<div class="ai-list ai-rv-errors"><h4>Mistakes, tagged</h4><ul>${rv.errors.map(e => `
                    <li><span class="badge insights-scope">${esc(e.tag.replace(/_/g, ' '))}</span>${e.direction ? ` <span class="muted-cell">${esc(e.direction)}</span>` : ''}${e.runner ? ` <b>#${esc(e.runner)}</b>` : ''}${e.note ? ` — ${esc(e.note)}` : ''}</li>`).join('')}</ul></div>` : ''}
                ${d.learning ? `<p class="ai-note">${esc(d.learning)}</p>` : ''}
                <div class="ai-lists">
                    ${rv.themes?.length
                        ? `<div class="ai-list ai-rv-recs"><h4>Recommendations</h4><ul>${rv.themes.map(t => `<li>${esc(t.text)}${t.theme && t.theme !== 'other'
                            ? ` <span class="badge insights-scope" title="Category from the review trigger (decision model), ${esc(t.confidence)}% sure">${esc(t.theme.replace(/_/g, ' '))}</span>` : ''}</li>`).join('')}</ul></div>`
                        : ul('Recommendations', rv.recommendations, 'ai-rv-recs')}
                    ${ul('Lessons for next time', rv.lessons, 'ai-rv-lessons')}
                </div>
            </div>`;
    }

    // What the reviewer said of each guideline, past race and profile, once each: did it help, and were its points right
    function checksHtml(rv, a) {
        const shown  = new Set([...(a.guideline_scores || []), ...(a.references || [])].map(g => g.ref)); // full text is in the analysis above
        const byRef  = new Map();
        for (const c of rv.references_check || []) byRef.set(c.ref, { ...c, helped: c.verdict, notes: [c.note] });
        for (const c of rv.guideline_scores_check || []) {
            const x = byRef.get(c.ref) || { ref: c.ref, text: c.text, kind: 'guideline', notes: [] };
            byRef.set(c.ref, { ...x, points: c.points, right: c.verdict, notes: [...x.notes, c.note] });
        }
        if (!byRef.size) return '';
        const mark = (cls, label) => `<span class="badge ai-rv-${cls}">${esc(label)}</span>`;
        return `<div class="ai-list ai-rv-refs"><h4>Did the guidelines and past races help?</h4><ul>${[...byRef.values()].map(c => `
            <li><span class="ai-ref ai-ref-${esc(c.kind || 'other')}" title="${esc(c.text)}">${esc(c.ref)}</span>
                ${c.helped ? mark(c.helped === 'helped' ? 'right' : c.helped === 'hurt' ? 'wrong' : 'none', c.helped.replace('_', ' ')) : ''}
                ${c.right ? `${pointsBadge(c.points)} ${mark(c.right === 'right' ? 'right' : 'wrong', c.right === 'right' ? 'points right' : `points ${c.right.replace('_', ' ')}`)}` : ''}
                ${shown.has(c.ref) ? '' : esc(c.text)}
                ${[...new Set(c.notes.filter(Boolean))].map(n => `<p>${esc(n)}</p>`).join('')}</li>`).join('')}</ul></div>`;
    }

    // Why it hit or missed: the first two picks beside the winner on what was known before the jump (older reviews have none)
    function preJumpHtml(rv, hit, a = {}) {
        const why = rv.result_reason, pj = rv.pre_jump;
        if (!why?.text && !pj?.runners?.length) return '';
        const cause = { judgement: ['right', 'Good judgement', 'The pre-jump figures pointed to this'], mistake: ['wrong', 'Mistake', 'The pre-jump figures pointed to the winner'],
            luck: ['unlucky', 'Luck', 'Nothing before the jump pointed to this'] }[why?.cause];
        const ul = (items, cls, title) => `<div class="${cls}"><h5>${title}</h5>${items?.length ? `<ul>${items.map(s => `<li>${esc(s)}</li>`).join('')}</ul>` : '<p class="muted-cell">Nothing measurable</p>'}</div>`;
        // Only the figures its tip above does not have
        const figures = r => {
            const tip = (a.picks || []).find(p => String(p.number) === String(r.number));
            if (!tip) return `<div class="ai-points">${ul(r.advantages, 'ai-pros', 'Advantages')}${ul(r.risks, 'ai-cons', 'Risks')}</div>`;
            const said = new Set([...(tip.advantages || []), ...(tip.risks || [])]);
            const pros = (r.advantages || []).filter(s => !said.has(s)), cons = (r.risks || []).filter(s => !said.has(s));
            const note = '<p class="muted-cell">Advantages and risks: see its tip above.</p>';
            return pros.length || cons.length
                ? `<div class="ai-points">${pros.length ? ul(pros, 'ai-pros', 'More advantages') : ''}${cons.length ? ul(cons, 'ai-cons', 'More risks') : ''}</div>` : said.size ? note : '';
        };
        return `<div class="ai-special ai-prejump"><span class="fg-label">Why it ${hit ? 'hit' : 'missed'}: before the jump</span>
            ${cause ? `<span class="badge ai-rv-${cause[0]}" title="${cause[2]}">${cause[1]}</span>` : ''}
            ${why?.text ? `<p>${esc(why.text)}</p>` : ''}
            ${(pj?.runners || []).map(r => `<div class="ai-prejump-row"><b>#${esc(r.number)} ${esc(r.name)}</b> <span class="muted-cell">${esc(r.role)}${r.finished ? ` · finished ${esc(r.finished)}` : ' · unplaced'}${
                r.odds ? ` · $${esc(r.odds)}` : ''}${r.market_pct != null ? ` · market ${esc(r.market_pct)}%` : ''}${r.ai_pct != null ? ` · AI ${esc(r.ai_pct)}%` : ''}</span>
                ${figures(r)}</div>`).join('')}
            ${pj?.minutes_to_jump != null && pj.minutes_to_jump >= 0 ? `<p class="muted-cell">As it stood when analysed, ${esc(pj.minutes_to_jump)} min before the start.</p>` : ''}</div>`;
    }

    // A guideline's importance in the race: 0-3 must not be used, 4-6 counts a little, 7-10 counts most
    function pointsBadge(p) {
        const cls = p === null || p <= 3 ? 'badge-user' : p <= 6 ? 'badge-pending' : 'badge-success';
        return `<span class="badge ${cls}" title="Importance in this race, given by the AI before rating the runners">${p === null ? 'Not scored' : `${esc(p)}/10`}</span>`;
    }

    // Would the picks have won the quinella and trifecta (server: HitRule::exotics; null = not known)
    function exoticsHtml(x) {
        if (!x) return '';
        const mark = (won, label, title) => `<span class="badge ${won ? 'an-b-hit' : 'an-b-miss'}" title="${title}">${label}: ${won === null ? 'not known' : won ? 'hit' : 'miss'}</span>`;
        return `<p class="ai-exotics">
            ${mark(x.quinella, 'Quinella', 'Picks 1 and 2 first and second, in any order')}
            ${mark(x.trifecta, 'Trifecta', 'Picks 1, 2 and 3 first, second and third in that order')}
            ${mark(x.trifectaBox, 'Boxed trifecta', 'Picks 1, 2 and 3 in the first three places, in any order')}</p>`;
    }

    // Race and winner profiles (RaceProfiler facts, the AI's one-liners, and how past winners of races like it compare)
    const TRAIT_LABEL = {
        favourite: 'Favourite', market_top3: 'Top 3 in market', outsider: 'Outsider $15+', firmed: 'Firmed', drifted: 'Drifted',
        inside: 'Inside barrier', wide: 'Wide barrier', led: 'Leader', on_pace: 'On pace', back: 'Behind midfield',
        last_start_win: 'Won last start', last_start_place: 'Placed last start', in_form: '2+ wins in last 5',
        first_up: 'First start / no form', top_earner: 'Top-3 prize money', fastest: 'Fastest best time',
        ai_top: 'AI rated it 1st', ai_tipped: 'Tipped by the AI',
    };
    function profilesHtml(rv) {
        const p = rv.profile;
        if (!p?.race && !rv.winner_profile && !rv.race_profile) return '';
        const w = p?.winner || {};
        const r = p?.race || {};
        const cmp = rv.profile_compare;
        const ord = n => n ? ({ 1: '1st', 2: '2nd', 3: '3rd' }[n] || `${n}th`) : '';
        const money = v => v == null ? '' : `$${Number(v).toFixed(2).replace(/\.00$/, '')}`;
        const facts = items => { const f = items.filter(Boolean); return f.length ? `<ul class="fg-profile-facts">${f.map(x => `<li>${x}</li>`).join('')}</ul>` : ''; };
        const share = t => cmp?.races ? Math.round(((cmp.traits?.[t] || 0) * 100) / cmp.races) : null;

        const winnerFacts = facts([
            w.barrier ? `Barrier ${esc(w.barrier)}${w.barrier_place ? ` (${esc(w.barrier_place)})` : ''}` : '',
            w.odds ? `${money(w.odds)}${w.market_rank ? `, ${w.market_rank === 1 ? 'favourite' : `${ord(w.market_rank)} in the market`}` : ''}${w.price_move ? `, ${esc(w.price_move)}` : ''}` : '',
            w.run_style ? `Run style: ${esc(w.run_style)}` : '',
            w.last_start ? `Last start ${w.last_start >= 10 ? '10th+' : ord(w.last_start)}, ${esc(w.wins_last5 ?? 0)} win${w.wins_last5 === 1 ? '' : 's'} in last 5` : (w.form === '' || w.form == null ? 'No recent form' : ''),
            [w.age ? `${esc(w.age)}yo` : '', esc(w.sex || ''), w.weight_kg ? `${esc(w.weight_kg)}kg` : ''].filter(Boolean).join(' '),
            w.prize_rank ? `${ord(w.prize_rank)} for prize money` : '',
            w.best_time_rank ? `${ord(w.best_time_rank)} best time (${esc(w.best_time)}s)` : '',
            w.ai_rank ? `AI rated it ${ord(w.ai_rank)}${w.tipped_as ? `, tipped as ${esc(w.tipped_as)}` : ', not tipped'}` : '',
        ]);
        // The list above has the facts: the chips only say how common each is among past winners
        const traits = (cmp?.races ? w.traits || [] : []).map(t => {
            const s = share(t);
            const e = cmp?.edges?.[t];
            const lift = e && e.lift != null ? ` · ${e.lift}x chance` : '';
            return `<span class="fg-trait" title="${s == null ? '' : `${s}% of winners of ${cmp.races} past races like this had it${e ? ` (${e.wins} winners vs ${e.expected} by chance)` : ''}`}">${esc(TRAIT_LABEL[t] || t)}${s == null ? '' : ` <small>${s}%${esc(lift)}</small>`}</span>`;
        }).join('');

        const sm = r.speed_map ? Object.entries(r.speed_map).map(([k, v]) => `${v} ${esc(k.toLowerCase())}`).join(', ') : '';
        const raceFacts = facts([
            r.distance_m ? `${esc(r.distance_m)}m${r.distance_band ? ` · ${esc(r.distance_band.replace(/ \(.*\)/, ''))}` : ''}` : '',
            r.track ? `Track: ${esc(r.track)}` : '',
            r.start ? `Start: ${esc(r.start)}` : '',
            r.class ? `Class: ${esc(r.class)}` : '',
            r.field_size ? `${esc(r.field_size)} starters, ${esc(r.under_10 ?? 0)} under $10` : '',
            r.market ? `Market: ${esc(r.market)}${r.favourite_odds ? ` (${money(r.favourite_odds)})` : ''}${r.favourite_finished ? `, favourite finished ${ord(r.favourite_finished)}` : ', favourite unplaced'}` : '',
            r.pace ? `Pace: ${esc(r.pace)}${sm ? ` (${sm})` : ''}` : '',
            r.winner_odds ? `Won at ${money(r.winner_odds)}${r.margin ? ` by ${esc(r.margin)}` : ''}` : '',
        ]);

        const marketCmp = cmp?.market ? Object.entries(cmp.market).map(([k, v]) => `${esc(k)} ${Math.round(v * 100 / cmp.races)}%`).join(', ') : '';

        return `
            <div class="fg-profiles">
                <div class="fg-profile">
                    <h4>Winner profile${w.number ? ` · #${esc(w.number)} ${esc(w.name || '')}` : ''}</h4>
                    ${w.type_label ? `<p class="fg-wtype">Winning type: <b>${esc(w.type_label)}</b>${(() => {
                        const t = cmp?.types?.find(x => x.key === w.type);
                        return cmp?.races ? ` <span class="muted-cell">· won ${t ? t.wins : 0} of ${esc(cmp.races)} past races like this</span>` : '';
                    })()}</p>` : ''}
                    ${rv.winner_profile ? `<p>${esc(rv.winner_profile)}</p>` : ''}
                    ${winnerFacts}
                    ${traits ? `<p class="fg-label fg-traits-label">Share of past winners with the same trait</p><div class="fg-traits">${traits}</div>` : ''}
                </div>
                <div class="fg-profile">
                    <h4>Race profile</h4>
                    ${rv.race_profile ? `<p>${esc(rv.race_profile)}</p>` : ''}
                    ${raceFacts}
                </div>
                ${cmp?.types?.length ? `<p class="fg-profile-cmp muted-cell">Most common winning types in those races: ${cmp.types.slice(0, 3).map(t => `${esc(t.label)} (${t.wins})`).join(', ')}.</p>` : ''}
                ${cmp?.races ? `<p class="fg-profile-cmp muted-cell">Compared with ${esc(cmp.races)} past reviewed races like this (${esc(cmp.label)}): the % on each trait is how many of their winners shared it.${marketCmp ? ` Winners in the market: ${marketCmp}.` : ''}</p>`
                    : (p ? '<p class="fg-profile-cmp muted-cell">Too few past reviewed races like this one to compare yet.</p>' : '')}
            </div>`;
    }

    async function runReview(btn, box, r, analysis) {
        const slot = box.querySelector('.ai-review-slot');
        Puntino.busy(btn, true);
        try {
            const data = await postJson(REVIEW_URL, { source: SOURCE, race: r.id });
            if (!document.body.contains(slot)) return;
            slot.innerHTML = reviewHtml(data.review, analysis);
            slot.querySelector('[data-ai-review]')?.addEventListener('click', e => runReview(e.currentTarget, box, r, analysis));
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

    // --- Floating buttons: to the review (only when the race has run and its saved analysis is shown) and to the top ---
    const toReview = document.getElementById('toReview');
    const toTop    = document.getElementById('toTop');
    const glide    = () => (matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth');
    const reviewSlotEl = () => content.querySelector('.ai-review-slot');
    new MutationObserver(() => { toReview.hidden = !reviewSlotEl(); }).observe(content, { childList: true, subtree: true });
    toReview.addEventListener('click', () => {
        const slot = reviewSlotEl();
        slot?.scrollIntoView({ behavior: glide(), block: 'start' });
        slot?.querySelector('[data-ai-review]')?.focus({ preventScroll: true });
    });
    toTop.addEventListener('click', () => window.scrollTo({ top: 0, behavior: glide() }));
    new IntersectionObserver(([e]) => { toTop.hidden = e.isIntersecting; }).observe(root.querySelector('.fg-head'));

    // --- Events / init ---
    meetingSel.addEventListener('change', () => {
        loadToken++;
        const m = meetings[meetingSel.value];
        if (m) showFeedMeeting(m);
        else { content.innerHTML = '<p class="rc-empty">Select a meeting to view its form guide.</p>'; setUrl(); }
    });
    dateInput.addEventListener('change', () => loadMeetings());
    catSel.addEventListener('change', () => loadMeetings());
    reloadBtn.addEventListener('click', () => {
        const m = meetings[meetingSel.value];
        loadMeetings(m ? { meeting: m.key } : null);
    });

    (function init() {
        const q = new URLSearchParams(location.search);
        dateInput.value = /^\d{4}-\d{2}-\d{2}$/.test(q.get('date') || '') ? q.get('date') : todayStr();
        if (['T', 'H', 'G'].includes(q.get('category'))) catSel.value = q.get('category');
        syncControls();
        loadMeetings({ meeting: q.get('meeting'), race: q.get('race') });
    })();
})();
