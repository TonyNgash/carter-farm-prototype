document.addEventListener('DOMContentLoaded', () => {
    const toolbar = document.querySelector('[data-livestock-bulk-toolbar]');
    const modal = document.querySelector('[data-lactation-status-modal]');
    const rows = Array.from(document.querySelectorAll('[data-livestock-row]'));
    const selectAll = document.querySelector('[data-select-all-livestock]');

    if (!toolbar || !modal || rows.length === 0) {
        return;
    }

    const countDisplay = toolbar.querySelector('[data-selected-livestock-count]');
    const openButton = toolbar.querySelector('[data-open-lactation-modal]');
    const form = modal.querySelector('[data-lactation-status-form]');
    const submitButton = modal.querySelector('[data-submit-lactation-status]');
    const message = modal.querySelector('[data-lactation-form-message]');
    const summary = modal.querySelector('[data-lactation-selected-summary]');

    let previousFocus = null;

    function selectedRows() {
        return rows.filter(row => row.checked && !row.disabled);
    }

    function updateSelection() {
        const selected = selectedRows();
        const count = selected.length;

        countDisplay.textContent = String(count);
        toolbar.classList.toggle('hidden', count === 0);
        toolbar.classList.toggle('flex', count > 0);

        if (selectAll) {
            const selectable = rows.filter(row => !row.disabled);
            selectAll.checked = selectable.length > 0 && selectable.every(row => row.checked);
            selectAll.indeterminate = count > 0 && count < selectable.length;
        }
    }

    function showModal() {
        const selected = selectedRows();

        if (selected.length === 0) {
            return;
        }

        previousFocus = document.activeElement;
        summary.textContent = selected.map(row => row.dataset.animalTag).join(', ');
        message.textContent = '';
        message.classList.add('hidden');
        modal.classList.remove('hidden');
        modal.classList.add('flex');
        modal.setAttribute('aria-hidden', 'false');
        form.elements.namedItem('status').focus();
    }

    function closeModal() {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        modal.setAttribute('aria-hidden', 'true');

        if (previousFocus && typeof previousFocus.focus === 'function') {
            previousFocus.focus();
        }
    }

    rows.forEach(row => row.addEventListener('change', updateSelection));

    if (selectAll) {
        selectAll.addEventListener('change', () => {
            rows.forEach(row => {
                if (!row.disabled) {
                    row.checked = selectAll.checked;
                }
            });
            updateSelection();
        });
    }

    openButton.addEventListener('click', showModal);

    modal.querySelectorAll('[data-close-lactation-modal]').forEach(button => {
        button.addEventListener('click', closeModal);
    });

    modal.addEventListener('click', event => {
        if (event.target === modal) {
            closeModal();
        }
    });

    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !modal.classList.contains('hidden')) {
            closeModal();
        }
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();

        if (!form.reportValidity()) {
            return;
        }

        const selected = selectedRows();

        if (selected.length === 0) {
            message.textContent = 'Select at least one cow before continuing.';
            message.classList.remove('hidden');
            return;
        }

        submitButton.disabled = true;
        submitButton.textContent = 'Updating...';
        message.classList.add('hidden');

        try {
            const formData = new FormData(form);
            const body = new URLSearchParams(formData);

            selected.forEach(row => body.append('animal_ids[]', row.value));

            const response = await fetch('/livestock/lactation-status', {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                credentials: 'same-origin',
                body
            });

            const result = await response.json();

            if (!response.ok || !result.success) {
                throw new Error(result.message || 'The status update failed.');
            }

            window.location.reload();

        } catch (error) {
            message.textContent = error.message;
            message.classList.remove('hidden');
        } finally {
            submitButton.disabled = false;
            submitButton.textContent = 'Confirm status update';
        }
    });

    updateSelection();
});
