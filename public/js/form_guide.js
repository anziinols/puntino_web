/**
 * The form guide of a race with its tickets (app/Views/formguide_viewer_index.php), opened from the dashboard or its Results tab with
 * ?date=&category=&meeting=&race= (a saved race comes without its meeting).
 * The race card, the odds and the tickets come together from tickets/race (app/Controllers/Tickets.php), which saves the tickets when
 * the odds are from the last two minutes. They are read again on their own: as the start nears, and after it until the result is in.
 * The other races of the meeting, and the other meetings of the day, come from racing/feed.
 * The chat about the race is drawn and loaded by chat.js, which asks here what is on the page.
 * How the tickets are drawn, and what is strong, is in race_tickets.js.
 */
(() => {
    const root = document.getElementById('formGuide');
    if (!root) return;

    const T = Puntino.tickets;
    const { esc, pct, MIN } = T;
    const { feedUrl: FEED_URL, raceUrl: RACE_URL } = root.dataset;
    const TYPE_LABEL = { T: 'Thoroughbred', G: 'Greyhound', H: 'Harness' };
    const ABANDONED  = /abandon|annul/i;
    const RESULT_FOR = 60 * MIN; // the result and its dividends are waited for this long after the start

    const $ = id => document.getElementById(id);
    const meetingBox = $('fgMeetings');
    const status     = $('fgStatus');
    const refresh    = $('fgRefresh');
    const copyAll    = $('fgCopy');

    const asked = new URLSearchParams(location.search);
    const date  = /^\d{4}-\d{2}-\d{2}$/.test(asked.get('date') || '') ? asked.get('date') : new Date().toLocaleDateString('en-CA'); // the meeting's own
    const type  = TYPE_LABEL[asked.get('category')] ? asked.get('category') : 'T';

    let meetings = [];   // of that day and type
    let meeting  = null; // the one shown
    let race     = null; // the one shown: { id, next: when it is read again, got: the last reply, at: how old its odds are, startMs }
    const opened = new Set(); // runners whose details are open, by number

    const ordinal = n => n + ({ 1: 'st', 2: 'nd', 3: 'rd' }[n % 100 > 10 && n % 100 < 14 ? 0 : n % 10] || 'th');
    const place   = m => [...new Set([m.state, m.country].filter(Boolean))].join(', ');
    const closed  = got => T.CLOSED.test(got.status);

    // --- The meetings of the day and their races ---
    async function loadMeetings() {
        try {
            const d  = await T.getJson(FEED_URL, { date, category: type });
            meetings = (d.meetings || []).sort((a, b) => a.country.localeCompare(b.country) || a.name.localeCompare(b.name));
        } catch (err) {
            console.warn('[Form guide]', err);
            meetingBox.innerHTML = '<option>Meetings not loaded</option>';
            if (!race) fill('fgRace', failed(err.message)); // a race that was asked for by its id does not need them
            return;
        }
        const id = meeting?.id ?? asked.get('meeting');
        meeting  = meetings.find(m => m.id === id) || meetings.find(m => m.races.some(r => r.id === race?.id)) || null;

        const option = m => `<option value="${esc(m.id)}"${m === meeting ? ' selected' : ''}>${esc(m.name)}${m.state && m.state !== m.country ? ` (${esc(m.state)})` : ''}</option>`;
        meetingBox.innerHTML = '<option value="">— Another meeting —</option>' + [...new Set(meetings.map(m => m.country))].map(country => `
            <optgroup label="${esc(country)}">${meetings.filter(m => m.country === country).map(option).join('')}</optgroup>`).join('');
        meetingBox.disabled = false;

        if (!race && meeting) open(nextRace(meeting)?.id);
        else if (!race) draw();
        else drawMeeting();
    }

    const isNext   = r => !T.CLOSED.test(r.status) && Date.parse(r.start) > Date.now() - T.LATE;
    const nextRace = m => m.races.find(isNext) || m.races[0];

    function drawMeeting() {
        const name = meeting?.name ?? race?.got?.race.meeting;
        $('fgDay').textContent = `· ${new Date(`${date}T00:00`).toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })} · ${TYPE_LABEL[type]}`;
        $('fgMeeting').innerHTML = name ? `${esc(name)}${meeting ? ` <span class="fg-place">${esc(place(meeting))}</span>` : ''}` : 'Form guide';
        const next = meeting?.races.find(isNext);
        fill('fgRaces', !meeting ? '' : `<span class="fg-label">Races</span>${meeting.races.map(r => {
            const cls = ['fg-race', r === next && 'next', !isNext(r) && 'past', r.id === race?.id && 'active'].filter(Boolean).join(' ');
            return `<button type="button" class="${cls}" data-race="${esc(r.id)}"${r.id === race?.id ? ' aria-current="true"' : ''} title="${esc([r.name, T.timeOf(r.start), r.distance && `${r.distance}m`].filter(Boolean).join(' · '))}">R${esc(r.number)}</button>`;
        }).join('')}`);
    }

    // --- The race ---
    function open(id) {
        if (!id) return; // a meeting without races
        race = { id, next: Infinity };
        opened.clear();
        const params = new URLSearchParams({ date, category: type, ...(meeting && { meeting: meeting.id }), race: id }); // so that the page can be reloaded, bookmarked or shared
        history.replaceState(history.state, '', `?${params}`);
        draw();
        read();
        Puntino.chat?.load(id);
    }

    async function read() {
        const r  = race;
        const at = Date.now();
        r.next = Infinity; // one at a time
        try {
            const got = await T.getJson(RACE_URL, { ...T.chosen(), id: r.id, date, form: 1 });
            r.got     = got;
            r.error   = '';
            r.at      = Date.parse(got.as_of) || at;
            r.startMs = Date.parse(got.start);
            const listed = meeting?.races.find(x => x.id === r.id);
            if (listed) listed.status = got.status; // so that the buttons above know it has run
            const done = got.kept?.settled !== false && (ABANDONED.test(got.status) || (got.race.dividends.length > 0 && !/interim/i.test(got.status)));
            r.next = done || at > r.startMs + RESULT_FOR ? Infinity : closed(got) ? at + MIN : at + T.wait(r.startMs - at);
        } catch (err) {
            console.warn('[Form guide]', err);
            r.error = err.message; // what it had stays, with the age of its odds
            r.next  = at + MIN / 2;
        }
        if (r === race) draw();
    }

    // Every second. A minimised window or background tab reads only what is still to be saved
    function tick() {
        T.times(root);
        const now = Date.now();
        if (!race || race.next > now) return;
        const toSave = race.got && !closed(race.got) && !race.got.saved && race.startMs - now <= T.READY;
        if (!document.hidden || toSave) read();
    }

    // --- Drawing: each part only when something in it changed ---
    const drawn = {};
    function fill(id, html) {
        if (drawn[id] === html) return false;
        drawn[id] = html;
        $(id).innerHTML = html;
        return true;
    }

    const failed = why => `<div class="flash flash-error rc-error">The form guide could not be loaded: ${esc(why)}</div>`;

    function draw() {
        drawMeeting();
        const got = race?.got;
        copyAll.disabled = !got;
        status.textContent = race?.error ? 'Not up to date' : got ? `Updated ${T.timeOf(race.at)}` : race ? 'Loading…' : '';
        if (!got) {
            fill('fgRace', !race ? '<p class="rc-empty">Choose a meeting to see its form guide.</p>' : race.error ? failed(race.error) : '<p class="rc-empty">Loading the form guide…</p>');
            ['fgResult', 'fgTickets', 'fgAi', 'fgRunners'].forEach(id => fill(id, ''));
            return;
        }
        document.title = `${got.race.meeting} ${got.race.title.split(' ')[0]} · Puntino`;
        fill('fgRace', head(got));
        fill('fgResult', result(got.race));
        const fresh = fill('fgTickets', tickets(got));
        fill('fgAi', aiPicks(got));
        const focused = document.activeElement?.closest('#fgRunners tr')?.dataset.number;
        if (fill('fgRunners', runners(got)) && focused) $('fgRunners').querySelector(`tr[data-number="${CSS.escape(focused)}"]`)?.focus({ preventScroll: true });

        // Whose numbers they are. Saved tickets come without the names that T.draw() has beside the first 3, our own 3, the roughies and the others
        const names = Object.fromEntries(got.race.runners.map(x => [x.number, x.name]));
        $('fgTickets').querySelectorAll('.tk-num').forEach(el => { el.title = names[el.textContent] ?? ''; });
        if (fresh && got.kept) $('fgTickets').querySelectorAll(':is(.tk-first3, .tk-own, .tk-roughies, .tk-outside) li > .tk-num').forEach(el => el.insertAdjacentHTML('afterend', `<span class="tk-who">${esc(el.title)}</span>`));
        T.localTimes($('fgTickets'));
        T.times(root);
    }

    const titleOf = r => r.title.replace(/^R(\d+) Race \1(?:\s*-\s*|$)/, 'R$1 ').trim(); // "R4 Race 4 - 1200" says it twice
    function factsOf({ race: r, status }) {
        const track = meeting?.track && !r.info.some(i => i.startsWith('Track:')) ? `Track: ${meeting.track}` : '';
        return [r.start && T.timeOf(r.start), r.distance && `${r.distance}m`, status, track, ...r.info].filter(Boolean);
    }

    function head(got) {
        const { race: r, status } = got;
        return `
            <div class="fg-race-title">
                <h2>${esc(titleOf(r))}</h2>
                ${T.CLOSED.test(status) || !r.start ? '' : `<span class="countdown tk-time" data-start="${Date.parse(r.start)}"></span>`}
            </div>
            <div class="fg-chips">${factsOf(got).map(c => `<span class="fg-chip">${esc(c)}</span>`).join('')}</div>`;
    }

    // Our tickets: of a race that is still open worked out from the odds of this moment; afterwards those that were saved for it, set
    // against the result (drawn by the server, as on the Results tab)
    function tickets(got) {
        const { tickets: t, late, kept } = got;
        if (kept) return kept.card;
        if (ABANDONED.test(got.status)) return '';
        const ready = T.isReady(t, late);
        const state = !t ? '<span class="badge badge-error">No ticket</span>'
            : closed(got) ? '<span class="badge rc-b-closed">Not saved</span> <span class="tk-info">from the last odds, so not counted anywhere</span>'
            : `<span class="badge ${ready ? 'badge-success' : 'rc-b-closed'}">${ready ? 'Ready' : late ? 'Not strong' : 'Early odds'}</span> <span class="tk-age" data-as-of="${race.at}"></span>${
                late ? ` <span class="tk-info">· ${got.saved ? 'saved' : 'not saved'}</span>` : ''}`;
        return `<section class="tk-race fg-tickets${ready && !closed(got) ? ' is-ready' : ''}">
                <header class="tk-head"><h2>Tickets</h2><span class="tk-state">${state}</span></header>
                ${t ? T.draw(t) : `<p class="tk-info">${esc(got.reason)}</p>`}
            </section>`;
    }

    // --- The AI's picks: its own top 3, dangers and roughies, given with its answers in the chat until the race is closed (chat.js, Chat controller) ---
    const ASK_AI = 'What are your own top 3 picks, dangers and roughies for this race, and why?';
    const numsOf = three => three.map(n => `<b class="tk-num">${esc(n)}</b>`).join('');

    // The last ones, and our first 3 to set them against. Null while it gave none
    function aiThree({ race: r, kept, tickets: t }) {
        const said = Puntino.chat?.messages().findLast(m => m.picks);
        if (!said) return null;
        const ours = (kept || t)?.runners.slice(0, 3).map(x => x.number) ?? [];
        const named = numbers => (numbers ?? []).map(n => r.runners.find(x => x.number === n) ?? { number: n, name: '' }); // null = from before it was asked for them
        return {
            ...said, ours, runners: named(said.picks), dangers: named(said.dangers), roughies: named(said.roughies),
            only: said.picks.filter(n => !ours.includes(n)), left: ours.filter(n => !said.picks.includes(n)),
        };
    }

    function aiPicks(got) {
        const ai = aiThree(got), ran = placedOf(got.race).length > 0;
        const asking = Puntino.chat?.waiting() === 'answer';
        const ask = closed(got) || !Puntino.chat?.canAsk ? ''
            : `<button type="button" class="btn-ghost" data-ask-ai${asking ? ' disabled' : ''}>${asking ? 'The AI is answering…' : ai ? 'Ask again' : 'Ask the AI for its picks'}</button>`;
        if (!ai && (!ask || Puntino.chat.waiting() === 'chat')) return '';

        const inThree = x => x.position && x.position <= 3;
        const came    = ai?.runners.filter(inThree).length;
        const mark    = x => (!ran ? '' : `<span class="tk-mark ${inThree(x) ? 'is-hit' : 'is-miss'}"><span aria-hidden="true">${inThree(x) ? '✓' : '✕'}</span><span class="sr-only">${inThree(x) ? 'Hit' : 'Miss'}</span></span>
            <span class="tk-place">${x.position ? ordinal(x.position) : x.scratched ? 'Scratched' : 'Unplaced'}</span>`);
        const part    = (name, list, under = '') => (!list.length ? '' : `<section class="tk-bet"><h3 class="an-label">${name}</h3>
                    <ul class="tk-lines">${list.map(x => `<li>${numsOf([x.number])}<span class="tk-who">${esc(x.name)}</span>${mark(x)}</li>`).join('')}</ul>${under}</section>`);
        return `<section class="tk-race fg-tickets fg-ai">
                <header class="tk-head"><h2>AI picks</h2><span class="tk-state">${!ai ? '' : ran ? `<span class="badge ${came === 3 ? 'badge-success' : came ? 'badge-user' : 'badge-error'}">${came} of 3 came in</span>` : ''}
                    ${ai ? `<span class="tk-info">${esc(ai.model)}, ${T.timeOf(ai.at)}</span>` : ''}</span>${ask}</header>
                ${ai ? `<div class="tk-bets">${part('Top 3', ai.runners, `
                    <p class="tk-sum">${!ai.ours.length ? '' : ai.only.length ? `The AI has ${numsOf(ai.only)} where our first 3 have ${numsOf(ai.left)}` : 'The same three as our first 3'}${ai.ours.length ? '. ' : ''}<a class="link" href="#chatDock">Why: see the chat</a></p>`)}${part('Dangers', ai.dangers)}${part('Roughies', ai.roughies)}</div>` : `<p class="tk-info">${race.asked && !asking ? 'The AI gave no picks. <a class="link" href="#chatDock">See the chat</a>' : 'The AI can give its own top 3, dangers and roughies for this race, to set against ours.'}</p>`}
            </section>`;
    }

    const safeImg = url => (/^https:\/\//i.test(url || '') ? url : '');
    const silk    = x => (safeImg(x.silk) ? `<img class="fg-silk" src="${esc(x.silk)}" alt="" loading="lazy">` : '');
    const ageOf   = x => [x.age && `${x.age}yo`, x.sex].filter(Boolean).join(' ');
    const price   = x => (!x.scratched && Number(x.odds) > 1 ? Number(x.odds).toFixed(2) : '');

    // Finishing order (first four) and dividends of a race that has run
    const placedOf = r => r.runners.filter(x => x.position).sort((a, b) => a.position - b.position).slice(0, 4);
    function result(r) {
        const placed = placedOf(r);
        if (!placed.length) return '';
        return `
            <div class="fg-result">
                <h3 class="fg-result-title">Result</h3>
                <ol class="fg-podium">${placed.map(x => `
                    <li class="fg-placed fg-placed-${x.position <= 3 ? x.position : 'n'}">
                        <span class="fg-pos">${ordinal(x.position)}</span>${silk(x)}
                        <span class="fg-placed-name"><b>${esc(x.number)}.</b> ${esc(x.name)}</span>
                        <span class="fg-placed-note">${esc([x.note, price(x)].filter(Boolean).join(' · '))}</span>
                    </li>`).join('')}</ol>
                ${r.dividends.length ? `<details class="fg-dividends">
                    <summary>Dividends (${r.dividends.length})</summary>
                    <div class="table-wrap"><table class="table">
                        <thead><tr><th>Bet</th><th class="num">Runners</th><th class="num">Pays</th></tr></thead>
                        <tbody>${r.dividends.map(d => `<tr><td>${esc(d.label)}</td><td class="num fg-form">${esc(d.runners)}</td><td class="num fg-odds">${esc(d.amount)}</td></tr>`).join('')}</tbody>
                    </table></div>
                </details>` : ''}
            </div>`;
    }

    // The runner's name, with the caret glued to its last word so that it never stands on a line of its own
    function nameOf(x, caret) {
        const name = esc(x.name), cut = name.lastIndexOf(' ') + 1;
        return caret ? `${name.slice(0, cut)}<span class="nowrap">${name.slice(cut)}&nbsp;<span class="fg-caret">▸</span></span>` : name;
    }

    // A runner's form as a line, e.g. "x4230f1": a point for every run, the last one on the right, above the place it finished in.
    // 5 is the middle: a worse place is above it and red (0 = tenth or worse, drawn as 10), a better one below it and green. The line
    // runs on past a break (x) and stops at a run without a place (any other letter, such as "f" = fell)
    const RUN = 10, PLOT = 40, EDGE = 4, MIDDLE = EDGE + PLOT / 2; // the width of a run, the height of the plot and the room around it
    const INK = `<svg class="fg-ink" aria-hidden="true"><linearGradient id="fgInk" gradientUnits="userSpaceOnUse" x1="0" x2="0" y1="${MIDDLE - 1.2}" y2="${MIDDLE + 1.2}">
        <stop class="is-worse"/><stop class="is-middle"/><stop class="is-middle" offset="1"/><stop class="is-better" offset="1"/></linearGradient></svg>`; // the colours of every line on the page
    function formChart(form) {
        if (!form) return '—';
        const width = RUN * Math.max(10, form.length); // the last runs of all runners stand in one line
        const marks = [...form].map((mark, i) => ({
            mark, x: width - RUN * (form.length - i - 0.5), y: EDGE + PLOT * (1 - (Number(mark) || 10) / 10),
            place: /\d/.test(mark) ? Number(mark) || 10 : null, rest: /x/i.test(mark),
        }));
        const lines = [[]];
        marks.forEach(m => { if (m.place) lines.at(-1).push(m); else if (!m.rest) lines.push([]); });
        const path  = line => line.map(m => `${m.x},${m.y}`).join('L');
        const drawing = lines.filter(line => line.length > 1).map(line => `
            <path class="fg-area" fill="url(#fgInk)" d="M${line[0].x},${MIDDLE}L${path(line)}L${line.at(-1).x},${MIDDLE}Z"/><path class="fg-line" stroke="url(#fgInk)" d="M${path(line)}"/>`).join('');
        const runs  = marks.filter(m => !m.rest);
        const said  = m => (m.rest ? 'A break from racing' : `${m === runs.at(-1) ? 'Last run' : `${ordinal(runs.length - runs.indexOf(m))} last run`}: ${
            m.place === 10 ? '10th or worse' : m.place ? ordinal(m.place) : `no place (${m.mark.toUpperCase()})`}`);
        // As text too, for screen readers and for the chat, which reads the page without its pictures
        return `<span class="sr-only">${esc(form)}</span><svg class="fg-chart" viewBox="0 0 ${width} ${PLOT + 18}" width="${width}" height="${PLOT + 18}" aria-hidden="true">
                <path class="fg-middle" d="M0,${MIDDLE}H${width}"/>${marks.filter(m => m.rest).map(m => `<path class="fg-rest" d="M${m.x},${EDGE}V${EDGE + PLOT}"/>`).join('')}${drawing}
                ${marks.filter(m => m.place).map(m => `<circle class="${m.place > 5 ? 'is-worse' : m.place < 5 ? 'is-better' : 'is-middle'}" cx="${m.x}" cy="${m.y}" r="${m === runs.at(-1) ? 3.5 : 2.2}"/>`).join('')}
                ${marks.map(m => `<text x="${m.x}" y="${PLOT + 15}">${esc(m.mark)}</text><rect x="${m.x - RUN / 2}" width="${RUN}" height="${PLOT + 18}"><title>${esc(said(m))}</title></rect>`).join('')}
            </svg>`;
    }

    // The runners as they are listed, by number or in finishing order once the race has run, with their chances and our picks by number
    function field({ race: r, kept, tickets: t }) {
        const ours   = kept || t; // the chances and picks that were saved, not what the last odds would have said
        const chance = Object.fromEntries((ours?.runners || []).map(x => [x.number, x]));
        const picks  = {};
        ours?.runners.slice(0, 3).forEach(x => { picks[x.number] = 'First 3'; });
        ours?.bankers.forEach(x => { picks[x.number] = 'Banker'; });
        ours?.roughies.forEach(x => { picks[x.number] = 'Roughie'; });
        const said = Puntino.chat?.messages().findLast(m => m.picks);
        const ai   = {}; // and the AI's
        said?.picks.forEach(n => { ai[n] = ['AI', "One of the AI's top 3"]; });
        said?.dangers?.forEach(n => { ai[n] = ['AI danger', 'The AI: could beat its top 3']; });
        said?.roughies?.forEach(n => { ai[n] = ['AI roughie', 'The AI: long odds, but with a real chance of a place']; });

        const byWhat = ours?.runners.some(x => x.said !== undefined) // UK greyhounds
            ? 'Win = its chance to win, by the odds. First 3 = to finish in the first three, by the odds and how it ran before.'
            : 'Win and First 3 = its chance, by the odds alone, to win and to finish in the first three.';

        const ran  = r.runners.some(x => x.position);
        const list = ran ? [...r.runners].sort((a, b) => (a.position || 999) - (b.position || 999) || a.number - b.number) : r.runners;
        return { list, ran, ours, chance, picks, ai, byWhat };
    }

    // Every runner with its form, its chances and our picks
    function runners(got) {
        const r = got.race;
        const { list, ran, ours, chance, picks, ai, byWhat } = field(got);
        // Greyhounds: the number is the box, so one column has both, unless a reserve runs from another box
        const boxes  = r.discipline === 'G' && list.every(x => !x.barrier || String(x.barrier) === String(x.number));
        const hasBar = !boxes && list.some(x => x.barrier);
        const barTh  = r.discipline === 'G' ? 'Box' : 'Bar<span class="fg-long">rier</span>'; // short where there is little room
        // Harness: the second row counts from 1 again, "Sr1" (RacingFeeds::ladbrokesRace())
        const bar    = x => (x.scratched || !x.barrier ? '—' : `${esc(x.barrier)}${/^Sr/.test(x.barrier_position) ? '<small>2nd row</small>' : ''}`);
        // The columns that phones leave out: heading, class, what is in it, and whether any runner has something there
        const wide = [
            ['Form', 'fg-c-form', x => formChart(x.form), true],
            ['Jockey', 'fg-who', x => esc(x.jockey), list.some(x => x.jockey)],
            ['Trainer', 'fg-who', x => esc(x.trainer), list.some(x => x.trainer)],
            ['Wt', 'num', x => esc(x.weight), list.some(x => x.weight)],
        ].filter(([, , , any]) => any);
        const cols = wide.length + 4 + (hasBar ? 1 : 0) + (ran ? 1 : 0) + (ours ? 2 : 0);
        // The odds have a column of their own: "Price moves: opened $4.8, now $6 (drifted)" keeps only the rest
        const detail = (line, x) => {
            const p = /^Price moves: opened (\$[\d.]+), now \$([\d.]+)(.*)$/.exec(line);
            return p && Math.abs(Number(p[2]) - Number(x.odds)) < 0.005 ? `Price moves: opened ${p[1]}${p[3]}` : line;
        };

        const rows = list.map(x => {
            const pick = picks[x.number], c = chance[x.number];
            const more = [x.comment && `<p class="fg-comment-runner">${esc(x.comment)}</p>`,
                x.details.length && `<ul class="fg-details">${x.details.map(line => `<li>${esc(detail(line, x))}</li>`).join('')}</ul>`].filter(Boolean).join('');
            const open = more && opened.has(String(x.number));
            // Phones hide most columns and show them here, under the name
            const small = (label, value) => (value ? `<span><i>${label}</i> ${esc(value)}</span>` : '');
            const meta  = [
                `${small('Win', c && `${(100 * c.chance).toFixed(1)}%`)}${small('First 3', c && pct(c.first3))}`,
                small('Wt', x.weight),
                `${small('J', x.jockey)}${small('T', x.trainer)}`,
                x.form && formChart(x.form),
            ].filter(Boolean).map(line => `<div>${line}</div>`).join('');
            return `<tr class="fg-runner${x.scratched ? ' scratched' : ''}${more ? ' has-detail' : ''}${open ? ' open' : ''}${x.position <= 3 && x.position ? ` fg-top-${x.position}` : ''}" data-number="${esc(x.number)}"${more ? ` tabindex="0" aria-expanded="${open}"` : ''}>
                    ${ran ? `<td class="num fg-fin">${x.position ? ordinal(x.position) : x.scratched ? 'Scr' : '—'}</td>` : ''}
                    <td class="fg-c-num${pick === 'First 3' || pick === 'Banker' ? ' is-gold' : ''}"><b class="tk-num">${esc(x.number)}</b></td>
                    <td class="fg-c-silk">${silk(x)}</td>
                    <td class="fg-c-runner"><span class="fg-horse">${nameOf(x, more)}</span>${pick ? ` <span class="badge ${pick === 'Roughie' ? 'badge-user' : 'badge-pending'}">${pick}</span>` : ''}${ai[x.number] ? ` <span class="badge badge-ai" title="${esc(ai[x.number][1])}">${ai[x.number][0]}</span>` : ''}
                        <div class="fg-sub">${esc(ageOf(x))}</div><div class="fg-meta-sm">${meta}</div></td>
                    ${hasBar ? `<td class="num fg-bar">${bar(x)}</td>` : ''}${wide.map(([, cls, value]) => `<td class="${cls} fg-hide-m">${value(x)}</td>`).join('')}
                    <td class="num fg-odds">${price(x) || '—'}</td>
                    ${ours ? `<td class="num fg-hide-m">${c ? `${(100 * c.chance).toFixed(1)}%` : '—'}</td><td class="num fg-hide-m fg-first3">${c ? pct(c.first3) : '—'}</td>` : ''}
                </tr>${more ? `<tr class="fg-detail"${open ? '' : ' hidden'}><td colspan="${cols}">${more}</td></tr>` : ''}`;
        }).join('');

        return `
            ${r.comment ? `<div class="fg-comment">${esc(r.comment)}</div>` : ''}
            <p class="fg-hint">${ran ? 'Runners in finishing order. ' : ''}Select a runner for details.${ours ? ` ${byWhat}` : ''}</p>
            ${list.some(x => x.form) ? `${INK}<p class="fg-hint">Form: the last run is on the right, and under each run is its place (0 = 10th or worse, x = a break).&emsp;<span class="fg-key is-worse">Above the line: worse than 5th</span> <span class="fg-key is-better">Below the line: better than 5th</span></p>` : ''}
            <div class="table-wrap fg-wrap"><table class="table fg-runners">
                <thead><tr>${ran ? '<th class="num">Fin</th>' : ''}<th${boxes ? ' title="Runner number and box">Box' : '>#'}</th><th class="fg-c-silk"><span class="sr-only">Silk</span></th><th>Runner</th>
                    ${hasBar ? `<th class="num">${barTh}</th>` : ''}${wide.map(([name, cls]) => `<th class="${cls === 'fg-who' ? '' : `${cls} `}fg-hide-m">${name}</th>`).join('')}<th class="num">Odds</th>${ours ? '<th class="num fg-hide-m">Win</th><th class="num fg-hide-m">First 3</th>' : ''}</tr></thead>
                <tbody>${rows || `<tr><td colspan="${cols}" class="muted-cell">No runners</td></tr>`}</tbody>
            </table></div>`;
    }

    // --- Everything about the race as text, for Copy all ---
    // A piece of the tickets as they are drawn. What stands apart there is set apart here, and runner numbers side by side become "3-5-7"
    function plain(el) {
        const copy = el.cloneNode(true);
        copy.querySelectorAll('br').forEach(br => br.replaceWith('. '));
        copy.querySelectorAll('*').forEach(x => x.before(x.matches('.badge, .tk-age, .tk-why, .tk-state .tk-info') ? ' · ' : x.matches('.tk-num') && x.previousSibling?.classList?.contains('tk-num') ? '-' : ' '));
        return copy.textContent.replace(/\s+/g, ' ').replace(/ (?=[.,])/g, '').replace(/· (?=·)/g, '').trim();
    }

    // Also what is folded in or left out on a small screen: every runner's details, and the dividends
    function asText(got) {
        const r = got.race;
        const { list, ran, ours, chance, picks, byWhat } = field(got);
        const join   = parts => parts.filter(Boolean).join(' · ');
        const placed = placedOf(r);
        const ai     = aiThree(got);

        const runner = x => {
            const c = chance[x.number];
            return [
                `${ran ? `${x.position ? ordinal(x.position) : x.scratched ? 'Scratched' : 'Unplaced'} · ` : ''}${x.number}. ${x.name}${picks[x.number] ? ` (${picks[x.number]})` : ''}${x.scratched && !ran ? ' (scratched)' : ''}`,
                join([price(x) && `Odds ${price(x)}`, c && `Win ${(100 * c.chance).toFixed(1)}%`, c && `First 3 ${pct(c.first3)}`, !x.scratched && x.barrier && `${r.discipline === 'G' ? 'Box' : 'Barrier'} ${x.barrier}${/^Sr/.test(x.barrier_position) ? ' (2nd row)' : ''}`,
                    x.form && `Form ${x.form}`, x.jockey && `Jockey ${x.jockey}`, x.trainer && `Trainer ${x.trainer}`, x.weight && `Weight ${x.weight}`, ageOf(x)]),
                x.comment,
                ...x.details.map(line => `- ${line}`),
            ].filter(Boolean).join('\n');
        };

        return [
            [plain($('fgMeeting')), $('fgDay').textContent.replace(/^· /, ''), titleOf(r), join(factsOf(got)), status.textContent].join('\n'),
            placed.length && ['RESULT', ...placed.map(x => join([`${ordinal(x.position)} ${x.number}. ${x.name}`, x.note, price(x)]))].join('\n'),
            r.dividends.length && ['DIVIDENDS', ...r.dividends.map(d => `${d.label}: ${d.runners} pays ${d.amount}`)].join('\n'),
            [...$('fgTickets').querySelectorAll('.tk-head, h3, li, p')].map(el => (el.matches('.tk-head') ? plain(el).replace(/^Tickets/, 'TICKETS') : `${el.matches('h3') ? '\n' : el.matches('li') ? '- ' : ''}${plain(el)}`)).join('\n'),
            ai && ['AI PICKS (the AI\'s own, from the chat, best first; not our tickets)', ...[['Top 3', ai.runners], ['Dangers', ai.dangers], ['Roughies', ai.roughies]].filter(([, list]) => list.length).map(([name, list]) => `${name}: ${list.map(x => `${x.number}. ${x.name}`).join(', ')}`), `Given at ${T.timeOf(ai.at)} by ${ai.model}`].join('\n'),
            r.comment && `ABOUT THE RACE\n${r.comment}`,
            [`RUNNERS${ran ? ', in finishing order' : ''}`, ours && byWhat, list.some(x => x.form) && 'Form = its last places, the last run on the right (0 = 10th or worse, x = a break).'].filter(Boolean).join('\n'),
            ...list.map(runner),
        ].filter(Boolean).join('\n\n');
    }

    // For the chat (chat.js, which is loaded after this): which race it is about, and the page as text, with how to read it at the end
    Puntino.formGuide = {
        raceId: () => race?.id,
        chatChanged: () => { if (race?.got) draw(); }, // it may have new picks
        text: () => (race?.got ? [asText(race.got), ...[$('tkChoices').querySelector('summary'), ...root.querySelectorAll('.rc-raw')].map(plain)].join('\n\n') : ''),
    };
    const chatText = () => {
        const messages = Puntino.chat?.messages() ?? [];
        return messages.length ? `\n\nCHAT\n${messages.map(m => `${m.role === 'user' ? 'Question' : 'Answer'}: ${m.content}`).join('\n\n')}` : '';
    };

    // --- Events ---
    function toggle(tr) {
        const more = tr.nextElementSibling, number = tr.dataset.number;
        opened.has(number) ? opened.delete(number) : opened.add(number);
        const open = opened.has(number);
        more.hidden = !open;
        tr.classList.toggle('open', open);
        tr.setAttribute('aria-expanded', String(open));
        delete drawn.fgRunners; // no longer as it was drawn
    }
    $('fgRunners').addEventListener('click', e => { const tr = e.target.closest('tr.has-detail'); if (tr) toggle(tr); });
    $('fgRunners').addEventListener('keydown', e => {
        const tr = e.target.closest('tr.has-detail');
        if (!tr || !['Enter', ' '].includes(e.key)) return;
        e.preventDefault();
        toggle(tr);
    });
    $('fgAi').addEventListener('click', e => {
        if (!e.target.closest('[data-ask-ai]')) return;
        race.asked = true;
        Puntino.chat.ask(ASK_AI);
    });
    $('fgRaces').addEventListener('click', e => {
        const id = e.target.closest('[data-race]')?.dataset.race;
        if (!id) return;
        open(id);
        $('fgRaces').querySelector('.active')?.focus(); // the buttons were drawn again
    });
    meetingBox.addEventListener('change', () => {
        const other = meetings.find(m => m.id === meetingBox.value);
        if (!other) return;
        meeting = other;
        open(nextRace(other)?.id);
    });
    refresh.addEventListener('click', async () => {
        Puntino.busy(refresh, true);
        try { await Promise.all([race && read(), loadMeetings(), race && Puntino.chat?.load(race.id)]); } finally { Puntino.busy(refresh, false); }
    });
    let copied; // the timer that gives the button its own text back
    copyAll.addEventListener('click', async () => {
        try {
            await Puntino.copy(asText(race.got) + chatText());
            copyAll.textContent = 'Copied ✓';
        } catch (err) {
            console.error('[Form guide]', err);
            copyAll.textContent = 'Not copied';
        }
        clearTimeout(copied);
        copied = setTimeout(() => { copyAll.textContent = 'Copy all'; }, 1800);
    });
    T.onChoice(() => {
        if (race?.got?.kept) read(); // drawn by the server
        draw();
    });

    const toTop = $('toTop');
    const glide = () => (matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth');
    toTop.addEventListener('click', () => window.scrollTo({ top: 0, behavior: glide() }));
    new IntersectionObserver(([e]) => { toTop.hidden = e.isIntersecting; }).observe(root.querySelector('.fg-head'));

    if (asked.get('race')) open(asked.get('race'));
    loadMeetings();
    T.everySecond(root, tick);
})();
