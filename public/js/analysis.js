/**
 * Analysis page (app/Views/analysis_report_index.php).
 * - Filters: a plain GET form, submitted as soon as a field changes.
 * - Profile tabs: All / Thoroughbred / Greyhound / Harness.
 * - Pending races: asks the server to check them for results a few at a time,
 *   then reloads so the new results are counted.
 */
(() => {
    const root = document.getElementById('analysis');
    if (!root) return;

    // --- Filters ---
    const form = document.getElementById('anFilters');
    form?.addEventListener('change', () => form.submit());

    // --- Profile tabs ---
    const tabs = [...root.querySelectorAll('[data-profile]')];
    tabs.forEach(tab => tab.addEventListener('click', () => {
        tabs.forEach(t => t.setAttribute('aria-selected', String(t === tab)));
        root.querySelectorAll('[data-profile-panel]').forEach(p => { p.hidden = p.dataset.profilePanel !== tab.dataset.profile; });
    }));

    // --- Settle pending races ---
    const box  = document.getElementById('settleBox');
    const text = document.getElementById('settleText');
    const URL_ = root.dataset.settleUrl;

    async function settle() {
        let settled = 0;
        for (let round = 0; round < 20; round++) { // safety cap: 20 × a few races
            let data;
            try {
                const res = await fetch(URL_, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...Puntino.csrfHeaders() },
                });
                data = await res.json();
                if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
            } catch (err) {
                console.error('[Analysis Error]', err);
                text.textContent = `Could not check results: ${err.message}`;
                box.querySelector('.ai-spinner')?.remove();
                return;
            }
            settled += data.settled;
            if (data.remaining === 0 || data.checked === 0) break;
            text.textContent = `Checking results… ${data.remaining} race${data.remaining === 1 ? '' : 's'} to go.`;
        }

        if (settled > 0) {
            text.textContent = `${settled} new result${settled === 1 ? '' : 's'} found. Updating…`;
            location.reload();
        } else {
            box.hidden = true; // nothing new: races still to run are checked again on a later visit
        }
    }

    if (Number(root.dataset.pending) > 0 && box) settle();
})();

/**
 * Chat about the Analysis page: a floating button opens a side panel. Each question is posted to
 * analysis/chat with the page's filters and the last messages; the server rebuilds the same figures
 * and asks the AI. The conversation is kept in sessionStorage per set of filters.
 * Optionally one race with a saved analysis is tagged (# button, or "Ask" in the race table): its id is sent
 * with each question until the tag is removed, and the server adds that race's full data.
 */
