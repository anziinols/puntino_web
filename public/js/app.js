/**
 * App-wide AJAX for forms, loaded once in the layout <head>.
 *
 * Every POST form is sent with fetch instead of a full page submit. The server code
 * stays the same: controllers still redirect with flash messages, fetch follows the
 * redirect, and the page it lands on replaces the current <body> without a reload.
 * The clicked submit button shows a spinner until the reply arrives.
 *
 * Opt a form out with data-no-ajax. Page scripts can use window.Puntino.busy(btn, on)
 * for their own buttons, Puntino.csrfHeaders() for their own fetch calls and Puntino.copy(text) for the clipboard.
 */
(() => {
    const csrfMeta = () => document.querySelector('meta[name="X-CSRF-TOKEN"]');

    const Puntino = window.Puntino = {
        // One CSRF token per session (Config\Security): read it from the layout's meta tag
        csrfHeaders() {
            const meta = csrfMeta();
            return meta ? { 'X-CSRF-TOKEN': meta.content } : {};
        },

        busy(btn, on) {
            if (!btn) return;
            btn.classList.toggle('is-busy', on);
            btn.disabled = on;
            on ? btn.setAttribute('aria-busy', 'true') : btn.removeAttribute('aria-busy');
        },

        showError(message) {
            const page = document.querySelector('main.page');
            if (!page) return alert(message);
            page.querySelector('.flash-ajax')?.remove();
            const box = document.createElement('div');
            box.className = 'flash flash-error flash-ajax';
            box.setAttribute('role', 'alert');
            box.textContent = message;
            page.prepend(box);
            window.scrollTo({ top: 0, behavior: 'smooth' });
        },

        // Puts text on the clipboard; html = the same, formatted for Word or email
        async copy(text, html = '') {
            const parts = Object.entries({ 'text/plain': text, 'text/html': html }).filter(([, data]) => data);
            if (navigator.clipboard && window.ClipboardItem) {
                try {
                    await navigator.clipboard.write([new ClipboardItem(Object.fromEntries(parts.map(([type, data]) => [type, new Blob([data], { type })])))]);
                    return;
                } catch { /* refused: use the copy command below */ }
            }
            // navigator.clipboard only exists on https or localhost, not on a plain http address
            const onCopy = e => {
                e.preventDefault();
                e.stopImmediatePropagation();
                parts.forEach(([type, data]) => e.clipboardData.setData(type, data));
            };
            document.addEventListener('copy', onCopy, true);
            try {
                if (!document.execCommand('copy')) throw new Error('Copy was refused by the browser');
            } finally {
                document.removeEventListener('copy', onCopy, true);
            }
        },

        // A notice in the corner that stays until it is closed, without moving the page
        notify(message) {
            let stack = document.querySelector('.notices');
            if (!stack) {
                stack = document.createElement('div');
                stack.className = 'notices';
                stack.setAttribute('role', 'status');
                document.body.append(stack);
            }
            const box = document.createElement('div');
            box.className = 'notice';
            const text = document.createElement('p');
            text.textContent = message;
            const close = document.createElement('button');
            close.type = 'button';
            close.textContent = '×';
            close.setAttribute('aria-label', 'Close notification');
            close.addEventListener('click', () => box.remove());
            box.append(text, close);
            stack.append(box);
        },
    };

    // Replace the page with the HTML the server answered with, running its scripts again
    function swapPage(html, url) {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const meta = doc.querySelector('meta[name="X-CSRF-TOKEN"]');
        if (meta && csrfMeta()) csrfMeta().content = meta.content; // sign-in and sign-out issue a new token

        document.title = doc.title;
        document.body.className = doc.body.className;
        document.body.replaceChildren(...doc.body.childNodes);
        document.body.querySelectorAll('script').forEach(old => {
            const s = document.createElement('script');
            [...old.attributes].forEach(a => s.setAttribute(a.name, a.value));
            s.async = false; // keep document order
            s.textContent = old.textContent;
            old.replaceWith(s);
        });

        if (url && url !== location.href) history.pushState({ ajax: true }, '', url);
        window.scrollTo(0, 0);
        showInstall(); // e.g. signing out swaps the landing page (with its install button) back in
    }

    // ---------- Installable app (PWA) ----------
    // The worker (public/sw.js, served from the app root) caches nothing; it only makes the app installable.
    const manifest = document.querySelector('link[rel="manifest"]');
    if ('serviceWorker' in navigator && manifest) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register(new URL('sw.js', manifest.href)).catch(err => console.error('[Puntino Error] service worker', err));
        });
    }

    let installPrompt = null;
    const standalone = () => matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    const isIos = /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    function showInstall() {
        document.querySelectorAll('[data-install]').forEach(b => { b.hidden = !installPrompt; });
        // iOS has no install prompt: show the Add to Home Screen hint in Safari instead
        document.querySelectorAll('[data-ios-install]').forEach(p => { p.hidden = !(isIos && !standalone()); });
        renderInstallPopup();
    }

    // Install popup: offered on any page while the app is not installed. "Not now" hides it for a week.
    const POPUP_KEY = 'puntino-install-dismissed';
    const POPUP_SNOOZE_MS = 7 * 24 * 60 * 60 * 1000;
    // The iOS share glyph: a box with an arrow pointing up
    const SHARE_ICON = '<svg class="share-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12M8 7l4-4 4 4"/><path d="M7 10H5v11h14V10h-2"/></svg>';
    const snoozed = () => {
        try { return Date.now() - Number(localStorage.getItem(POPUP_KEY) || 0) < POPUP_SNOOZE_MS; } catch { return false; }
    };

    function renderInstallPopup() {
        const existing = document.getElementById('installPop');
        const show = !standalone() && !snoozed() && (installPrompt || isIos) && document.body;
        if (!show) return existing?.remove();
        if (existing) return;

        const icon = manifest ? new URL('public/images/icons/icon-192.png', manifest.href) : '';
        const pop = document.createElement('div');
        pop.id = 'installPop';
        pop.className = 'install-pop';
        pop.setAttribute('role', 'dialog');
        pop.setAttribute('aria-labelledby', 'installPopTitle');
        pop.innerHTML = `
            <img src="${icon}" alt="" width="52" height="52">
            <div class="install-pop-text">
                <strong id="installPopTitle">Install Puntino</strong>
                <p>${installPrompt
                    ? 'Add the app to your home screen for quick, full-screen access.'
                    : `Tap <b>Share</b> ${SHARE_ICON} in Safari, then <b>Add to Home Screen</b>.`}</p>
            </div>
            <div class="install-pop-actions">
                ${installPrompt ? '<button type="button" class="btn-gold btn-inline" data-install>Install</button>' : ''}
                <button type="button" class="btn-ghost" data-install-dismiss>${installPrompt ? 'Not now' : 'Got it'}</button>
            </div>`;
        document.body.appendChild(pop);
        requestAnimationFrame(() => pop.classList.add('is-open'));
    }

    window.addEventListener('beforeinstallprompt', e => { e.preventDefault(); installPrompt = e; showInstall(); });
    window.addEventListener('appinstalled', () => { installPrompt = null; showInstall(); });
    document.addEventListener('DOMContentLoaded', showInstall);
    document.addEventListener('click', async e => {
        if (e.target.closest('[data-install-dismiss]')) {
            try { localStorage.setItem(POPUP_KEY, String(Date.now())); } catch { /* private mode: hide for this page only */ }
            document.getElementById('installPop')?.remove();
            return;
        }
        const btn = e.target.closest('[data-install]');
        if (!btn || !installPrompt) return;
        installPrompt.prompt();
        await installPrompt.userChoice;
        installPrompt = null;
        showInstall();
    });

    // The URL changed under a swapped page: let the browser load the real one
    window.addEventListener('popstate', e => { if (e.state?.ajax || document.body.dataset.ajaxed) location.reload(); });

    document.addEventListener('submit', async e => {
        const form = e.target;
        if (e.defaultPrevented || form.hasAttribute('data-no-ajax') || form.method !== 'post'
            || (form.target && form.target !== '_self')) return;

        e.preventDefault();
        if (form.dataset.sending) return; // double-click guard

        const btn = e.submitter || form.querySelector('[type="submit"]');
        const body = new FormData(form);
        if (e.submitter?.name) body.append(e.submitter.name, e.submitter.value);

        form.dataset.sending = '1';
        Puntino.busy(btn, true);

        try {
            const res = await fetch(form.action, {
                method: 'POST',
                body,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', ...Puntino.csrfHeaders() },
            });

            if ((res.headers.get('Content-Type') || '').includes('application/json')) {
                const data = await res.json();
                if (data.redirect) { location.href = data.redirect; return; }
                if (!res.ok) throw new Error(data.message || data.error || `HTTP ${res.status}`);
                return;
            }
            if (!res.ok) {
                throw new Error(res.status === 403
                    ? 'Your session has expired or the security token is invalid. Reload the page and try again.'
                    : `The request failed (HTTP ${res.status}). Reload the page and try again.`);
            }

            swapPage(await res.text(), res.url);
            document.body.dataset.ajaxed = '1';
        } catch (err) {
            console.error('[Puntino Error]', err);
            Puntino.showError(err.message || 'The request failed. Check your connection and try again.');
        } finally {
            // Still on screen only when the page was not replaced
            if (document.contains(form)) {
                delete form.dataset.sending;
                Puntino.busy(btn, false);
            }
        }
    });
})();
