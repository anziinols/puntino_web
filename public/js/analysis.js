/**
 * Analysis page (app/Views/analysis_report_index.php). The filters and the settle part also serve the results of saved
 * tickets (app/Views/tickets_results_index.php), whose root and fields have the same ids.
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

    // --- Start times, in the browser's own time ---
    root.querySelectorAll('time[data-utc]').forEach(el => {
        const start = new Date(el.dataset.utc);
        el.textContent = start.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        el.title = `Listed start ${start.toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' })}, your time`;
    });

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
 * Deleting saved races (Race by race table): tick races, or use the bin on one row. After a confirmation the
 * server permanently deletes them (a hard delete: there is no undo) and the page reloads with new figures.
 */
(() => {
    const box = document.getElementById('anRaces');
    if (!box) return;

    const all   = document.getElementById('anSelAll');
    const btn   = document.getElementById('anDeleteSel');
    const count = document.getElementById('anSelCount');
    const boxes = () => [...box.querySelectorAll('.an-sel-box')];

    function refresh() {
        const ticked = boxes().filter(b => b.checked).length;
        btn.disabled = ticked === 0;
        btn.textContent = ticked ? `Delete ${ticked} selected` : 'Delete selected';
        count.textContent = ticked ? `${ticked} of ${boxes().length} races selected.` : 'Tick races to delete them.';
        all.checked = ticked > 0 && ticked === boxes().length;
        all.indeterminate = ticked > 0 && ticked < boxes().length;
    }

    async function remove(ids, what) {
        if (!confirm(`Permanently delete ${what}?\n\nThe saved analysis, its result and its post-race review are removed for good, `
            + 'and the figures on this page and the learning stats will no longer count them. This cannot be undone.')) return;

        Puntino.busy(btn, true);
        try {
            const res = await fetch(box.dataset.deleteUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...Puntino.csrfHeaders() },
                body: JSON.stringify({ ids }),
            });
            let data = {};
            try { data = await res.json(); } catch { /* not JSON */ }
            if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
            location.reload();
        } catch (err) {
            console.error('[Analysis Delete Error]', err);
            Puntino.busy(btn, false);
            refresh();
            Puntino.showError(`Could not delete: ${err.message}`);
        }
    }

    all.addEventListener('change', () => { boxes().forEach(b => { b.checked = all.checked; }); refresh(); });
    box.addEventListener('change', e => { if (e.target.classList.contains('an-sel-box')) refresh(); });
    btn.addEventListener('click', () => {
        const ids = boxes().filter(b => b.checked).map(b => b.value);
        if (ids.length) remove(ids, ids.length === 1 ? 'this race' : `these ${ids.length} races`);
    });
    box.addEventListener('click', e => {
        const b = e.target.closest('[data-delete-race]');
        if (b) remove([b.dataset.deleteRace], `“${b.dataset.label}”`);
    });
})();
