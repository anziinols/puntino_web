/**
 * Guidelines page: "Analyse reviews" reads every review from the chosen time until now. The server fixes the list, then
 * each part is its own request (one AI call), a few at a time, and the last request writes the report.
 * A part that fails is tried again; what is already read is kept on the server, so "Continue" goes on where it stopped.
 */
(() => {
    const form = document.querySelector('form[data-analyse-all]');
    if (!form) return;

    const AT_ONCE = 3;
    const TRIES   = 3;
    const btn  = form.querySelector('[type="submit"]');
    const box  = form.querySelector('[data-progress]');
    const bar  = box.querySelector('progress');
    const text = box.querySelector('[data-progress-text]');
    const label = btn.textContent;
    let job = null; // { run, reviews, batches, done: Set } of an analysis that has not finished

    async function post(path, fields) {
        const res = await fetch(form.action + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...Puntino.csrfHeaders() },
            body: new URLSearchParams(fields),
        });
        const data = await res.json().catch(() => null);
        if (!res.ok || !data || data.error) {
            const err = new Error(data?.error || (res.status === 403 ? 'Your session has expired. Reload the page and try again.' : `The server answered with HTTP ${res.status}.`));
            err.final = [401, 403, 422].includes(res.status); // trying again would not help
            err.gone  = res.status === 422;
            throw err;
        }
        return data;
    }

    async function withRetry(call) {
        for (let n = 1; ; n++) {
            try {
                return await call();
            } catch (err) {
                if (err.final || n >= TRIES) throw err;
                await new Promise(done => setTimeout(done, n * 2000));
            }
        }
    }

    function show(note) {
        box.hidden = false;
        bar.max   = job ? job.batches + 1 : 1; // + 1: the report itself
        bar.value = job ? job.done.size : 0;
        text.textContent = note || `Read ${job.done.size} of ${job.batches} parts (${job.reviews} reviews)…`;
    }

    async function readAll() {
        const todo = [...Array(job.batches).keys()].filter(i => !job.done.has(i));
        let failed = null;
        const worker = async () => {
            while (todo.length && !failed) {
                const index = todo.shift();
                try {
                    await withRetry(() => post('/batch', { run: job.run, index }));
                    job.done.add(index);
                    show();
                } catch (err) {
                    failed = err;
                }
            }
        };
        await Promise.all(Array.from({ length: AT_ONCE }, worker));
        if (failed) throw failed;
    }

    const stay = e => e.preventDefault(); // leaving the page would stop it

    form.addEventListener('submit', async e => {
        e.preventDefault();
        if (btn.disabled) return;
        Puntino.busy(btn, true);
        btn.textContent = 'Analysing reviews…';
        window.addEventListener('beforeunload', stay);
        try {
            if (!job) {
                show('Finding the reviews…');
                const from = form.querySelector('[data-insights-from]').value;
                const started = await post('', {
                    from_utc: from ? new Date(from).toISOString() : '',
                    ...(form.elements.market_only.checked ? { market_only: 1 } : {}),
                });
                job = { ...started, done: new Set() };
            }
            show();
            await readAll();
            show(`All ${job.reviews} reviews read. Writing the report…`);
            const { redirect } = await withRetry(() => post('/finish', { run: job.run }));
            window.removeEventListener('beforeunload', stay);
            location.href = redirect;
        } catch (err) {
            console.error('[Review analysis]', err);
            window.removeEventListener('beforeunload', stay);
            Puntino.busy(btn, false);
            if (err.gone) job = null;
            btn.textContent = job ? 'Continue' : label;
            show(job ? `Stopped after ${job.done.size} of ${job.batches} parts: ${err.message} Press Continue to go on from here.` : err.message);
        }
    });

    // Another choice of reviews is another analysis
    form.addEventListener('change', () => {
        if (!job || btn.disabled) return;
        job = null;
        box.hidden = true;
        btn.textContent = label;
    });
})();
