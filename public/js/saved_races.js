/**
 * Saved races page (app/Views/saved_races_index.php).
 * - Filters: a plain GET form, submitted when a field changes (search: after a short pause).
 * - Deleting: tick races and "Delete selected", "Delete all" (every race matching the filters, on all pages),
 *   or the bin on one row. After a confirmation the server deletes them permanently, then the page reloads.
 */
(() => {
    const root = document.getElementById('savedRaces');
    if (!root) return;

    // --- Filters ---
    const form = document.getElementById('srFilters');
    let timer;
    form?.addEventListener('change', () => form.submit());
    form?.querySelector('input[type=search]')?.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(() => form.submit(), 600);
    });

    // --- Selection ---
    const all    = document.getElementById('srSelAll');
    const selBtn = document.getElementById('srDeleteSel');
    const allBtn = document.getElementById('srDeleteAll');
    const count  = document.getElementById('srSelCount');
    if (!all) return; // empty list

    const boxes = () => [...root.querySelectorAll('.sr-box')];
    const total = Number(root.dataset.total);
    const filters = JSON.parse(root.dataset.filters || '{}');
    const filtered = Object.values(filters).some(v => v);

    function refresh() {
        const ticked = boxes().filter(b => b.checked).length;
        selBtn.disabled = ticked === 0;
        selBtn.textContent = ticked ? `Delete ${ticked} selected` : 'Delete selected';
        count.textContent = ticked ? `${ticked} of ${boxes().length} races on this page selected.` : 'Tick races to delete them.';
        all.checked = ticked > 0 && ticked === boxes().length;
        all.indeterminate = ticked > 0 && ticked < boxes().length;
    }

    // --- Deleting ---
    async function remove(body, what, btn) {
        if (!confirm(`Permanently delete ${what}?\n\nEach saved analysis, its result and its post-race review are removed for good, `
            + 'and they stop counting on the Analysis page and in the learning stats. This cannot be undone.')) return;

        Puntino.busy(btn, true);
        try {
            const res = await fetch(root.dataset.deleteUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...Puntino.csrfHeaders() },
                body: JSON.stringify(body),
            });
            let data = {};
            try { data = await res.json(); } catch { /* not JSON */ }
            if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
            location.reload();
        } catch (err) {
            console.error('[Saved Races Error]', err);
            Puntino.busy(btn, false);
            refresh();
            Puntino.showError(`Could not delete: ${err.message}`);
        }
    }

    all.addEventListener('change', () => { boxes().forEach(b => { b.checked = all.checked; }); refresh(); });
    root.addEventListener('change', e => { if (e.target.classList.contains('sr-box')) refresh(); });
    selBtn.addEventListener('click', () => {
        const ids = boxes().filter(b => b.checked).map(b => b.value);
        if (ids.length) remove({ ids }, ids.length === 1 ? 'this race' : `these ${ids.length} races`, selBtn);
    });
    allBtn.addEventListener('click', () => remove({ all: true, filters },
        filtered ? `all ${total} races matching these filters (on every page)` : `ALL ${total} of your saved races`, allBtn));
    root.addEventListener('click', e => {
        const b = e.target.closest('[data-delete-race]');
        if (b) remove({ ids: [b.dataset.deleteRace] }, `“${b.dataset.label}”`, b);
    });
})();
