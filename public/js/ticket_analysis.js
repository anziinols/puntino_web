/**
 * Analysis of the saved tickets (app/Views/tickets_analysis_index.php).
 * - Filters: a plain GET form, submitted as soon as a field changes.
 * - Patterns: one tab for each ticket; the hours of the day in the browser's own time.
 * - Pending races: asks the server to check them for results a few at a time,
 *   then reloads so the new results are counted.
 */
(() => {
    const root = document.getElementById('ticketAnalysis');
    if (!root) return;

    // --- Filters ---
    const form = document.getElementById('anFilters');
    form?.addEventListener('change', () => form.submit());

    // --- Patterns ---
    // The tab stays chosen while the filters change
    const tabs   = [...root.querySelectorAll('[role="tab"][data-ticket]')];
    const panels = [...root.querySelectorAll('[role="tabpanel"][data-ticket]')];
    function show(ticket) {
        tabs.forEach(t => t.setAttribute('aria-selected', String(t.dataset.ticket === ticket)));
        panels.forEach(p => { p.hidden = p.dataset.ticket !== ticket; });
        try { sessionStorage.setItem('puntino_pattern', ticket); } catch {}
    }
    tabs.forEach(t => t.addEventListener('click', () => show(t.dataset.ticket)));
    let before = null;
    try { before = sessionStorage.getItem('puntino_pattern'); } catch {}
    if (tabs.some(t => t.dataset.ticket === before)) show(before);

    // Groups of four hours from this hour UTC on
    const clock = hour => {
        const at = new Date();
        at.setUTCHours(hour, 0, 0, 0);
        return at.toLocaleTimeString([], { hour: 'numeric', minute: at.getMinutes() ? '2-digit' : undefined });
    };
    root.querySelectorAll('[data-utc-hour]').forEach(el => {
        const from = Number(el.dataset.utcHour);
        el.textContent = `${clock(from)} to ${clock(from + 4)}`;
    });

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
                console.error('[Ticket analysis Error]', err);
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
