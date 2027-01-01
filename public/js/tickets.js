/**
 * The dashboard (app/Views/tickets_race_index.php): the next race of every meeting, soonest first, each a link to its form guide,
 * marked by its tickets; and under the Results tab the saved races with their results (tickets/saved).
 * The meetings come from racing/feed, each race's tickets from tickets/race (app/Controllers/Tickets.php), which works them out from
 * the odds of that moment and saves them when the odds are from the last two minutes. Races are read again as their start nears, on
 * their own. A minimised window or background tab reads only what is still to be saved.
 * What it shares with the form guide is in race_tickets.js. The notifications have their own script (ticket_alerts.js).
 */
(() => {
    const root = document.getElementById('tickets');
    if (!root) return;

    const T = Puntino.tickets;
    const { esc, MIN } = T;
    const { feedUrl: FEED_URL, raceUrl: RACE_URL, formUrl: FORM_URL, savedUrl: SAVED_URL, settleUrl: SETTLE_URL } = root.dataset; // no settle URL: tickets cannot be saved
    const TYPE_LABEL = { T: 'Thoroughbred', G: 'Greyhound', H: 'Harness' };
    const NO_TYPES   = 'Nothing to show. Tick Thoroughbred, Greyhound or Harness above.';

    const HOURS      = 12;       // listed: meetings racing within this many hours of now, so the list does not empty out at midnight
    const LIST_EVERY = 3 * MIN;

    const $ = id => document.getElementById(id);
    const rows      = $('tkRows');
    const table     = $('tkTable');
    const empty     = $('tkEmpty');
    const status    = $('tkStatus');
    const errorBox  = $('tkErrors');
    const refresh   = $('tkRefresh');
    const filterBox = $('tkFilter');
    const viewTabs  = $('tkViews');
    const barTabs   = ['strong', 'first3'].map(name => viewTabs.querySelector(`[data-view="${name}"]`)); // there only with a bar
    const typeBoxes = [...document.querySelectorAll('#tkTypes input')];
    const results   = $('tkResults'); // the Results tab: its choices, and in savedList its races
    const savedList = $('tkSaved');

    const meetings = new Map(); // id => { id, type, name, place, date, races, el, race: the one it is at (null = finished), odds: what was read of that }
    const closed   = new Set(); // race ids the feed has closed: the list can be a minute behind and still have them
    let view = 'all';
    let listAt = 0;             // when the list was last asked for
    let listed = '';            // when it last came, for people
    let checking = false;
    let savedPage = 1;          // of the Results tab
    let savedHtml = '';         // what it shows
    let savedAsked = 0;         // counts the requests for it: only the reply to the last one is shown

    // --- What this browser remembers ---
    const { types } = T.kept();
    if (Array.isArray(types)) typeBoxes.forEach(b => { b.checked = types.includes(b.value); });

    // And only while this tab is open: the list as it was, for coming back from a form guide. known = the odds read so far, by race
    const KNOWN_FOR = 10 * MIN;
    let before = {};
    try { before = JSON.parse(sessionStorage.getItem('puntino_dashboard')) || {}; } catch {}
    const known = before.known || {};
    filterBox.value = before.filter || '';
    window.addEventListener('pagehide', () => {
        const fresh = Object.fromEntries(Object.entries(known).filter(([, odds]) => odds.at > Date.now() - KNOWN_FOR));
        try { sessionStorage.setItem('puntino_dashboard', JSON.stringify({ view, filter: filterBox.value, known: fresh })); } catch {}
    });

    // The analysis page opens with the tickets chosen here, and with all races: the bars are chosen there
    function linkAnalysis() {
        const { quinella, trifecta } = T.chosen();
        root.querySelectorAll('[data-analysis]').forEach(a => { a.href = `${a.dataset.analysis}?${new URLSearchParams({ quinella, trifecta })}`; });
    }

    // --- The next race of every meeting ---
    async function loadList() {
        listAt = Date.now();
        const cats    = Object.keys(TYPE_LABEL);
        const replies = await Promise.allSettled(cats.map(category => T.getJson(FEED_URL, { hours: HOURS, category })));
        const errors  = [];

        replies.forEach((reply, i) => {
            const type = cats[i];
            if (reply.status === 'rejected') { // keep what is listed; asked again at the next round
                errors.push(`${TYPE_LABEL[type]} races could not be loaded: ${reply.reason.message}`);
                return;
            }
            const now = new Set();
            (reply.value.meetings || []).forEach(x => {
                now.add(x.id);
                const m = meetings.get(x.id) || { id: x.id, type, el: document.createElement('tr'), race: null, odds: {} };
                m.name  = x.name;
                m.place = [x.state !== x.country && x.state, x.country].filter(Boolean).join(', ');
                m.date  = x.date;
                m.races = (x.races || []).map(r => ({ ...r, startMs: Date.parse(r.start) })).sort((a, b) => a.number - b.number);
                meetings.set(x.id, m);
                moveOn(m);
            });
            meetings.forEach((m, id) => { if (m.type === type && !now.has(id)) meetings.delete(id); });
        });

        if (errors.length < cats.length) listed = T.timeOf(Date.now());
        errorBox.textContent = errors.join('\n');
        errorBox.hidden = !errors.length;
        render();
        check();
        settle().then(() => { if (view === 'results' && !savedList.hasAttribute('aria-busy')) loadSaved(true); }); // the background check can have found results too
    }

    // The race a meeting is at: the first that is still open, but one long past its time only when none comes after it
    function moveOn(m) {
        const open = m.races.filter(r => !closed.has(r.id) && !T.CLOSED.test(r.status));
        const race = open.find(r => r.startMs > Date.now() - T.LATE) || open[0] || null;
        if (race?.id !== m.race?.id) m.odds = known[race?.id] || {};
        m.race = race;
        paint(m);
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

    // --- The odds of those races, and the tickets from them ---
    async function read(m) {
        if (!m.race) return; // its last race was closed while this one waited its turn
        const { id, startMs } = m.race;
        const at = Date.now();
        let odds = { ...m.odds, at, next: at + MIN / 2 }; // when it cannot be read: the marks it had stay, and it is asked for again soon
        try {
            const d = await T.getJson(RACE_URL, { ...T.chosen(), id, date: m.date });
            if (T.CLOSED.test(d.status)) closed.add(id);
            const { runners, roughies, fit, outside, own, ...tickets } = d.tickets || {}; // those five are for the form guide only
            odds = { at, next: at + T.wait((Date.parse(d.start) || startMs) - at), tickets: d.tickets && tickets, reason: d.reason, late: d.late, saved: d.saved };
        } catch (err) {
            console.warn('[Tickets]', err);
        }
        known[id] = odds;
        if (m.race?.id === id) m.odds = odds; // the list can have come again meanwhile
        moveOn(m);
        render();
    }

    async function check() {
        const now = Date.now();
        const due = checking ? [] : ticked().filter(m => rank(m) === 0 && (m.odds.next || 0) <= now && (!document.hidden || (m.race.startMs - now <= T.READY && !m.odds.saved))).sort(soonest);
        if (!due.length) return;
        checking = true;
        const worker = async () => { for (let m; (m = due.shift());) await read(m); };
        try { await Promise.all([worker(), worker(), worker(), worker()]); } finally { checking = false; }
    }

    // --- Render ---
    const tickets = m => (m.race && m.odds.tickets) || null;
    const VIEWS   = { all: () => true, strong: m => T.isStrong(tickets(m)), first3: m => T.isFirst3(tickets(m)), bankers: m => T.hasBanker(tickets(m)) }; // the tabs of coming races, and those each shows
    const rank    = m => (!m.race ? 2 : m.race.startMs > Date.now() - T.LATE ? 0 : 1); // coming, long past their time but never closed by the feed, finished
    const last    = m => m.races.at(-1)?.startMs || 0;
    const soonest = (a, b) => rank(a) - rank(b) || (a.race ? a.race.startMs - b.race.startMs : last(b) - last(a)) || a.name.localeCompare(b.name);

    function ticked() {
        const on = typeBoxes.filter(b => b.checked).map(b => b.value);
        return [...meetings.values()].filter(m => on.includes(m.type));
    }

    function state(m) {
        if (!m.race) return m.races.length && m.races.every(r => /abandon|annul/i.test(r.status)) ? '<span class="badge rc-b-closed">Abandoned</span>' : '<span class="badge rc-b-results">Finished</span>';
        const { tickets: t, late, reason } = m.odds;
        const none = reason ? ` <span class="badge rc-b-noodds" title="${esc(reason)}">${/price/.test(reason) ? 'No odds' : 'No ticket'}</span>` : '';
        return (T.isReady(t, late) ? '<span class="badge badge-success">Ready</span>' : '<span class="badge rc-b-open">Open</span>')
            + none + (t ? T.marks([T.isStrong(t) && 'Strong', T.isFirst3(t) && 'First 3', T.banker(t)]) : '');
    }

    // Draws a row again only when something in it changed. The time to the start is filled in by T.times()
    function paint(m) {
        const href = `${FORM_URL}?${new URLSearchParams({ date: m.date, category: m.type, meeting: m.id, ...(m.race && { race: m.race.id }) })}`;
        const html = `
            <td class="rc-c-type"><span class="rc-type rc-type-${esc(m.type)}">${esc(TYPE_LABEL[m.type])}</span></td>
            <td class="rc-c-country">${esc(m.place)}</td>
            <td class="rc-course">${esc(m.name)}</td>
            <td class="rc-c-race num">${m.race ? `R${esc(m.race.number)}<span class="muted-cell">/${esc(m.races.at(-1).number)}</span>` : '—'}</td>
            <td class="rc-c-time num">${m.race?.startMs ? `<span class="countdown" data-start="${m.race.startMs}"></span>` : '<span class="muted-cell">—</span>'}</td>
            <td class="rc-c-status">${state(m)}</td>
            <td class="rc-c-go"><a class="rc-go" href="${esc(href)}" aria-label="${esc(`Form guide of ${m.name}${m.race ? ` race ${m.race.number}` : ''}`)}">Form <span aria-hidden="true">→</span></a></td>`;
        if (html === m.html) return;
        m.html = html;
        m.el.className = `rc-row-link${m.race && T.isReady(m.odds.tickets, m.odds.late) ? ' is-ready' : ''}`;
        m.el.innerHTML = html;
        T.times(m.el);
    }

    function emptyText(all) {
        if (!listed) return 'Loading the next races…';
        if (!typeBoxes.some(b => b.checked)) return NO_TYPES;
        if (!all.length) return filterBox.value.trim() ? 'No course or country like that.' : `No meetings racing within ${HOURS} hours of now.`;
        return `No ${{ bankers: 'banker', first3: `first 3 at ${T.choice('first3')} or more` }[view] ?? `ticket at ${T.choice('bar')} or more`} among the next races right now. The odds are read again until each start. Every race is under All.`;
    }

    function render() {
        const find = filterBox.value.trim().toLowerCase();
        const all  = ticked().filter(m => `${m.name} ${m.place}`.toLowerCase().includes(find)).sort(soonest);

        viewTabs.querySelectorAll('[data-count]').forEach(el => { el.textContent = all.filter(VIEWS[el.dataset.count]).length; });
        root.querySelectorAll('[data-n]').forEach(el => { el.textContent = [...meetings.values()].filter(m => m.type === el.dataset.n).length; });
        const unread = ticked().filter(m => rank(m) === 0 && !m.odds.at).length;
        if (listed) status.textContent = unread ? `Reading the odds of ${unread} race${unread === 1 ? '' : 's'}…` : `Updated ${listed}`;
        if (view === 'results') return;

        const shown = all.filter(VIEWS[view]);
        table.hidden = !shown.length;
        empty.hidden = !!shown.length;
        empty.textContent = emptyText(all);
        $('tkShown').textContent = listed ? `${shown.length} of ${meetings.size} meetings` : '';
        if (shown.length !== rows.children.length || shown.some((m, i) => m.el !== rows.children[i])) {
            rows.replaceChildren(...shown.map(m => m.el));
            T.times(rows); // tick() leaves out the rows that were not in the page
        }
    }

    // --- The Results tab: saved races with their results, a page at a time ---
    function showSaved(html) {
        if (html === savedHtml) return; // nothing new: keep what is open as it is
        savedHtml = html;
        savedList.innerHTML = html;
        T.localTimes(savedList);
    }

    // again = on its own, to add new results: when that fails, what is shown stays
    async function loadSaved(again = false) {
        const asked = ++savedAsked;
        const types = typeBoxes.filter(b => b.checked).map(b => b.value);
        if (!types.length) {
            savedList.removeAttribute('aria-busy');
            showSaved(`<p class="rc-empty">${NO_TYPES}</p>`);
            return;
        }
        if (!savedHtml) showSaved('<p class="rc-empty">Loading the results…</p>');
        if (!again) savedList.setAttribute('aria-busy', 'true');
        const filters = Object.fromEntries([...results.querySelectorAll('[name]')].map(input => [input.name, input.value]));
        try {
            const d = await T.getJson(SAVED_URL, { ...filters, ...T.chosen(), discipline: types.join(''), page: savedPage });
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

    // --- Every second ---
    function tick() {
        if (document.hidden && !SETTLE_URL) return; // nobody is looking and nothing can be saved: leave the feed alone
        T.times(rows);

        const over = [...meetings.values()].filter(m => rank(m) === 1); // the feed has not closed it: on to the next race of the meeting, if there is one
        over.forEach(moveOn);
        if (over.some(m => rank(m) !== 1)) render();
        if (Date.now() - listAt >= LIST_EVERY) loadList();
        check();
    }

    // --- Events ---
    function show(name) {
        view = name;
        viewTabs.querySelectorAll('[data-view]').forEach(x => x.setAttribute('aria-selected', String(x.dataset.view === name)));
        $('tkRaces').hidden = name === 'results';
        results.hidden = name !== 'results';
        render();
        if (name === 'results') loadSaved();
    }
    // Without a bar no race is strong: those tabs go until there is one again
    function chooseBar() {
        [...barTabs, $('tkSavedRaces')].forEach(el => { el.hidden = T.noBar(); }); // the Results tab then has all races too
        if (T.noBar() && ['strong', 'first3'].includes(view)) show('all');
    }

    viewTabs.querySelectorAll('[data-view]').forEach(b => b.addEventListener('click', () => show(b.dataset.view)));
    typeBoxes.forEach(b => b.addEventListener('change', () => { T.keep({ types: typeBoxes.filter(x => x.checked).map(x => x.value) }); render(); check(); chooseSaved(); }));
    T.onChoice(() => { linkAnalysis(); meetings.forEach(paint); chooseBar(); render(); chooseSaved(); }); // all of them decide what is strong
    filterBox.addEventListener('input', render);
    refresh.addEventListener('click', async () => {
        Puntino.busy(refresh, true);
        meetings.forEach(m => { if (m.race?.startMs - Date.now() <= 60 * MIN) m.odds.next = 0; }); // the odds of the next hour too
        try { await loadList(); } finally { Puntino.busy(refresh, false); }
    });
    // Anywhere on a row opens its form guide, as its link does; with Ctrl, ⌘ or the middle button in a new tab
    rows.addEventListener('click', e => {
        const link = e.target.closest('tr')?.querySelector('a');
        if (!link || e.target.closest('a')) return;
        e.ctrlKey || e.metaKey ? window.open(link.href, '_blank') : location.assign(link.href);
    });
    rows.addEventListener('auxclick', e => {
        const link = e.button === 1 && !e.target.closest('a') && e.target.closest('tr')?.querySelector('a');
        if (link) window.open(link.href, '_blank');
    });
    results.querySelectorAll('[name]').forEach(input => input.addEventListener('change', chooseSaved));
    savedList.addEventListener('click', e => {
        const page = e.target.closest('[data-page]')?.dataset.page;
        if (!page) return;
        savedPage = Number(page);
        loadSaved().then(() => results.scrollIntoView());
    });

    linkAnalysis();
    chooseBar();
    const asked = new URLSearchParams(location.search).get('view') || before.view; // bankers: from a notification about one; results: from the analysis page
    if (viewTabs.querySelector(`[data-view="${CSS.escape(asked ?? '')}"]:not([hidden])`)) show(asked);
    T.everySecond(root, tick);
})();
