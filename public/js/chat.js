/**
 * The AI chat on every page (app/Views/templates/chat_widget.php, Chat controller).
 * A floating button opens a side panel. Each question is posted to chat with the last messages and the page:
 * its URL, title and visible text (not on admin pages), so the assistant can answer about what is on screen.
 * The server lets the model read the user's racing data through tools. The conversation is kept in
 * sessionStorage, across pages, for the browser tab.
 * Optionally one race with a saved analysis is tagged (# button, or any [data-chat-race] button such as
 * "Ask" on the Analysis page): its id is sent with each question until the tag is removed.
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
    const URL_    = box.dataset.chatUrl;
    const SHARE   = box.dataset.sharePage === '1';
    const KEY     = 'puntino.chat';
    const PAGE_CHARS = 15000;
    const HISTORY = 10;
    const tagBox    = document.getElementById('chatTag');
    const tagLabel  = document.getElementById('chatTagLabel');
    const tagBtn    = document.getElementById('chatTagBtn');
    const picker    = document.getElementById('chatPicker');
    const pickSearch = document.getElementById('chatPickerSearch');
    const pickList  = document.getElementById('chatPickerList');
    let tag = null;   // { id, label } of the tagged race, or null

    let history = [];
    try { history = JSON.parse(sessionStorage.getItem(KEY) || '[]'); } catch { history = []; }
    const save = () => { try { sessionStorage.setItem(KEY, JSON.stringify(history.slice(-40))); } catch { /* storage full or off */ } };

    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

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

    // Copies an answer: formatted for Word or email, its Markdown for plain text fields
    async function copyAnswer(text, html) {
        if (navigator.clipboard && window.ClipboardItem) {
            try {
                await navigator.clipboard.write([new ClipboardItem({
                    'text/plain': new Blob([text], { type: 'text/plain' }),
                    'text/html': new Blob([html], { type: 'text/html' }),
                })]);
                return;
            } catch { /* refused: use the copy command below */ }
        }
        // navigator.clipboard only exists on https or localhost, not on a plain http address
        const onCopy = e => {
            e.preventDefault();
            e.stopImmediatePropagation();
            e.clipboardData.setData('text/plain', text);
            e.clipboardData.setData('text/html', html);
        };
        document.addEventListener('copy', onCopy, true);
        try {
            if (!document.execCommand('copy')) throw new Error('Copy was refused by the browser');
        } finally {
            document.removeEventListener('copy', onCopy, true);
        }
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
                await copyAnswer(text, body.innerHTML);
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

    function add(role, text, extra = '', race = null) {
        const div = document.createElement('div');
        div.className = `chat-msg chat-msg-${role === 'user' ? 'user' : 'bot'} ${extra}`.trim();
        if (role === 'user') {
            if (race) {
                const t = document.createElement('span');
                t.className = 'chat-msg-tag';
                t.textContent = '# ' + race;
                div.appendChild(t);
            }
            div.appendChild(document.createTextNode(text));
        } else {
            const body = md(text);
            div.appendChild(body);
            if (text) div.appendChild(copyButton(text, body));
        }
        log.appendChild(div);
        showNewest();
        return div;
    }

    function render() {
        log.querySelectorAll('.chat-msg-restored').forEach(n => n.remove());
        history.forEach(m => add(m.role, m.content, 'chat-msg-restored', m.race || null));
        if (suggest) suggest.hidden = history.length > 0;
    }

    function toggle(open) {
        panel.hidden = !open;
        openBtn.setAttribute('aria-expanded', String(open));
        box.classList.toggle('is-open', open);
        if (open) { showNewest(); input?.focus(); }
    }

    openBtn.addEventListener('click', () => toggle(panel.hidden));
    document.getElementById('chatClose').addEventListener('click', () => { toggle(false); openBtn.focus(); });
    panel.addEventListener('keydown', e => { if (e.key === 'Escape') { toggle(false); openBtn.focus(); } });
    document.getElementById('chatClear').addEventListener('click', () => {
        history = [];
        save();
        render();
        input?.focus();
    });

    // The page as the assistant sees it: its visible text without the chat itself, nav or scripts
    function pageInfo() {
        const info = { url: location.pathname + location.search, title: document.title.replace(/\s*·\s*Puntino\s*$/, '') };
        if (!SHARE) return info;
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
        info.text = ((fields.length ? 'Fields: ' + fields.join('; ') + '\n' : '') + text).slice(0, PAGE_CHARS);
        return info;
    }

    let busy = false;
    async function ask(question) {
        question = question.trim();
        if (!question || busy || !form) return;
        busy = true;
        form.classList.add('is-busy');
        if (suggest) suggest.hidden = true;

        const earlier = history.slice(-HISTORY);
        const race = tag;
        const page = pageInfo();
        add('user', question, 'chat-msg-restored', race?.label);
        history.push({ role: 'user', content: question, page: page.title, ...(race ? { race: race.label } : {}) });
        save();
        const wait = add('bot', '', 'chat-msg-wait');
        wait.innerHTML = '<span class="chat-dots"><i></i><i></i><i></i></span>';

        try {
            const res = await fetch(URL_, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...Puntino.csrfHeaders() },
                body: JSON.stringify({ question, history: earlier, page, race: race?.id || '' }),
            });
            let data = {};
            try { data = await res.json(); } catch { /* not JSON */ }
            if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
            wait.remove();
            add('bot', data.answer, 'chat-msg-restored');
            history.push({ role: 'assistant', content: data.answer });
            save();
        } catch (err) {
            console.error('[Chat Error]', err);
            wait.className = 'chat-msg chat-msg-bot chat-msg-error';
            wait.textContent = err.message;
            history.pop();          // the unanswered question is not sent again as context
            save();
        } finally {
            busy = false;
            form.classList.remove('is-busy');
            input?.focus();
        }
    }

    form?.addEventListener('submit', e => {
        e.preventDefault();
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

    // --- Tagging a race (optional) ---
    function setTag(next) {
        tag = next;
        if (!tagBox) return;
        tagBox.hidden = !tag;
        tagLabel.textContent = tag ? tag.label : '';
        tagBtn?.classList.toggle('is-on', !!tag);
        try { tag ? sessionStorage.setItem(KEY + '.tag', JSON.stringify(tag)) : sessionStorage.removeItem(KEY + '.tag'); } catch { /* ignore */ }
    }

    function showPicker(open) {
        if (!picker) return;
        picker.hidden = !open;
        tagBtn?.setAttribute('aria-expanded', String(open));
        if (open) { pickSearch.value = ''; loadRaces(''); pickSearch.focus(); }
    }

    let loadSeq = 0;
    async function loadRaces(q) {
        const seq = ++loadSeq;
        pickList.innerHTML = '<li class="chat-pick-note">Loading…</li>';
        try {
            const res  = await fetch(`${picker.dataset.racesUrl}?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            const data = await res.json();
            if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
            if (seq !== loadSeq) return;       // a newer search is on its way
            pickList.innerHTML = data.races.length
                ? data.races.map(r => `<li><button type="button" role="option" data-id="${esc(r.id)}" data-label="${esc(r.label)}">`
                    + `<span>${esc(r.label)}</span><small>${esc([r.type, r.status, r.model].filter(Boolean).join(' · '))}</small></button></li>`).join('')
                : `<li class="chat-pick-note">${q ? 'No saved analyses match.' : 'No saved analyses yet.'}</li>`;
        } catch (err) {
            console.error('[Chat Error]', err);
            if (seq === loadSeq) pickList.innerHTML = `<li class="chat-pick-note">Could not load races: ${esc(err.message)}</li>`;
        }
    }

    let searchTimer;
    pickSearch?.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => loadRaces(pickSearch.value.trim()), 250);
    });
    pickSearch?.addEventListener('keydown', e => {
        if (e.key === 'Escape') { e.stopPropagation(); showPicker(false); tagBtn.focus(); }
        if (e.key === 'ArrowDown') { e.preventDefault(); pickList.querySelector('button')?.focus(); }
    });
    pickList?.addEventListener('keydown', e => {
        const b = e.target.closest('button');
        if (!b) return;
        const items = [...pickList.querySelectorAll('button')];
        const i = items.indexOf(b);
        if (e.key === 'ArrowDown') { e.preventDefault(); items[i + 1]?.focus(); }
        if (e.key === 'ArrowUp') { e.preventDefault(); (items[i - 1] || pickSearch).focus(); }
        if (e.key === 'Escape') { e.stopPropagation(); showPicker(false); tagBtn.focus(); }
    });
    pickList?.addEventListener('click', e => {
        const b = e.target.closest('button[data-id]');
        if (!b) return;
        setTag({ id: b.dataset.id, label: b.dataset.label });
        showPicker(false);
        input?.focus();
    });
    tagBtn?.addEventListener('click', () => showPicker(picker.hidden));
    document.getElementById('chatTagRemove')?.addEventListener('click', () => { setTag(null); input?.focus(); });

    // "Ask" in the race-by-race table: tag that race and open the chat
    document.addEventListener('click', e => {
        const b = e.target.closest('[data-chat-race]');
        if (!b) return;
        setTag({ id: b.dataset.chatRace, label: b.dataset.chatLabel });
        showPicker(false);
        toggle(true);
    });

    try { const saved = JSON.parse(sessionStorage.getItem(KEY + '.tag') || 'null'); if (saved?.id) setTag(saved); } catch { /* ignore */ }
    render();
})();
