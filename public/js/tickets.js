/**
 * The Tickets page (the dashboard): the races of the next hour with their quinella and trifecta chances and tickets, and their
 * bankers; and under the Results tab the saved races with their results (tickets/saved).
 * The race list comes from racing/feed, each race's tickets from tickets/race (app/Controllers/Tickets.php), which works
 * them out from the odds of that moment and saves them when the odds are from the last two minutes. Races are read again as
 * their start nears, on their own. A minimised window or background tab reads only what is still to be saved.
 * The notifications have their own script (ticket_alerts.js).
 */
(() => {
    const root = document.getElementById('tickets');
    if (!root) return;

    const { feedUrl: FEED_URL, raceUrl: RACE_URL, savedUrl: SAVED_URL, settleUrl: SETTLE_URL } = root.dataset; // no settle URL: tickets cannot be saved
    const TYPE_LABEL = { T: 'Thoroughbred', G: 'Greyhound', H: 'Harness' };
    const CLOSED     = /closed|interim|final|resulted|abandon|annul/i;
    const NO_TYPES   = 'Nothing to show. Tick Thoroughbred, Greyhound or Harness above.';

    const MIN        = 60000;
    const AHEAD      = 60 * MIN; // listed: races starting within the hour
    const LATE       = 8 * MIN;  // most start a little late: listed this long after their time, unless the feed closes them first
    const READY      = 2 * MIN;  // odds from this close to the start are as good as the final ones
    const LIST_EVERY = 3 * MIN;

    const list      = document.getElementById('tkRaces');
    const status    = document.getElementById('tkStatus');
    const errorBox  = document.getElementById('tkErrors');
    const quinellaInput = document.getElementById('tkQuinella');
    const trifectaInput = document.getElementById('tkTrifecta');
    const barInput    = document.getElementById('tkBar');
    const first3Input = document.getElementById('tkFirst3');
    const choices     = { quinella: quinellaInput, trifecta: trifectaInput, bar: barInput, first3: first3Input }; // by their names on the server
    const viewTabs  = document.getElementById('tkViews');
    const barTabs   = ['strong', 'first3'].map(name => viewTabs.querySelector(`[data-view="${name}"]`)); // there only with a bar
    const typeBoxes = [...document.querySelectorAll('#tkTypes input')];
    const results   = document.getElementById('tkResults'); // the Results tab: its choices, and in savedList its races
    const savedList = document.getElementById('tkSaved');

    const races  = new Map(); // id => { id, type, name, title, date, startMs, el, next, asOf, field, tickets, reason, late, saved, seen, failed }
    const closed = new Set(); // ids the feed has closed: the race list can be a minute behind and still have them
    let view = 'strong';
    let listAt = 0;           // when the race list was last asked for
    let loaded = false;
    let checking = false;
    let savedPage = 1;        // of the Results tab
    let savedHtml = '';       // what it shows
    let savedAsked = 0;       // counts the requests for it: only the reply to the last one is shown

    // Restore the choices (per browser)
    try {
        const saved = JSON.parse(localStorage.getItem('puntino_tickets') || 'null');
        if (Array.isArray(saved?.types)) typeBoxes.forEach(b => { b.checked = saved.types.includes(b.value); });
        Object.entries(choices).forEach(([name, input]) => {
            if ([...input.options].some(o => o.value === saved?.[name])) input.value = saved[name];
        });
    } catch {}
    linkAnalysis();

    // What is chosen now, by name
    function chosen() {
        return Object.fromEntries(Object.entries(choices).map(([name, input]) => [name, input.value]));
    }

    function saveChoices() {
        try { localStorage.setItem('puntino_tickets', JSON.stringify({ types: typeBoxes.filter(b => b.checked).map(b => b.value), ...chosen() })); } catch {}
        linkAnalysis();
    }

    // The analysis page opens with the tickets chosen here, and with all races: the bars are chosen there
    function linkAnalysis() {
        const { quinella, trifecta } = chosen();
        root.querySelectorAll('[data-analysis]').forEach(a => { a.href = `${a.dataset.analysis}?${new URLSearchParams({ quinella, trifecta })}`; });
    }

    // --- Helpers ---
    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    // Rounded down, so a chance just under a mark never shows the mark itself
    const percent = chance => Math.floor(100 * chance + 1e-9);
    const pct     = chance => `${percent(chance)}%`;
    const nums = numbers => numbers.map(n => `<b class="tk-num">${esc(n)}</b>`).join('');

    async function getJson(url, params) {
        const res = await fetch(`${url}?${new URLSearchParams(params)}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        let data;
        try {
            data = await res.json();
        } catch {
            throw new Error('the server did not answer as expected. Your session may have expired: reload the page and sign in again.');
        }
        if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
        return data;
    }

    // --- The races of the next hour ---
    async function loadList() {
        listAt = Date.now();
        const types   = Object.keys(TYPE_LABEL);
        const replies = await Promise.allSettled(types.map(t => getJson(FEED_URL, { hours: 1, category: t })));
        const now     = Date.now();
        const errors  = [];

        replies.forEach((reply, i) => {
            const type = types[i];
            if (reply.status === 'rejected') { // keep what is listed; asked again at the next round
                errors.push(`${TYPE_LABEL[type]} races could not be loaded: ${reply.reason.message}`);
                return;
            }
            const listed = new Set();
            (reply.value.meetings || []).forEach(m => (m.races || []).forEach(x => {
                const startMs = Date.parse(x.start);
                if (!x.id || closed.has(x.id) || CLOSED.test(x.status) || !(startMs > now - LATE && startMs <= now + AHEAD)) return;
                listed.add(x.id);
                const r = races.get(x.id) || { id: x.id, type, el: document.createElement('article'), next: 0, tickets: null };
                r.startMs = startMs;
                r.name    = `${m.name} R${x.number}`;
                r.title   = x.name || '';
                r.date    = m.date || '';
                races.set(x.id, r);
                paint(r);
            }));
            races.forEach((r, id) => { if (r.type === type && !listed.has(id)) races.delete(id); });
        });

        loaded = true;
        errorBox.textContent = errors.join('\n');
        errorBox.hidden = !errors.length;
        render();
        settle().then(() => { if (view === 'results' && !savedList.hasAttribute('aria-busy')) loadSaved(true); }); // the background check can have found results too
    }

    // With every list: look for the results of a few saved tickets whose races should have run
    async function settle() {
        if (!SETTLE_URL) return;
        try {
            const res = await fetch(SETTLE_URL, { method: 'POST', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...Puntino.csrfHeaders() } });
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
        } catch (err) {
            console.warn('[Tickets] results not checked', err); // tried again with the next list
        }
    }

    // --- One race's odds and tickets ---
    // When to read a race again, from the time left. The server keeps a reply for a minute, so the last read before the
    // two-minute mark is well ahead of it: the one at the mark then gets fresh odds
    function wait(left) {
        if (left <= READY) return 20000;
        const step = left > 15 * MIN ? 5 * MIN : 2 * MIN;
        return left - step < 3.5 * MIN ? left - READY : step;
    }

    async function read(r) {
        const at = Date.now();
        try {
            const d = await getJson(RACE_URL, { ...chosen(), id: r.id, date: r.date });
            if (CLOSED.test(d.status)) {
                closed.add(r.id);
                races.delete(r.id);
            }
            r.startMs = Date.parse(d.start) || r.startMs;
            r.asOf    = Date.parse(d.as_of) || at;
            r.field   = d.field;
            r.tickets = d.tickets;
            r.reason  = d.reason;
            r.late    = d.late; // odds from the last two minutes
            r.saved   = d.saved;
            r.failed  = false;
        } catch (err) {
            console.warn('[Tickets]', err);
            r.failed = true; // the tickets it had stay, with the age of their odds
        }
        r.seen = true;
        r.next = at + Math.min(wait(r.startMs - at), r.failed ? MIN / 2 : Infinity);
        paint(r);
        render();
    }

    async function check() {
        const now = Date.now();
        const due = checking ? [] : shown().filter(r => r.next <= now && (!document.hidden || (r.startMs - now <= READY && !r.saved))); // soonest start first
        if (!due.length) return;
        checking = true;
        const worker = async () => { for (let r; (r = due.shift());) await read(r); };
        try { await Promise.all([worker(), worker(), worker(), worker()]); } finally { checking = false; }
    }

    // --- Render ---
    // A ticket is strong when its own chance reaches the bar, as in TicketStats::strong(); the first 3 have a bar of their own.
    // Without a bar (all races) none is called strong, and every race with late odds is ready
    const noBar     = () => barInput.value === 'all';
    const reaches   = (chance, input = barInput) => !noBar() && percent(chance) >= Number(input.value);
    // A ticket with several sizes grows with the race, as in TicketStats::ticket(): the smallest that reaches the bar, or else the
    // biggest. Without a bar it grows up to the one the page starts with
    const growTo    = () => Number((noBar() ? barInput.querySelector('[selected]') : barInput).value);
    const grown     = tickets => tickets.find(t => percent(t.chance) >= growTo()) || tickets.at(-1);
    const sizes     = input => input.selectedOptions[0].dataset.sizes.split(',').map(Number); // smallest first
    const pairs     = (q, size) => ({ pairs: q.pairs.slice(0, size), chance: q.pairs.slice(0, size).reduce((sum, p) => sum + p.chance, 0) });
    const theQuinella  = t => grown(sizes(quinellaInput).map(size => pairs(t.quinella, size)));
    const theTrifectas = t => { // one, or every size side by side
        const tickets = sizes(trifectaInput).map(most => ({ most, ...t.trifecta.tickets[most] }));
        return trifectaInput.value === 'all' ? tickets : [grown(tickets)];
    };
    const strong3   = r => !!r.tickets && reaches(r.tickets.top3, first3Input);
    const isStrong  = r => !!r.tickets && (strong3(r) || [theQuinella(r.tickets), ...theTrifectas(r.tickets)].some(t => reaches(t.chance)));
    const hasBanker = r => !!r.tickets && r.tickets.bankers.length > 0;
    const isReady   = r => r.late && !!r.tickets && (noBar() || isStrong(r) || hasBanker(r));
    const VIEWS     = { strong: isStrong, first3: strong3, bankers: hasBanker, all: () => true }; // the tabs of coming races, and the races each shows
    const ticked    = () => typeBoxes.filter(b => b.checked).map(b => b.value);

    function shown() {
        const types = ticked();
        return [...races.values()].filter(r => types.includes(r.type)).sort((a, b) => a.startMs - b.startMs || a.name.localeCompare(b.name));
    }

    // marks = the words to stand beside its name; an empty one is left out
    function bet(name, marks, body, cls = '') {
        return `<section class="tk-bet${cls}"><h3 class="an-label">${name}${marks.filter(Boolean).map(mark => ` <span class="badge badge-pending">${mark}</span>`).join('')}</h3>${body}</section>`;
    }

    const gold = on => (on ? ' is-gold' : ''); // the runner numbers inside are gold

    // Good, normal or poor: the fit of the first 3, the signs of a roughie
    const MARKS  = { good: 'badge-success', normal: 'badge-user', poor: 'badge-error' };
    const marked = (mark, what) => `<span class="badge ${MARKS[mark]}">${mark[0].toUpperCase()}${mark.slice(1)} ${what}</span>`;

    // The likeliest three, each with its own chance of finishing in the first three: every banker is among them. They hit
    // when all three of them do (top3), and are strong by the chance of that. Their fit says how well the race card backs them
    function firstThree({ runners, bankers, top3, fit }) {
        const isBanker = x => bankers.some(b => b.number === x.number);
        const strong   = reaches(top3, first3Input);
        return bet('First 3', [strong && 'Strong', bankers.length && `Banker${bankers.length > 1 ? 's' : ''}`], `
            <ul class="tk-lines${gold(strong)}">${runners.slice(0, 3).map(x => `<li class="${gold(isBanker(x))}">${nums([x.number])}<span class="tk-pct">${pct(x.first3)}</span></li>`).join('')}</ul>
            <p class="tk-sum"><b>${pct(top3)}</b> for all 3 ${marked(fit.mark, 'fit')}${bankers.length && runners.length < 8 ? '<br>A place bet pays only the first two' : ''}</p>`);
    }

    function quinella({ pairs, chance }) {
        const strong = reaches(chance);
        return bet('Quinella', [strong && 'Strong'], `
            <ul class="tk-lines${gold(strong)}${pairs.length > 3 ? ' is-pairs' : ''}">${pairs.map(p => `<li>${nums(p.runners)}<span class="tk-pct">${pct(p.chance)}</span></li>`).join('')}</ul>
            <p class="tk-sum"><b>${pct(chance)}</b> with all ${pairs.length} bets</p>`);
    }

    function trifecta({ most, places, bets, chance }) {
        const strong = reaches(chance);
        const boxed  = places[0].length === places[2].length; // the same runners in every place
        const lines  = boxed ? [['Box', places[0]]] : [['1st', places[0]], ['2nd', places[1]], ['3rd', places[2]]];
        return bet(trifectaInput.value === 'all' ? `Trifecta: up to ${most} bets` : 'Trifecta', [strong && 'Strong'], `
            <ul class="tk-lines${gold(strong)}">${lines.map(([label, numbers]) => `<li><span class="tk-place">${label}</span><span class="tk-set">${nums(numbers)}</span></li>`).join('')}</ul>
            <p class="tk-sum"><b>${pct(chance)}</b> with ${bets} bets</p>`, ' tk-trifecta');
    }

    // The two runners outside the first 3 with the best chance of finishing in the first three, by the odds and the signs on
    // the race card, and what those signs are. With the first 3 they are our five: under them the chance that third place goes
    // to another runner, and who most likely (in a race of five there is no other)
    function roughies({ roughies: rows, third }) {
        const why = x => [['For', x.for], ['Against', x.against]].filter(([, signs]) => signs.length).map(([side, signs]) => `${side}: ${signs.map(esc).join(', ')}.`).join(' ');
        return bet('Roughies', [], `
            <ul class="tk-lines">${rows.map(x => `<li>${nums([x.number])}<span class="tk-pct" title="${pct(x.said)} by the odds alone">${pct(x.chance)}</span>${marked(x.mark, 'signs')}<span class="tk-why">${why(x)}</span></li>`).join('')}</ul>
            ${third.runners.length ? `<p class="tk-sum"><b>${pct(third.chance)}</b> that 3rd place goes outside our five, most likely to ${third.runners.map(x => `${nums([x.number])} ${pct(x.chance)}`).join(' or ')}</p>` : ''}`, ' tk-roughies');
    }

    function runners(rows) {
        return `<details class="tk-runners"><summary>Runners and chances</summary>
            <table class="table"><thead><tr><th class="num">#</th><th>Runner</th><th class="num">Odds</th><th class="num">To win</th><th class="num">First 3</th></tr></thead>
            <tbody>${rows.map(x => `<tr><td class="num">${esc(x.number)}</td><td>${esc(x.name)}</td><td class="num">$${x.odds.toFixed(2)}</td><td class="num">${(100 * x.chance).toFixed(1)}%</td><td class="num">${pct(x.first3)}</td></tr>`).join('')}</tbody></table></details>`;
    }

    // The times are left empty here and filled in every second by tick()
    function card(r) {
        const state = !r.seen ? '<span class="muted-cell">Reading the odds…</span>'
            : !r.tickets ? `<span class="badge badge-error">${r.failed ? 'Not loaded' : 'No ticket'}</span>`
            : `<span class="badge ${isReady(r) ? 'badge-success' : 'rc-b-closed'}">${isReady(r) ? 'Ready' : r.late ? 'Not strong' : 'Early odds'}</span> <span class="tk-age" data-as-of="${r.asOf}"></span>${
                r.late && SETTLE_URL ? ` <span class="tk-info">· ${r.saved ? 'saved' : 'not saved'}</span>` : ''}`;
        const body = r.tickets ? `<div class="tk-bets">${firstThree(r.tickets)}${quinella(theQuinella(r.tickets))}${theTrifectas(r.tickets).map(trifecta).join('')}${roughies(r.tickets)}</div>${runners(r.tickets.runners)}`
            : `<p class="tk-wait">${!r.seen ? '' : r.failed ? 'The odds could not be loaded. They are asked for again on their own.' : esc(r.reason)}</p>`;
        return `<header class="tk-head">
                <span class="countdown tk-time" data-start="${r.startMs}"></span>
                <span class="tk-name" title="${esc(r.title)}">${esc(r.name)}</span>
                <span class="tk-info"><span class="rc-type rc-type-${esc(r.type)}">${esc(TYPE_LABEL[r.type])}</span>${r.field ? ` · ${r.field} runners` : ''}</span>
                <span class="tk-state">${state}</span>
            </header>${body}`;
    }

    // Redraws a race only when something changed, and keeps its runners open
    function paint(r) {
        const html = card(r);
        if (html === r.html) return;
        const open = r.el.querySelector('details')?.open;
        r.html = html;
        r.el.className = `tk-race${isReady(r) ? ' is-ready' : ''}`;
        r.el.innerHTML = html;
        if (open && r.tickets) r.el.querySelector('details').open = true;
        times(r.el);
    }

    function emptyText(listed) {
        if (!loaded) return 'Loading the next races…';
        if (!ticked().length) return NO_TYPES;
        if (!listed.length) return 'No races in the next hour.';
        const unread = listed.filter(r => !r.seen).length;
        return unread ? `Reading the odds of ${unread} race${unread === 1 ? '' : 's'}…`
            : `No ${{ bankers: 'banker', first3: `first 3 at ${first3Input.value}% or more` }[view] ?? `ticket at ${barInput.value}% or more`} in the next hour so far. The odds are read again as each race comes closer. Every race is under All.`;
    }

    function render() {
        const listed = shown();

        viewTabs.querySelectorAll('[data-count]').forEach(el => { el.textContent = listed.filter(VIEWS[el.dataset.count]).length; });
        root.querySelectorAll('[data-n]').forEach(el => { el.textContent = [...races.values()].filter(r => r.type === el.dataset.n).length; });
        if (loaded) status.textContent = `${listed.filter(r => r.tickets).length} of ${listed.length} races have a ticket`;
        if (view === 'results') return;

        const rows = listed.filter(VIEWS[view]);
        if (!rows.length) {
            list.innerHTML = `<p class="rc-empty">${emptyText(listed)}</p>`;
        } else if (rows.length !== list.children.length || rows.some((r, i) => r.el !== list.children[i])) {
            list.replaceChildren(...rows.map(r => r.el));
            times(list); // tick() leaves out the races that were not in the page
        }
    }

    // --- The Results tab: saved races with their results, a page at a time ---
    function showSaved(html) {
        if (html === savedHtml) return; // nothing new: keep what is open as it is
        savedHtml = html;
        savedList.innerHTML = html;
        savedList.querySelectorAll('time[data-utc]').forEach(el => { // in the browser's own time
            const start = new Date(el.dataset.utc);
            el.textContent = start.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
            el.title = `Listed start ${start.toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' })}, your time`;
        });
    }

    // again = on its own, to add new results: when that fails, what is shown stays
    async function loadSaved(again = false) {
        const asked = ++savedAsked;
        const types = ticked();
        if (!types.length) {
            savedList.removeAttribute('aria-busy');
            showSaved(`<p class="rc-empty">${NO_TYPES}</p>`);
            return;
        }
        if (!savedHtml) showSaved('<p class="rc-empty">Loading the results…</p>');
        if (!again) savedList.setAttribute('aria-busy', 'true');
        const filters = Object.fromEntries([...results.querySelectorAll('[name]')].map(input => [input.name, input.value]));
        try {
            const d = await getJson(SAVED_URL, { ...filters, ...chosen(), discipline: types.join(''), page: savedPage });
            if (asked !== savedAsked) return;
            savedPage = d.page;
            showSaved(d.html);
        } catch (err) {
            console.warn('[Tickets] results not loaded', err);
            if (asked === savedAsked && !again) showSaved(`<p class="rc-empty">The results could not be loaded: ${esc(err.message)}</p>`);
        }
        if (asked === savedAsked) savedList.removeAttribute('aria-busy');
    }

    // Other choices: from the first page again
    function chooseSaved() {
        savedPage = 1;
        if (view === 'results') loadSaved();
    }

    // --- Times: every second ---
    const clock = ms => `${Math.floor(ms / MIN)}m ${String(Math.floor(ms % MIN / 1000)).padStart(2, '0')}s`;

    function times(scope) {
        const now = Date.now();
        scope.querySelectorAll('.countdown[data-start]').forEach(el => {
            const start = Number(el.dataset.start);
            const left  = start - now;
            el.textContent = left > 0 ? clock(left) : 'Due now';
            el.title = `Listed start ${new Date(start).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}. Most races start a little late.`;
            el.classList.toggle('cd-imminent', left <= 5 * MIN);
            el.classList.toggle('cd-soon', left > 5 * MIN && left <= 15 * MIN);
        });
        scope.querySelectorAll('.tk-age[data-as-of]').forEach(el => {
            const s = Math.max(0, Math.floor((now - Number(el.dataset.asOf)) / 1000));
            el.textContent = `odds ${s < 60 ? `${s}s` : `${Math.floor(s / 60)}m`} old`;
        });
    }

    function tick() {
        if (!root.isConnected) { // another page was swapped in (app.js)
            ticker.terminate();
            return;
        }
        if (document.hidden && !SETTLE_URL) return; // nobody is looking and nothing can be saved: leave the feed alone
        times(root);

        const now = Date.now();
        const gone = [...races.values()].filter(r => r.startMs < now - LATE);
        gone.forEach(r => races.delete(r.id));
        if (gone.length) render();
        if (now - listAt >= LIST_EVERY) loadList();
        check();
    }

    // --- Events ---
    typeBoxes.forEach(b => b.addEventListener('change', () => { saveChoices(); render(); check(); chooseSaved(); }));
    Object.values(choices).forEach(input => input.addEventListener('change', () => { saveChoices(); races.forEach(paint); chooseBar(); render(); chooseSaved(); })); // all of them decide what is strong
    function show(name) {
        view = name;
        viewTabs.querySelectorAll('[data-view]').forEach(x => x.setAttribute('aria-selected', String(x.dataset.view === name)));
        list.hidden    = name === 'results';
        results.hidden = name !== 'results';
        render();
        if (name === 'results') loadSaved();
    }
    // Without a bar no race is strong: those tabs go, and All takes their place until there is a bar again
    function chooseBar() {
        const had = !barTabs[0].hidden;
        [...barTabs, document.getElementById('tkFirst3Bar'), document.getElementById('tkSavedRaces')].forEach(el => { el.hidden = noBar(); }); // the Results tab then has all races too
        if (had && noBar() && ['strong', 'first3'].includes(view)) show('all');
        if (!had && !noBar() && view === 'all') show('strong');
    }
    viewTabs.querySelectorAll('[data-view]').forEach(b => b.addEventListener('click', () => show(b.dataset.view)));
    results.querySelectorAll('[name]').forEach(input => input.addEventListener('change', chooseSaved));
    savedList.addEventListener('click', e => {
        const page = e.target.closest('[data-page]')?.dataset.page;
        if (!page) return;
        savedPage = Number(page);
        loadSaved().then(() => results.scrollIntoView());
    });
    chooseBar();
    const asked = new URLSearchParams(location.search).get('view'); // bankers: from a notification about one; results: from the analysis page
    if (viewTabs.querySelector(`[data-view="${CSS.escape(asked ?? '')}"]:not([hidden])`)) show(asked);
    document.addEventListener('visibilitychange', tick);

    // Browsers slow the timers of a minimised window down to one a minute, too few for the last two minutes of a race. Those of a worker go on
    const ticker = new Worker(URL.createObjectURL(new Blob(['setInterval(() => postMessage(0), 1000)'], { type: 'text/javascript' })));
    ticker.onmessage = tick;
    tick();
})();
