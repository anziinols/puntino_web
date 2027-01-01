/**
 * The AI chat on every page (app/Views/templates/chat_widget.php, Chat controller).
 * A floating button opens a side panel. Each question is posted to chat with the last messages and the page:
 * its URL, title and visible text (not on admin pages), so the assistant can answer about what is on screen.
 * The server lets the model read the racing feed through tools. The conversation is kept in
 * sessionStorage, across pages, for the browser tab.
 * The form guide has a chat of its own for every race, saved on the server with the race. There the panel is part of the page
 * (#chatDock) until the button opens it beside the page, form_guide.js says which race is shown (Puntino.chat.load()), and the
 * assistant gets everything about it, also what is folded in (Puntino.formGuide.text()).
 * Answers are Markdown, shown as HTML with marked and DOMPurify (public/js/lib), each with a Copy button.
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
    const URL_    = box.dataset.chatUrl;
    const SHARE   = box.dataset.sharePage === '1';
    const KEY     = 'puntino.chat';
    const HISTORY = 10;

    let race    = null; // on the form guide: the id of the race whose chat is shown
    let history = [];
    if (!dock) { try { history = JSON.parse(sessionStorage.getItem(KEY) || '[]'); } catch { history = []; } }
    const save = () => { if (dock) return; try { sessionStorage.setItem(KEY, JSON.stringify(history.slice(-40))); } catch { /* storage full or off */ } };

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

    function copyButton(text, body) {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'chat-copy';
        b.title = 'Copy this answer';
        b.textContent = 'Copy';
        let timer;
        b.addEventListener('click', async () => {
            try {
                await Puntino.copy(text, body.innerHTML); // its Markdown for plain text fields
                b.textContent = 'Copied ✓';
            } catch (err) {
                console.error('[Chat Error]', err);
                b.textContent = 'Could not copy';
            }
            clearTimeout(timer);
            timer = setTimeout(() => { b.textContent = 'Copy'; }, 1800);
        });
        return b;
    }

    // Shows the newest message from its first line: a long answer is read from the top, a short one ends up at the bottom
    function showNewest() {
        const last = log.querySelector('.chat-msg:last-child');
        if (last) log.scrollTop += last.getBoundingClientRect().top - log.getBoundingClientRect().top - 10;
    }

    // Under a saved question: who asked it, and when
    function signed(bubble, { by, at }) {
        if (!at) return;
        const line = document.createElement('small');
        line.className = 'chat-by';
        line.textContent = [by, new Date(at).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })].filter(Boolean).join(' · ');
        bubble.append(line);
    }

    function add(role, text, by = {}) {
        const div = document.createElement('div');
        div.className = `chat-msg chat-msg-${role === 'user' ? 'user' : 'bot'}`;
        if (role === 'user') {
            div.textContent = text;
            signed(div, by);
        } else {
            const body = md(text);
            div.appendChild(body);
            if (text) div.appendChild(copyButton(text, body));
        }
        log.appendChild(div);
        showNewest();
        return div;
    }

    function addError(message) {
        const div = add('bot', '');
        div.classList.add('chat-msg-error');
        div.textContent = message;
        showNewest();
    }

    function render() {
        log.querySelectorAll('.chat-msg:not(.chat-hello)').forEach(n => n.remove());
        history.forEach(m => add(m.role, m.content, m));
        if (suggest) suggest.hidden = history.length > 0;
    }

    // What is being waited for: an answer, or the saved chat of a race. Another race or a new conversation takes its place, so
    // what comes in after that is not shown where it does not belong
    let busy = null;
    function start() {
        form?.classList.add('is-busy');
        return busy = {};
    }
    function stop(mine) {
        if (mine !== busy) return;
        busy = null;
        form?.classList.remove('is-busy');
    }

    async function request(url, options = {}) {
        const res = await fetch(url, { ...options, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...options.headers } });
        let data = {};
        try { data = await res.json(); } catch { /* not JSON */ }
        if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
        return data;
    }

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
        const mine = start();
        try {
            const data = await request(`${box.dataset.raceUrl}?${new URLSearchParams({ id })}`);
            if (mine !== busy) return;
            history = data.messages;
            if (!data.saving) about.textContent = 'Not saved yet: an admin needs to run the new migration under System → Migrations';
            render();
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

    async function ask(question) {
        question = question.trim();
        if (!question || busy || !form) return;
        if (dock && !race) return addError('Open a race first.');
        const mine = start(), asked = race;
        if (suggest) suggest.hidden = true;

        const earlier = history.slice(-HISTORY);
        const page = pageInfo();
        const bubble = add('user', question);
        history.push({ role: 'user', content: question, page: page.title });
        save();
        const wait = add('bot', '');
        wait.innerHTML = '<span class="chat-dots"><i></i><i></i><i></i></span>';
        showNewest();

        try {
            const data = await request(URL_, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', ...Puntino.csrfHeaders() },
                body: JSON.stringify({ question, history: earlier, page, ...(asked && { race: asked }) }),
            });
            if (mine !== busy) {
                if (asked && asked === race) load(asked); // left and opened again meanwhile: it is saved there now
                return;
            }
            wait.remove();
            if (data.saved) {
                Object.assign(history.at(-1), data.saved);
                signed(bubble, data.saved);
            }
            add('bot', data.answer);
            history.push({ role: 'assistant', content: data.answer });
            save();
            if (data.saved === null) addError('This answer could not be saved: it is gone once you leave the page.');
        } catch (err) {
            console.error('[Chat Error]', err);
            if (mine !== busy) return;
            wait.remove();
            addError(err.message);
            history.pop();          // the unanswered question is not sent again as context
            save();
        } finally {
            const here = mine === busy && (isOpen() || panel.contains(document.activeElement)); // not when the user went on reading the page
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

    Puntino.chat = dock && { load, messages: () => history };
    if (dock) toggle(false);
    render();
    if (dock && Puntino.formGuide?.raceId()) load(Puntino.formGuide.raceId()); // opened before this script was here
})();
