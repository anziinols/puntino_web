/**
 * Races and their tickets in the browser: what the dashboard (tickets.js) and the form guide (form_guide.js) both need. The user's
 * choices (app/Views/tickets_choices.php), what is strong by them, how the tickets of a race are drawn, and when its odds are to be
 * read again. The tickets themselves come from tickets/race (app/Controllers/Tickets.php).
 */
Puntino.tickets = (() => {
    const CLOSED = /closed|interim|final|resulted|abandon|annul/i; // no more bets
    const MIN    = 60000;
    const READY  = 2 * MIN; // odds from this close to the start are as good as the final ones
    const LATE   = 8 * MIN; // most races start a little late: they are still to come this long after their time, unless the feed closes them first

    // --- Helpers ---
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // Rounded down, so a chance just under a mark never shows the mark itself
    const percent = chance => Math.floor(100 * chance + 1e-9);
    const pct     = chance => `${percent(chance)}%`;
    const nums    = numbers => numbers.map(n => `<b class="tk-num">${esc(n)}</b>`).join('');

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

    // --- The choices, kept in this browser for both pages ---
    const KEY    = 'puntino_tickets';
    const box    = document.getElementById('tkChoices');
    const input  = Object.fromEntries(Object.entries({ quinella: 'tkQuinella', trifecta: 'tkTrifecta', bar: 'tkBar', first3: 'tkFirst3' }).map(([name, id]) => [name, document.getElementById(id)])); // by their names on the server
    const text   = name => input[name].selectedOptions[0].textContent.toLowerCase();
    const noBar  = () => input.bar.value === 'all';
    const chosen = () => Object.fromEntries(Object.entries(input).map(([name, select]) => [name, select.value]));

    function kept() {
        try { return JSON.parse(localStorage.getItem(KEY)) || {}; } catch { return {}; }
    }
    function keep(more) {
        try { localStorage.setItem(KEY, JSON.stringify({ ...kept(), ...more })); } catch {}
    }
    function showChoices() {
        document.getElementById('tkFirst3Bar').hidden = noBar();
        const grow = input.quinella.value === 'qgrow' && input.trifecta.value === 'tgrow';
        box.querySelector('[data-choices]').textContent = `${grow ? 'They grow with the race' : `Quinella ${text('quinella')}, trifecta ${text('trifecta')}`}, ${noBar() ? 'all races' : `strong from ${text('bar')}, first 3 from ${text('first3')}`}`;
    }
    // Sets them to those kept. True when that changed any
    function restore() {
        const before = kept(), was = String(Object.values(chosen()));
        Object.entries(input).forEach(([name, select]) => {
            if ([...select.options].some(o => o.value === before[name])) select.value = before[name];
        });
        return was !== String(Object.values(chosen()));
    }
    restore();
    showChoices();

    // What to do when a choice changes: here, in another tab, or in the form guide from which the browser's Back button brings this page back as it was
    function onChoice(then) {
        const changed = () => { showChoices(); then(); };
        const follow  = () => { if (box.isConnected && restore()) changed(); };
        Object.values(input).forEach(select => select.addEventListener('change', () => { keep(chosen()); changed(); }));
        window.addEventListener('storage', e => { if (e.key === KEY) follow(); });
        window.addEventListener('pageshow', e => { if (e.persisted) follow(); });
    }

    // --- What is strong ---
    // A ticket is strong when its own chance reaches the bar, as in TicketStats::strong(); the first 3 have a bar of their own.
    // Without a bar (all races) none is called strong, and every race with late odds is ready
    const reaches = (chance, select = input.bar) => !noBar() && percent(chance) >= Number(select.value);
    // A ticket with several sizes grows with the race, as in TicketStats::ticket(): the smallest that reaches the bar, or else the
    // biggest. Without a bar it grows up to the one the page starts with
    const growTo  = () => Number((noBar() ? input.bar.querySelector('[selected]') : input.bar).value);
    const grown   = tickets => tickets.find(t => percent(t.chance) >= growTo()) || tickets.at(-1);
    const sizes   = select => select.selectedOptions[0].dataset.sizes.split(',').map(Number); // smallest first
    const pairs   = (q, size) => ({ pairs: q.pairs.slice(0, size), chance: q.pairs.slice(0, size).reduce((sum, p) => sum + p.chance, 0) });
    const theQuinella  = t => grown(sizes(input.quinella).map(size => pairs(t.quinella, size)));
    const theTrifectas = t => { // one, or every size side by side
        const tickets = sizes(input.trifecta).map(most => ({ most, ...t.trifecta.tickets[most] }));
        return input.trifecta.value === 'all' ? tickets : [grown(tickets)];
    };
    // Of a race's tickets, or null while it has none
    const isFirst3  = t => !!t && reaches(t.top3, input.first3);
    const isStrong  = t => !!t && [theQuinella(t), ...theTrifectas(t)].some(x => reaches(x.chance));
    const hasBanker = t => !!t && t.bankers.length > 0;
    const isReady   = (t, late) => !!late && !!t && (noBar() || isStrong(t) || isFirst3(t) || hasBanker(t)); // late = odds from the last two minutes

    // --- Drawing ---
    const gold   = on => (on ? ' is-gold' : ''); // the runner numbers inside are gold
    const marks  = labels => labels.filter(Boolean).map(label => ` <span class="badge badge-pending">${label}</span>`).join(''); // an empty one is left out
    const banker = t => t.bankers.length && `Banker${t.bankers.length > 1 ? 's' : ''}`;
    const bet    = (name, labels, body, cls = '') => `<section class="tk-bet${cls}"><h3 class="an-label">${name}${marks(labels)}</h3>${body}</section>`;

    // What speaks for and against a runner, in words
    const list = facts => facts.map(esc).join(', ');
    const why  = x => (x.for.length + x.against.length ? `<span class="tk-why">${[x.for.length && `For: ${list(x.for)}.`, x.against.length && `Against: ${list(x.against)}.`].filter(Boolean).join(' ')}</span>` : '');

    // Good, normal or poor: the fit of the first 3, the signs of a roughie
    const GRADES = { good: 'badge-success', normal: 'badge-user', poor: 'badge-error' };
    const graded = (mark, what) => `<span class="badge ${GRADES[mark]}">${mark[0].toUpperCase()}${mark.slice(1)} ${what}</span>`;
    const who    = (runners, number) => `<span class="tk-who">${esc(runners.find(x => x.number === number)?.name)}</span>`;

    // The likeliest three, each with its own chance of finishing in the first three: every banker is among them. They hit
    // when all three of them do (top3), and are strong by the chance of that. Their fit says how well the race card backs them
    function firstThree(t) {
        const isBanker = x => t.bankers.some(b => b.number === x.number);
        const strong   = isFirst3(t);
        return bet('First 3', [strong && 'Strong', banker(t)], `
            <ul class="tk-lines${gold(strong)}">${t.runners.slice(0, 3).map(x => `<li class="${gold(isBanker(x))}">${nums([x.number])}${who(t.runners, x.number)}<span class="tk-pct">${pct(x.first3)}</span></li>`).join('')}</ul>
            <p class="tk-sum"><b>${pct(t.top3)}</b> for all 3 ${graded(t.fit.mark, 'fit')}${t.bankers.length && t.runners.length < 8 ? '<br>A place bet pays only the first two' : ''}</p>`, ' tk-first3');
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
        return bet(input.trifecta.value === 'all' ? `Trifecta: up to ${most} bets` : 'Trifecta', [strong && 'Strong'], `
            <ul class="tk-lines${gold(strong)}">${lines.map(([label, numbers]) => `<li><span class="tk-place">${label}</span><span class="tk-set">${nums(numbers)}</span></li>`).join('')}</ul>
            <p class="tk-sum"><b>${pct(chance)}</b> with ${bets} bets</p>`, ' tk-trifecta');
    }

    // Runners outside the first 3, each with its chance of finishing in the first three by the odds and the signs on the race card,
    // and what those signs are
    const signed = (runners, rows) => `<ul class="tk-lines">${rows.map(x => `<li>${nums([x.number])}${who(runners, x.number)}<span class="tk-pct" title="${pct(x.said)} without these signs">${pct(x.chance)}</span>${graded(x.mark, 'signs')}${why(x)}</li>`).join('')}</ul>`;

    // The two of them with the best chance
    const roughies = t => bet('Roughies', [], signed(t.runners, t.roughies), ' tk-roughies');

    // The first 3 and the roughies are our five. Here the chance that first, second and third place go to another runner, who most
    // likely takes each, and what the race card says of those
    function outside({ runners, outside: { any, places, runners: others } }) {
        if (!places[0].runners.length) return ''; // a race of five has no other
        const named = others.filter(x => places.some(p => p.runners.some(r => r.number === x.number)));
        return bet('Outside our five', [], `
            <ul class="tk-lines tk-out">${places.map((p, i) => `<li><span class="tk-place">${['1st', '2nd', '3rd'][i]}</span><b>${pct(p.chance)}</b><span>most likely ${p.runners.map(x => `${nums([x.number])} ${pct(x.chance)}`).join(' or ')}</span></li>`).join('')}</ul>
            <p class="tk-sum"><b>${pct(any)}</b> that at least one of the first three is none of our five: our first 3 and the roughies</p>
            ${signed(runners, named)}`, ' tk-outside');
    }

    // UK greyhounds: why these are our first 3. They go by the odds and by how each dog ran before; whom the odds alone would have, and
    // what speaks against that dog, stands under them. With picks off (Config\Puntino) the first 3 above are those of the odds, and
    // these stand beside them
    function ownThree({ runners, own }) {
        if (!own) return '';
        const isNew = nums(own.runners.filter(x => x.new).map(x => x.number));
        const out   = own.out.map(x => `${nums([x.number])}${x.against.length ? ` (${list(x.against)})` : ''}`).join(' and ');
        const line  = own.picks ? (out ? `The odds alone have ${out} instead of ${isNew}` : 'The odds alone give the same three')
            : `<b>${pct(own.chance)}</b> for all 3, ${out ? `with ${isNew} instead of ${out}` : 'the same as by the odds'}`;
        return bet(own.picks ? 'Why these 3 <span class="badge badge-user">Odds + our own formula</span>' : 'Our own 3 <span class="badge badge-user">On trial</span>', [], `
            <ul class="tk-lines">${own.runners.map(x => `<li>${nums([x.number])}${who(runners, x.number)}<span class="tk-pct" title="${pct(x.said)} by the odds alone">${pct(x.chance)}</span>${x.new ? '<span class="badge badge-pending">New</span>' : ''}${why(x)}</li>`).join('')}</ul>
            <p class="tk-sum">${line}</p>`, ' tk-own');
    }

    const draw = t => `<div class="tk-bets">${firstThree(t)}${quinella(theQuinella(t))}${theTrifectas(t).map(trifecta).join('')}${ownThree(t)}${roughies(t)}${outside(t)}</div>`;

    // --- Times ---
    // How long to wait before a race is read again, from the time left. The server keeps a reply for a minute, so the last read
    // before the two-minute mark is well ahead of it: the one at the mark then gets fresh odds
    function wait(left) {
        if (left <= READY) return 20000;
        const step = left > 60 * MIN ? 10 * MIN : left > 15 * MIN ? 5 * MIN : 2 * MIN;
        return left - step < 3.5 * MIN ? left - READY : step;
    }

    function clock(ms) {
        const s = Math.floor(ms / 1000), pad = n => String(n).padStart(2, '0');
        const d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60);
        return d ? `${d}d ${h}h ${pad(m)}m` : h ? `${h}h ${pad(m)}m ${pad(s % 60)}s` : `${m}m ${pad(s % 60)}s`;
    }
    const timeOf = at => new Date(at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

    // The times on the page, which are left empty when it is drawn: to the start (data-start) and the age of the odds (data-as-of)
    function times(scope) {
        const now = Date.now();
        scope.querySelectorAll('.countdown[data-start]').forEach(el => {
            const start = Number(el.dataset.start), left = start - now;
            el.textContent = left > 0 ? clock(left) : left > -LATE ? 'Due now' : 'Started';
            el.title = `Listed start ${timeOf(start)}. Most races start a little late.`;
            el.classList.toggle('cd-imminent', left <= 5 * MIN && left > -LATE);
            el.classList.toggle('cd-soon', left > 5 * MIN && left <= 15 * MIN);
            el.classList.toggle('cd-started', left <= -LATE);
        });
        scope.querySelectorAll('.tk-age[data-as-of]').forEach(el => {
            const s = Math.max(0, Math.floor((now - Number(el.dataset.asOf)) / 1000));
            el.textContent = `odds ${s < 60 ? `${s}s` : `${Math.floor(s / 60)}m`} old`;
        });
    }

    // Times that the server wrote in UTC, in the browser's own time
    function localTimes(scope) {
        scope.querySelectorAll('time[data-utc]').forEach(el => {
            const at = new Date(el.dataset.utc);
            el.textContent = timeOf(at);
            el.title = `${at.toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' })}, your time`;
        });
    }

    // Every second, while the page is there (app.js can swap in another). Browsers slow the timers of a minimised window down to one
    // a minute, too few for the last two minutes of a race. Those of a worker go on
    function everySecond(root, tick) {
        const ticker = new Worker(URL.createObjectURL(new Blob(['setInterval(() => postMessage(0), 1000)'], { type: 'text/javascript' })));
        ticker.onmessage = () => (root.isConnected ? tick() : ticker.terminate());
        document.addEventListener('visibilitychange', () => { if (root.isConnected) tick(); });
        tick();
    }

    return {
        CLOSED, MIN, READY, LATE, esc, pct, getJson,
        kept, keep, chosen, noBar, onChoice, choice: text,
        isStrong, isFirst3, hasBanker, isReady, marks, banker, draw,
        wait, times, timeOf, localTimes, everySecond,
    };
})();
