/**
 * Benter model page (app/Views/benter_model_index.php).
 * "Update and train" starts a background job (pull missing past races, then train). While one runs, its progress is
 * polled, and the page reloads when it is done to show the new model.
 */
(() => {
    const root = document.getElementById('benter');
    if (!root) return;

    const form    = document.getElementById('btUpdate');
    const button  = form.querySelector('button');
    const box     = document.getElementById('btStatus');
    const text    = document.getElementById('btStatusText');
    const spinner = box.querySelector('.ai-spinner');

    function show(message, running) {
        box.hidden       = false;
        spinner.hidden   = !running;
        text.textContent = message;
        button.disabled  = running;
    }

    async function call(url, options = {}) {
        const res  = await fetch(url, { ...options, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...Puntino.csrfHeaders() } });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
        return data;
    }

    async function poll() {
        if (!root.isConnected) return; // the user went to another page
        try {
            const { progress } = await call(root.dataset.statusUrl);
            if (!progress) return;
            const running = progress.status === 'running';
            show(progress.message || '', running);
            if (running) {
                setTimeout(poll, 3000);
            } else if (progress.status === 'done') {
                setTimeout(() => location.reload(), 1200);
            }
        } catch (err) {
            console.error('[Benter Error]', err);
            setTimeout(poll, 6000);
        }
    }

    form.addEventListener('submit', async e => {
        e.preventDefault();
        show('Starting the update…', true);
        try {
            const { progress } = await call(root.dataset.updateUrl, { method: 'POST', body: new FormData(form) });
            show(progress?.message || 'Update started.', true);
            setTimeout(poll, 2000);
        } catch (err) {
            console.error('[Benter Error]', err);
            show(err.message, false);
        }
    });

    if (root.dataset.running === '1') poll();
})();
