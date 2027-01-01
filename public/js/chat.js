/**
 * The AI chat on every page (app/Views/templates/chat_widget.php, Chat controller).
 * A floating button opens a side panel. Each question is posted to chat with the last messages and the page:
 * its URL, title and visible text (not on admin pages), so the assistant can answer about what is on screen.
 * The server lets the model read the racing feed through tools. The conversation is kept in
 * sessionStorage, across pages, for the browser tab.
 * The form guide has a chat of its own for every race, saved on the server with the race. There the panel is part of the page
 * (#chatDock) until the button opens it beside the page, form_guide.js says which race is shown (Puntino.chat.load()), and the
 * assistant gets everything about it, also what is folded in (Puntino.formGuide.text()).
 * A question goes on when the page is left or another app comes to the front: the server finishes it and keeps the reply, which
 * is fetched once the page is back (reply()).
 * Answers are Markdown, shown as HTML with marked and DOMPurify (public/js/lib).
 */
(() => {
    const box = document.getElementById('chat');
    if (!box) return;

    const panel   = document.getElementById('chatPanel');
    const openBtn = document.getElementById('chatOpen');
    const log     = document.getElementById('chatLog');
    const form    = document.getElementById('chatForm');
    const input   = document.getElementById('chatInput');
    const suggest = document.getElementById('chatSuggest');
    const about   = document.getElementById('chatAbout');
    const dock    = document.getElementById('chatDock'); // only on the form guide
    const { chatUrl: CHAT_URL, raceUrl: RACE_URL, answerUrl: ANSWER_URL } = box.dataset;
    const SHARE   = box.dataset.sharePage === '1';
    const KEY     = 'puntino.chat';
    const HISTORY = 10;
    const LONGEST = 10 * 60000; // after this no answer is expected any more (Chat::LONGEST)

    let race    = null; // on the form guide: the id of the race whose chat is shown
    let history = [];
    if (!dock) { try { history = JSON.parse(sessionStorage.getItem(KEY) || '[]'); } catch { history = []; } }
    const save = () => { if (dock) return; try { sessionStorage.setItem(KEY, JSON.stringify(history.slice(-40))); } catch { /* storage full or off */ } };

    // The question that is being answered, so that the page knows of it when it is opened again. That of a race also when the phone
    // has closed the app meanwhile
    const WAITING = dock ? localStorage : sessionStorage;
    const waiting = {
        key: () => `${KEY}.waiting${race ? `.${race}` : ''}`,
        get() { // the server keeps its reply for an hour (Chat::KEPT)
            try {
                const asked = JSON.parse(WAITING.getItem(this.key()));
                return asked && Date.now() - Date.parse(asked.at) < 60 * 60000 ? asked : null;
            } catch { return null; }
        },
        set(asked) { try { WAITING.setItem(this.key(), JSON.stringify(asked)); } catch { /* storage full or off */ } },
        clear: key => { try { WAITING.removeItem(key); } catch { /* off */ } },
    };

    // --- Drawing ---
    // Answers are Markdown: marked converts them, DOMPurify keeps only text formatting. No images: loading
    // one would call an outside address chosen by the answer.
    const MD_TAGS = ['p', 'br', 'hr', 'strong', 'em', 'del', 'code', 'pre', 'blockquote', 'ul', 'ol', 'li', 'a',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table', 'thead', 'tbody', 'tr', 'th', 'td'];

    function md(text) {
        const html = marked.parse(String(text ?? ''), { gfm: true, breaks: true });
        const body = document.createElement('div');
        body.className = 'chat-md';
        body.appendChild(DOMPurify.sanitize(html, { ALLOWED_TAGS: MD_TAGS, ALLOWED_ATTR: ['href', 'title', 'align', 'start'], RETURN_DOM_FRAGMENT: true }));
        body.querySelectorAll('a').forEach(a => { a.target = '_blank'; a.rel = 'noopener noreferrer'; });
        body.querySelectorAll('table').forEach(t => {      // wide tables scroll inside the message
            const wrap = document.createElement('div');
            wrap.className = 'chat-msg-table';
            t.replaceWith(wrap);
            wrap.appendChild(t);
        });
        return body;
    }

    const ICONS = {
        copy:  '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15H4a1 1 0 0 1-1-1V5a2 2 0 0 1 2-2h9a1 1 0 0 1 1 1v1"/>',
        done:  '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
        fail:  '<path d="M6 6l12 12M18 6L6 18"/>',
        rerun: '<path d="M20 11a8 8 0 0 0-14.3-4L4 9M4 4v5h5M4 13a8 8 0 0 0 14.3 4L20 15M20 20v-5h-5"/>',
    };
    function iconButton(icon, label, onClick) {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = `chat-tool chat-tool-${icon}`;
        const show = (name, text) => {
            b.innerHTML = `<svg viewBox="0 0 24 24" aria-hidden="true">${ICONS[name]}</svg>`;
            b.title = text;
            b.setAttribute('aria-label', text);
        };
        show(icon, label);
        b.addEventListener('click', () => onClick(show));
        return b;
    }
    function copyButton(label, text, html = () => '') {
        let timer;
        return iconButton('copy', label, async show => {
            try {
                await Puntino.copy(text, html()); // an answer as its Markdown for plain text fields
                show('done', 'Copied');
            } catch (err) {
                console.error('[Chat Error]', err);
                show('fail', 'Could not copy');
            }
            clearTimeout(timer);
            timer = setTimeout(() => show('copy', label), 1800);
        });
    }

    // Shows the newest message from its first line: a long answer is read from the top, a short one ends up at the bottom
    function showNewest() {
        const last = log.querySelector('.chat-msg:last-child');
        if (last) log.scrollTop += last.getBoundingClientRect().top - log.getBoundingClientRect().top - 10;
    }

    // The line under a message: who asked and when, or the model, how long it took and when it was done; and the buttons
    const clock = at => at && new Date(at).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
    const spent = ms => (!ms && ms !== 0 ? '' : ms < 59950 ? `${(ms / 1000).toFixed(1)} s` : `${Math.floor(Math.round(ms / 1000) / 60)} min ${Math.round(ms / 1000) % 60} s`);
    function foot(bubble, facts, ...buttons) {
        bubble.querySelector('.chat-foot')?.remove();
        const line = document.createElement('div');
        line.className = 'chat-foot';
        const text = document.createElement('small');
        text.textContent = facts.filter(Boolean).join(' · ');
        line.append(text, ...buttons.filter(Boolean));
        bubble.append(line);
    }
    function footOfQuestion(bubble, { content, by, at }) {
        foot(bubble, [by, clock(at)], copyButton('Copy this question', content), form && iconButton('rerun', 'Ask again', () => {
            if (busy) return;
            if (bubble.classList.contains('is-failed')) { bubble.nextElementSibling?.remove(); bubble.remove(); } // with its error
            ask(content);
        }));
    }

    // Under an answer: the AI's own top 3, dangers and roughies, given with it while the race was open
    function picked(bubble, { picks, dangers, roughies }) {
        if (!picks) return;
        const line = document.createElement('p');
        line.className = 'chat-picks';
        [['AI picks', picks], ['Dangers', dangers], ['Roughies', roughies]].forEach(([what, numbers]) => {
            if (!numbers?.length) return;
            const part = document.createElement('span');
            part.append(`${what} `, ...numbers.map(n => {
                const number = document.createElement('b');
                number.className = 'tk-num';
                number.textContent = n;
                return number;
            }));
            line.append(part, ' ');
        });
        bubble.append(line);
    }

    /** @param m { role, content, at, by of a question; model, took (ms), picks, dangers and roughies of an answer } */
    function add(m) {
        const div = document.createElement('div');
        div.className = `chat-msg chat-msg-${m.role === 'user' ? 'user' : 'bot'}`;
        if (m.role === 'user') {
            div.textContent = m.content;
            footOfQuestion(div, m);
        } else {
            const body = md(m.content);
            div.appendChild(body);
            picked(div, m);
            foot(div, [m.model, spent(m.took), clock(m.at)], copyButton('Copy this answer', m.content, () => body.innerHTML));
        }
        log.appendChild(div);
        showNewest();
        return div;
    }

    function addNote(text, cls) {
        const div = document.createElement('div');
        div.className = `chat-msg chat-msg-bot ${cls}`;
        div.textContent = text;
        log.appendChild(div);
        showNewest();
        return div;
    }
    const addError = message => addNote(message, 'chat-msg-error');

    function render() {
        log.querySelectorAll('.chat-msg:not(.chat-hello)').forEach(n => n.remove());
        history.forEach(add);
        if (suggest) suggest.hidden = history.length > 0;
    }

    // --- Waiting ---
    // What is being waited for: an 'answer', or the saved 'chat' of a race. Another race or a new conversation takes its place, so
    // what comes in after that is not shown where it does not belong
    let busy = null;
    const changed = () => { if (dock) Puntino.formGuide?.chatChanged(); }; // the form guide shows the AI's picks too
    function start(what) {
        panel.classList.add('is-busy');
        busy = { what };
        changed();
        return busy;
    }
    function stop(mine) {
        if (mine !== busy) return;
        busy = null;
        panel.classList.remove('is-busy');
        changed();
    }

    async function request(url, options = {}) {
        const res = await fetch(url, { ...options, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...options.headers } });
        let data = {};
        try { data = await res.json(); } catch { /* not JSON */ }
        if (data.error) throw Object.assign(new Error(data.error), { said: true }); // by the app, so this is the reply
        if (!res.ok) throw new Error(`HTTP ${res.status}`);
        return data;
    }
    const replyTo = asked => request(`${ANSWER_URL}?${new URLSearchParams({ id: asked.id })}`);

    // The reply to a question. A phone cuts the connection when another app is in front, but the server goes on and keeps its reply:
    // it is asked for when the connection broke, when the page is in view again, and when the page was opened anew (sent = null)
    function reply(asked, sent) {
        return new Promise((resolve, reject) => {
            let timer, looking = false, ended = false, unknown = 0;
            const end = (how, what) => {
                ended = true;
                clearTimeout(timer);
                document.removeEventListener('visibilitychange', back);
                how(what);
            };
            async function look() {
                if (looking || ended) return;
                looking = true;
                clearTimeout(timer);
                try {
                    const data = await replyTo(asked);
                    if (ended) return;
                    if (data.answer !== undefined) return end(resolve, data);
                    unknown = data.running ? 0 : unknown + 1;
                } catch (err) {
                    if (ended) return;
                    if (err.said) return end(reject, err);
                    // no connection yet: try again
                } finally {
                    looking = false;
                }
                if (unknown >= (sent ? 15 : 3)) return end(reject, new Error('The question did not reach the server. Ask it again.')); // while it is being sent it may still get there
                if (Date.now() - Date.parse(asked.at) > LONGEST) return end(reject, new Error('No answer came. Ask it again.'));
                timer = setTimeout(look, 2000);
            }
            const back = () => { if (!document.hidden) look(); };
            document.addEventListener('visibilitychange', back);
            if (!sent) return look();
            sent.then(data => { if (!ended) end(resolve, data); }, err => {
                if (ended) return;
                if (err.said) return end(reject, err);
                sent = null;
                look();
            });
        });
    }

    // --- The panel ---
    const isOpen = () => box.classList.contains('is-open');
    function toggle(open) {
        if (dock) {
            (open ? box : dock).append(panel);
            panel.classList.toggle('is-docked', !open);
            panel.setAttribute('role', open ? 'dialog' : 'region');
        }
        panel.hidden = !open && !dock;
        openBtn.setAttribute('aria-expanded', String(open));
        box.classList.toggle('is-open', open);
        showNewest();
        if (open) input?.focus();
    }

    openBtn.addEventListener('click', () => toggle(!isOpen()));
    document.getElementById('chatClose').addEventListener('click', () => { toggle(false); openBtn.focus(); });
    panel.addEventListener('keydown', e => { if (e.key === 'Escape' && isOpen()) { toggle(false); openBtn.focus(); } });
    document.getElementById('chatClear')?.addEventListener('click', () => {
        stop(busy);
        waiting.clear(waiting.key());
        history = [];
        save();
        render();
        input?.focus();
    });

    // The saved chat of a race: when it is opened, and again when the page is refreshed, for what others asked since
    async function load(id) {
        if (id !== race) {
            race    = id;
            history = [];
            render();
        } else if (busy) return;
        const mine = start('chat');
        try {
            // A question that was being answered when the page was left. Once it is done the chat below has it
            const asked = waiting.get();
            const state = asked && await replyTo(asked).then(data => (data.answer === undefined ? 'open' : 'done'), err => (err.said ? 'failed' : 'open'));
            const data  = await request(`${RACE_URL}?${new URLSearchParams({ id })}`);
            if (mine !== busy) return;
            history = data.messages;
            if (!data.saving) about.textContent = 'Not saved yet: an admin needs to run the new migrations under System → Migrations';
            render();
            if (state === 'done' && data.saving) waiting.clear(waiting.key());
            else if (asked) return follow(asked, null);
        } catch (err) {
            console.error('[Chat Error]', err);
            if (mine === busy) addError(`The saved chat could not be loaded: ${err.message}`);
        } finally {
            stop(mine);
        }
    }

    // The page as the assistant sees it: its visible text without the chat itself, nav or scripts
    function pageInfo() {
        const info = { url: location.pathname + location.search, title: document.title.replace(/\s*·\s*Puntino\s*$/, '') };
        if (!SHARE) return info;
        const all = dock && Puntino.formGuide?.text();
        if (all) return { ...info, text: all };
        const main = document.querySelector('main.page');
        if (!main) return info;
        const copy = main.cloneNode(true);
        copy.querySelectorAll('script, style, noscript, template, svg, [hidden], [aria-hidden="true"], [data-chat-ignore], input, textarea, select')
            .forEach(n => n.remove());
        // Inputs: keep what a field shows (filters, dates), never passwords
        const fields = [...main.querySelectorAll('input:not([type=password]):not([type=hidden]), select, textarea')]
            .map(f => {
                const label = f.labels?.[0]?.textContent.trim() || f.getAttribute('aria-label') || f.name || '';
                const value = f.tagName === 'SELECT' ? f.selectedOptions[0]?.textContent.trim() : (f.type === 'checkbox' || f.type === 'radio' ? (f.checked ? 'on' : '') : f.value);
                return value ? `${label}: ${value}` : '';
            }).filter(Boolean);
        const text = (copy.innerText || copy.textContent || '').replace(/[ \t]+/g, ' ').replace(/\n\s*\n+/g, '\n').trim();
        info.text = (fields.length ? 'Fields: ' + fields.join('; ') + '\n' : '') + text;
        return info;
    }

    // --- Asking ---
    async function ask(question) {
        question = question.trim();
        if (!question || busy || !form) return;
        if (dock && !race) return addError('Open a race first.');

        const page  = pageInfo();
        const asked = { // its id: letters and digits, made here because crypto.randomUUID() needs https
            id: Date.now().toString(36) + Array.from(crypto.getRandomValues(new Uint8Array(12)), n => (n % 36).toString(36)).join(''),
            question, page: page.title, at: new Date().toISOString(),
        };
        waiting.set(asked);
        await follow(asked, request(CHAT_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...Puntino.csrfHeaders() },
            body: JSON.stringify({ id: asked.id, question, history: history.slice(-HISTORY), page, ...(race && { race }) }),
        }));
    }

    // Shows a question and waits for its answer. sent = the request it went with; null = it was asked before the page was opened
    async function follow(asked, sent) {
        const mine = start('answer'), key = waiting.key();
        if (suggest) suggest.hidden = true;
        const question = { role: 'user', content: asked.question, page: asked.page, at: asked.at };
        const bubble   = add(question);
        const wait     = addNote('', 'chat-msg-wait');
        wait.innerHTML = '<span class="chat-dots"><i></i><i></i><i></i></span>';
        showNewest();

        try {
            const data = await reply(asked, sent);
            waiting.clear(key);
            if (mine !== busy) return; // another race is shown: this one has it saved
            if (!sent && data.saved) { // as it was saved, with what others asked meanwhile
                stop(mine);
                return load(race);
            }
            wait.remove();
            const { by, ...picks } = data.saved || {};
            question.by = by;
            footOfQuestion(bubble, question);
            const answer = { role: 'assistant', content: data.answer, model: data.model, took: data.took, at: data.at, ...picks };
            add(answer);
            history.push(question, answer);
            save();
            if (data.saved === null) addError('This answer could not be saved: it is gone once you leave the page.');
        } catch (err) {
            console.error('[Chat Error]', err);
            waiting.clear(key);
            if (mine !== busy) return;
            wait.remove();
            bubble.classList.add('is-failed');
            addError(err.message);
        } finally {
            const here = mine === busy && sent && (isOpen() || panel.contains(document.activeElement)); // not when the user went on reading the page
            stop(mine);
            if (here) input?.focus({ preventScroll: true });
        }
    }

    form?.addEventListener('submit', e => {
        e.preventDefault();
        if (busy) return; // what was typed stays
        const q = input.value;
        input.value = '';
        input.style.height = '';
        ask(q);
    });
    input?.addEventListener('keydown', e => {
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); }
    });
    input?.addEventListener('input', () => {
        input.style.height = 'auto';
        input.style.height = Math.min(input.scrollHeight, 120) + 'px';
    });
    suggest?.addEventListener('click', e => {
        const b = e.target.closest('button');
        if (b) ask(b.textContent);
    });

    Puntino.chat = dock && { load, ask, canAsk: !!form, messages: () => history, waiting: () => busy?.what };
    if (dock) toggle(false);
    render();
    if (dock && Puntino.formGuide?.raceId()) load(Puntino.formGuide.raceId()); // opened before this script was here
    else if (!dock && waiting.get()) follow(waiting.get(), null); // asked on the page before this one
})();
