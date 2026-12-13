document.addEventListener('DOMContentLoaded', () => {
    const modal = document.querySelector('[data-confirmation-modal]');
    if (!modal) return;

    const title = modal.querySelector('[data-confirmation-title]');
    const message = modal.querySelector('[data-confirmation-message]');
    const confirmButton = modal.querySelector('[data-confirmation-confirm]');
    const cancelButtons = modal.querySelectorAll('[data-confirmation-cancel]');
    let pendingForm = null;
    let pendingSubmitter = null;
    let bypassForm = null;
    let previousFocus = null;

    function closeModal() {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        modal.setAttribute('aria-hidden', 'true');
        pendingForm = null;
        pendingSubmitter = null;
        if (previousFocus instanceof HTMLElement) previousFocus.focus();
    }

    function openModal(form, submitter) {
        pendingForm = form;
        pendingSubmitter = submitter;
        previousFocus = document.activeElement;
        title.textContent = form.dataset.confirmTitle || 'Please confirm';
        message.textContent = form.dataset.confirmMessage || 'Are you sure you want to continue?';
        confirmButton.textContent = form.dataset.confirmLabel || 'Confirm';
        confirmButton.className = 'rounded-lg bg-forest-950 px-5 py-2.5 text-xs font-bold text-white transition hover:bg-forest-800';
        if (form.dataset.confirmTone === 'danger') {
            confirmButton.className = 'rounded-lg bg-red-700 px-5 py-2.5 text-xs font-bold text-white transition hover:bg-red-800';
        }
        modal.classList.remove('hidden');
        modal.classList.add('flex');
        modal.setAttribute('aria-hidden', 'false');
        confirmButton.focus();
    }

    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (bypassForm === form) {
            bypassForm = null;
            return;
        }

        const submitter = event.submitter;
        const actionMatches = !form.dataset.confirmAction
            || (submitter && submitter.value === form.dataset.confirmAction);
        const requiresConfirmation = form.hasAttribute('data-confirm')
            || (form.hasAttribute('data-confirm-action') && actionMatches);
        if (!requiresConfirmation) return;

        event.preventDefault();
        openModal(form, submitter);
    }, true);

    confirmButton.addEventListener('click', () => {
        if (!pendingForm) return;
        const form = pendingForm;
        const submitter = pendingSubmitter;
        closeModal();
        bypassForm = form;
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(submitter || undefined);
            queueMicrotask(() => {
                if (bypassForm === form) bypassForm = null;
            });
        } else {
            form.submit();
        }
    });

    cancelButtons.forEach(button => button.addEventListener('click', closeModal));
    modal.addEventListener('click', event => {
        if (event.target === modal) closeModal();
    });
    document.addEventListener('keydown', event => {
        if (modal.getAttribute('aria-hidden') !== 'false') return;
        if (event.key === 'Escape') {
            closeModal();
            return;
        }
        if (event.key === 'Tab') {
            const focusable = Array.from(modal.querySelectorAll('button:not([disabled])'));
            if (!focusable.length) return;
            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });
});
