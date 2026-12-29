/**
 * The Tickets page: turns the notifications about bankers and strong tickets on and off for this device.
 * The browser gives an address for this device (Push API), the server keeps it with the choices of the page
 * (app/Controllers/TicketAlerts.php) and sends to it (app/Libraries/TicketNotifier.php); public/sw.js shows what arrives.
 */
(() => {
    const panel = document.getElementById('tkAlerts');
    if (!panel) return;

    const { url: URL_BASE, key: KEY } = panel.dataset;
    const text   = panel.querySelector('[data-alerts-text]');
    const toggle = panel.querySelector('[data-alerts-toggle]');
    const test   = panel.querySelector('[data-alerts-test]');
    const trifecta = document.getElementById('tkTrifecta');
    const bar    = document.getElementById('tkBar');
    const types  = [...document.querySelectorAll('#tkTypes input')];
    const chosen = select => (select.value === 'all' ? select.querySelector('[selected]') : select).value; // all = no choice: what the page starts with
    const bets   = () => Math.max(...trifecta.selectedOptions[0].dataset.sizes.split(',')); // the biggest size it may have: up to that one it grows with the race
    let subscription = null;

    const bytes  = base64url => Uint8Array.from(atob(base64url.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
    const isIos  = /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

    async function post(path, fields) {
        const res  = await fetch(URL_BASE + path, {
            method: 'POST',
            body: new URLSearchParams(fields),
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...Puntino.csrfHeaders() },
        });
        const data = await res.json().catch(() => ({ error: 'Your session may have expired: reload the page and sign in again.' }));
        if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
    }

    // Tell the server where this device is and what counts as strong on it
    function save() {
        const { endpoint, keys } = subscription.toJSON();
        return post('', { endpoint, p256dh: keys.p256dh, auth: keys.auth, bar: chosen(bar), bets: bets(), types: types.filter(b => b.checked).map(b => b.value).join('') });
    }

    function render(message) {
        const denied = Notification.permission === 'denied';
        toggle.hidden = denied && !subscription;
        toggle.textContent = subscription ? 'Turn off' : 'Turn on';
        toggle.classList.toggle('btn-gold', !subscription);
        toggle.classList.toggle('btn-ghost', !!subscription);
        test.hidden = !subscription;
        text.textContent = message || (denied ? 'Blocked for this site. Allow notifications in the browser\'s or phone\'s settings, then reload the page.'
            : subscription ? `On: bankers, and quinellas and trifectas from ${chosen(bar)}%, of the race types ticked below, about two minutes before the start.${'watched' in panel.dataset ? '' : ' The background check is not running on the server: until it does, they come only while the dashboard is open on a computer.'}`
            : 'Get a pop-up on this phone or computer for each banker, strong quinella and strong trifecta, also when the app is minimised.');
    }

    // One action at a time, with its error shown in the panel
    async function run(button, action) {
        Puntino.busy(button, true);
        try {
            render(await action());
        } catch (err) {
            console.warn('[Ticket alerts]', err);
            render(`That did not work: ${err.message}`);
        } finally {
            Puntino.busy(button, false);
        }
    }

    async function subscribe(push) {
        subscription = await push.subscribe({ userVisibleOnly: true, applicationServerKey: bytes(KEY) });
        await save();
    }

    async function start() {
        if (!isSecureContext) {
            text.textContent = 'Notifications need a secure address: open the app through https.';
            return;
        }
        if (!('serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window)) {
            text.textContent = isIos ? 'On an iPhone or iPad, first add the app to the Home Screen (Share, then Add to Home Screen) and open it from there.'
                : 'This browser does not support notifications.';
            return;
        }

        const { pushManager: push } = await navigator.serviceWorker.ready;
        subscription = await push.getSubscription();

        toggle.addEventListener('click', () => run(toggle, async () => {
            if (subscription) {
                await post('/delete', { endpoint: subscription.endpoint });
                await subscription.unsubscribe();
                subscription = null;
                return;
            }
            text.textContent = 'Turning on… The first time this can take half a minute.';
            if (await Notification.requestPermission() === 'granted') await subscribe(push);
        }));
        test.addEventListener('click', () => run(test, async () => {
            await post('/test', { endpoint: subscription.endpoint });
            return 'Sent: the pop-up should appear in a few seconds. If not, check that the phone or computer allows notifications of this browser or app and is not set to Do Not Disturb.';
        }));
        [trifecta, bar, ...types].forEach(input => input.addEventListener('change', () => { if (subscription) run(null, save); }));

        // On already: refresh what the server knows, and subscribe again when its key has changed
        await run(null, async () => {
            if (!subscription) return;
            const known = new Uint8Array(subscription.options.applicationServerKey || []);
            if (known.join() === bytes(KEY).join()) return save();
            await subscription.unsubscribe();
            await subscribe(push);
        });
    }

    start().catch(err => {
        console.warn('[Ticket alerts]', err);
        text.textContent = 'Notifications could not be checked. Reload the page to try again.';
    });
})();
