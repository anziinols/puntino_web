/**
 * The bell in the top bar. Loaded once in the layout <head> like app.js, because that swaps the <body> (bell
 * included) without a reload: everything here looks the bell up when it is needed, and the layout calls
 * Puntino.bell.mount() after each new one.
 */
(() => {
    const CHECK_MS = 60000; // the server checks at most once a minute per user anyway
    const bell = () => document.getElementById('bell');
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const when = iso => new Date(iso).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
    let timer = 0;

    async function call(path, payload) {
        const res = await fetch(bell().dataset.url + path, {
            method: payload ? 'POST' : 'GET',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
                ...(payload ? { 'Content-Type': 'application/json', ...Puntino.csrfHeaders() } : {}) },
            ...(payload ? { body: JSON.stringify(payload), keepalive: true } : {}), // finishes even when a link leaves the page
        });
        if (!res.ok) throw new Error(`HTTP ${res.status}`);
        const data = await res.json(); // signed out: the sign-in page, not JSON
        render(data);
        return data;
    }

    function render(data) {
        const root = bell();
        if (!root) return;
        const badge = root.querySelector('.bell-count');
        badge.hidden = data.unread === 0;
        badge.textContent = data.unread > 9 ? '9+' : data.unread;
        root.querySelector('.bell-btn').setAttribute('aria-label', data.unread ? `Notifications, ${data.unread} unread` : 'Notifications');
        root.querySelector('[data-read-all]').hidden = data.unread === 0;
        root.querySelector('.bell-list').innerHTML = data.items.length ? data.items.map(n => `
            <li><a class="bell-item${n.unread ? ' is-unread' : ''}" href="${esc(n.url || '#')}" data-id="${esc(n.id)}">
                <b>${esc(n.title)}</b>
                <span>${esc(n.expired ? 'The start time of this race has passed.' : n.body)}</span>
                <small>${esc(when(n.at))}</small></a></li>`).join('')
            : '<li class="bell-empty">No notifications yet. You will be told here when odds come in for a race you analysed without any.</li>';
    }

    async function check() {
        if (!bell() || document.hidden) return;
        try {
            const data = await call('/check', {});
            data.added.forEach(title => Puntino.notify(`${title}. Open the bell to view the odds.`));
        } catch (err) {
            console.warn('[Puntino] notifications', err); // tried again in a minute
        }
    }

    function setOpen(open) {
        const root = bell();
        if (!root) return;
        root.querySelector('.bell-panel').hidden = !open;
        root.querySelector('.bell-btn').setAttribute('aria-expanded', String(open));
    }

    document.addEventListener('click', e => {
        const root = bell();
        if (!root) return;
        const item = e.target.closest('.bell-item');
        if (e.target.closest('.bell-btn')) setOpen(root.querySelector('.bell-panel').hidden);
        else if (e.target.closest('[data-read-all]')) call('/read', {}).catch(err => Puntino.showError(`Could not mark them read: ${err.message}`));
        else if (item) call('/read', { id: item.dataset.id }).catch(() => {}); // the link opens the race meanwhile
        else if (!e.target.closest('#bell')) setOpen(false);
    });
    document.addEventListener('keydown', e => {
        if (e.key !== 'Escape' || !bell() || bell().querySelector('.bell-panel').hidden) return;
        setOpen(false);
        bell().querySelector('.bell-btn').focus();
    });
    document.addEventListener('visibilitychange', check); // back on this tab: do not wait for the next minute

    Puntino.bell = {
        mount() {
            clearInterval(timer);
            timer = setInterval(check, CHECK_MS);
            call('').catch(err => console.warn('[Puntino] notifications', err)).then(check); // what is known first, then the slower check
        },
        // The list may have changed, e.g. a re-run dealt with a notification
        refresh() { if (bell()) call('').catch(() => {}); },
    };
})();
