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