(() => {
    const box = document.getElementById('anChat');
    if (!box) return;

    const panel   = document.getElementById('anChatPanel');
    const openBtn = document.getElementById('anChatOpen');
    const log     = document.getElementById('anChatLog');
    const form    = document.getElementById('anChatForm');
    const input   = document.getElementById('anChatInput');
    const suggest = document.getElementById('anChatSuggest');
    const URL_    = box.dataset.chatUrl;
    const filters = JSON.parse(box.dataset.filters || '{}');
    const KEY     = 'puntino.analysisChat.' + JSON.stringify(filters);
    const HISTORY = 10;
    const tagBox    = document.getElementById('anChatTag');
    const tagLabel  = document.getElementById('anChatTagLabel');
    const tagBtn    = document.getElementById('anChatTagBtn');
    const picker    = document.getElementById('anChatPicker');
    const pickSearch = document.getElementById('anChatPickerSearch');
    const pickList  = document.getElementById('anChatPickerList');
    let tag = null;   // { id, label } of the tagged race, or null

    let history = [];
    try { history = JSON.parse(sessionStorage.getItem(KEY) || '[]'); } catch { history = []; }
    const save = () => { try { sessionStorage.setItem(KEY, JSON.stringify(history.slice(-40))); } catch { /* storage full or off */ } };

    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // Small Markdown subset for answers: bold, italics, code, bullet/numbered lists, tables, paragraphs.
    function md(text) {
        const inline = s => esc(s)
            .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
            .replace(/(^|[^*])\*([^*\s][^*]*?)\*(?!\*)/g, '$1<em>$2</em>')
            .replace(/`([^`]+)`/g, '<code>$1</code>');
        const out = [];
        const lines = String(text).replace(/\r/g, '').split('\n');
        for (let i = 0; i < lines.length; i++) {
            const line = lines[i];
            if (/^\s*\|.*\|\s*$/.test(line)) {                       // table block
                const rows = [];
                while (i < lines.length && /^\s*\|.*\|\s*$/.test(lines[i])) rows.push(lines[i++]);
                i--;
                const cells = r => r.trim().replace(/^\||\|$/g, '').split('|').map(c => c.trim());
                const body  = rows.filter(r => !/^\s*\|?\s*:?-{2,}/.test(r));
                const [head, ...rest] = body;
                out.push('<div class="an-msg-table"><table><thead><tr>' + cells(head).map(c => `<th>${inline(c)}</th>`).join('')
                    + '</tr></thead><tbody>' + rest.map(r => '<tr>' + cells(r).map(c => `<td>${inline(c)}</td>`).join('') + '</tr>').join('')
                    + '</tbody></table></div>');
            } else if (/^\s*([-*•]|\d+[.)])\s+/.test(line)) {          // list block
                const ordered = /^\s*\d/.test(line);
                const items = [];
                while (i < lines.length && /^\s*([-*•]|\d+[.)])\s+/.test(lines[i])) items.push(lines[i++].replace(/^\s*([-*•]|\d+[.)])\s+/, ''));
                i--;
                const tag = ordered ? 'ol' : 'ul';
                out.push(`<${tag}>` + items.map(t => `<li>${inline(t)}</li>`).join('') + `</${tag}>`);
            } else if (/^#{1,6}\s+/.test(line)) {
                out.push(`<p><strong>${inline(line.replace(/^#{1,6}\s+/, ''))}</strong></p>`);
            } else if (line.trim() !== '') {
                out.push(`<p>${inline(line)}</p>`);
            }
        }
        return out.join('');
    }

    function add(role, text, extra = '', race = null) {
        const div = document.createElement('div');
        div.className = `an-msg an-msg-${role === 'user' ? 'user' : 'bot'} ${extra}`.trim();
        if (role === 'user') {
            if (race) {
                const t = document.createElement('span');
                t.className = 'an-msg-tag';
                t.textContent = '# ' + race;
                div.appendChild(t);
            }
            div.appendChild(document.createTextNode(text));
        } else {
            div.innerHTML = md(text);
        }
        log.appendChild(div);
        log.scrollTop = log.scrollHeight;
        return div;
    }

    function render() {
        log.querySelectorAll('.an-msg-restored').forEach(n => n.remove());
        history.forEach(m => add(m.role, m.content, 'an-msg-restored', m.race || null));
        if (suggest) suggest.hidden = history.length > 0;
    }

    function toggle(open) {
        panel.hidden = !open;
        openBtn.setAttribute('aria-expanded', String(open));
        box.classList.toggle('is-open', open);
        if (open) { log.scrollTop = log.scrollHeight; input?.focus(); }
    }

    openBtn.addEventListener('click', () => toggle(panel.hidden));
    document.getElementById('anChatClose').addEventListener('click', () => { toggle(false); openBtn.focus(); });
    panel.addEventListener('keydown', e => { if (e.key === 'Escape') { toggle(false); openBtn.focus(); } });
    document.getElementById('anChatClear').addEventListener('click', () => {
        history = [];
        save();
        render();
        input?.focus();
    });

    let busy = false;
    async function ask(question) {
        question = question.trim();
        if (!question || busy || !form) return;
        busy = true;
        form.classList.add('is-busy');
        if (suggest) suggest.hidden = true;

        const earlier = history.slice(-HISTORY);
        const race = tag;
        add('user', question, 'an-msg-restored', race?.label);
        history.push({ role: 'user', content: question, ...(race ? { race: race.label } : {}) });
        save();
        const wait = add('bot', '', 'an-msg-wait');
        wait.innerHTML = '<span class="an-dots"><i></i><i></i><i></i></span>';

        try {
            const res = await fetch(URL_, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...Puntino.csrfHeaders() },
                body: JSON.stringify({ question, history: earlier, filters, race: race?.id || '' }),
            });
            let data = {};
            try { data = await res.json(); } catch { /* not JSON */ }
            if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
            wait.remove();
            add('bot', data.answer, 'an-msg-restored');
            history.push({ role: 'assistant', content: data.answer });
            save();
        } catch (err) {
            console.error('[Analysis Chat Error]', err);
            wait.className = 'an-msg an-msg-bot an-msg-error';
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
        pickList.innerHTML = '<li class="an-pick-note">Loading…</li>';
        try {
            const res  = await fetch(`${picker.dataset.racesUrl}?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            const data = await res.json();
            if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
            if (seq !== loadSeq) return;       // a newer search is on its way
            pickList.innerHTML = data.races.length
                ? data.races.map(r => `<li><button type="button" role="option" data-id="${esc(r.id)}" data-label="${esc(r.label)}">`
                    + `<span>${esc(r.label)}</span><small>${esc([r.type, r.status, r.model].filter(Boolean).join(' · '))}</small></button></li>`).join('')
                : `<li class="an-pick-note">${q ? 'No saved analyses match.' : 'No saved analyses yet.'}</li>`;
        } catch (err) {
            console.error('[Analysis Chat Error]', err);
            if (seq === loadSeq) pickList.innerHTML = `<li class="an-pick-note">Could not load races: ${esc(err.message)}</li>`;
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
    document.getElementById('anChatTagRemove')?.addEventListener('click', () => { setTag(null); input?.focus(); });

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
