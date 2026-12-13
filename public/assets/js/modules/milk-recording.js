document.addEventListener('DOMContentLoaded', () => {
    const session = document.querySelector('[data-milk-session]');
    if (!session) return;

    const rows = Array.from(session.querySelectorAll('[data-milk-entry]'));
    const total = session.querySelector('[data-total-litres]');
    const recordedCount = session.querySelector('[data-recorded-count]');
    const pendingCount = session.querySelector('[data-pending-count]');
    const completeButton = session.querySelector('[data-complete-button]');

    function updateSummary() {
        let litres = 0;
        let recorded = 0;
        let pending = 0;

        rows.forEach(row => {
            const status = row.querySelector('[data-entry-status]');
            const quantity = row.querySelector('[data-entry-quantity]');
            if (!status || !quantity) return;

            const isException = status.value === 'not_milked' || status.value === 'excluded';
            quantity.disabled = isException;
            quantity.required = status.value === 'recorded';

            if (status.value === 'recorded') {
                recorded++;
                const value = Number(quantity.value);
                if (quantity.value !== '' && Number.isFinite(value) && value >= 0) litres += value;
            } else if (status.value === 'pending') {
                pending++;
            }
        });

        if (total) total.textContent = litres.toFixed(2);
        if (recordedCount) recordedCount.textContent = String(recorded);
        if (pendingCount) pendingCount.textContent = String(pending);
        if (completeButton) {
            completeButton.disabled = pending > 0;
            completeButton.title = pending > 0
                ? 'Resolve all pending cows before completing'
                : 'Complete this session and make it an official production record';
        }
    }

    rows.forEach(row => {
        const status = row.querySelector('[data-entry-status]');
        const quantity = row.querySelector('[data-entry-quantity]');
        if (!status || !quantity) return;

        status.addEventListener('change', () => {
            if (status.value === 'not_milked' || status.value === 'excluded') {
                quantity.value = '';
            } else if (status.value === 'pending' && quantity.value.trim() !== '') {
                status.value = 'recorded';
            }
            updateSummary();
        });

        quantity.addEventListener('input', () => {
            if (quantity.value.trim() !== '') status.value = 'recorded';
            else if (status.value === 'recorded') status.value = 'pending';
            updateSummary();
        });
    });

    updateSummary();
});
