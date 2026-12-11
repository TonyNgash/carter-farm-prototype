
document.addEventListener('DOMContentLoaded', () => {
    const modal = document.querySelector('[data-bulk-livestock-modal]');

    if (!modal) {
        return;
    }

    const form = modal.querySelector('[data-bulk-livestock-form]');
    const submitButton = modal.querySelector('[data-submit-bulk-livestock]');
    const messageBox = modal.querySelector('[data-form-message]');
    const successBox = modal.querySelector('[data-registration-success]');
    const successDetails = modal.querySelector('[data-success-details]');
    const prefixInput = modal.querySelector('[name="prefix"]');
    const nextTagDisplay = modal.querySelector('[data-next-tag]');

    let nextNumber = 1;
    let paddingLength = 3;
    let previousFocus = null;
    let defaultsLoaded = false;

    const fields = ['quantity', 'sex', 'breed', 'prefix'];

    function showMessage(message, type = 'error') {
        messageBox.textContent = message;
        messageBox.classList.remove(
            'hidden',
            'border',
            'border-red-200',
            'bg-red-50',
            'text-red-800',
            'border-emerald-200',
            'bg-emerald-50',
            'text-emerald-800'
        );

        if (type === 'success') {
            messageBox.classList.add(
                'border',
                'border-emerald-200',
                'bg-emerald-50',
                'text-emerald-800'
            );
        } else {
            messageBox.classList.add(
                'border',
                'border-red-200',
                'bg-red-50',
                'text-red-800'
            );
        }
    }

    function hideMessage() {
        messageBox.textContent = '';
        messageBox.classList.add('hidden');
    }

    function clearErrors() {
        modal.querySelectorAll('[data-error]').forEach(element => {
            element.textContent = '';
            element.classList.add('hidden');
        });

        fields.forEach(name => {
            const input = form.elements.namedItem(name);

            if (input) {
                input.removeAttribute('aria-invalid');
            }
        });
    }

    function showFieldErrors(errors = {}) {
        Object.entries(errors).forEach(([field, message]) => {
            const errorElement = modal.querySelector(
                `[data-error="${field}"]`
            );

            const input = form.elements.namedItem(field);

            if (errorElement) {
                errorElement.textContent = message;
                errorElement.classList.remove('hidden');
            }

            if (input) {
                input.setAttribute('aria-invalid', 'true');
            }
        });
    }

    function setLoading(loading) {
        submitButton.disabled = loading;

        submitButton.textContent = loading
            ? 'Registering...'
            : 'Register cattle';
    }

    function getPreviewTag(number) {
        const prefix = prefixInput.value.trim().toUpperCase();

        if (!prefix) {
            return 'Enter a prefix';
        }

        return `${prefix}-${String(number).padStart(paddingLength, '0')}`;
    }

    function updatePreview() {
        nextTagDisplay.textContent = getPreviewTag(nextNumber);
    }

    async function loadDefaults() {
        if (defaultsLoaded) {
            return;
        }

        try {
            const response = await fetch(
                '/livestock/registration-defaults',
                {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json'
                    },
                    credentials: 'same-origin',
                    cache: 'no-store'
                }
            );

            const result = await response.json();

            if (!response.ok || !result.success) {
                throw new Error(
                    result.message || 'Unable to load registration details.'
                );
            }

            const defaults = result.defaults;

            prefixInput.value = defaults.prefix;
            nextNumber = Number(defaults.next_number);
            paddingLength = Number(defaults.padding_length);

            defaultsLoaded = true;
            updatePreview();

        } catch (error) {
            showMessage(error.message);
        }
    }

    function openModal() {
        previousFocus = document.activeElement;

        modal.classList.remove('hidden');
        modal.classList.add('flex');
        modal.setAttribute('aria-hidden', 'false');

        form.reset();
        clearErrors();
        hideMessage();

        successBox.classList.add('hidden');
        successDetails.textContent = '';

        submitButton.disabled = false;
        submitButton.textContent = 'Register cattle';

        loadDefaults();

        window.setTimeout(() => {
            form.elements.namedItem('quantity').focus();
        }, 50);
    }

    function closeModal() {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        modal.setAttribute('aria-hidden', 'true');

        if (previousFocus && typeof previousFocus.focus === 'function') {
            previousFocus.focus();
        }
    }

    document.querySelectorAll('[data-open-bulk-livestock]').forEach(button => {
        button.addEventListener('click', openModal);
    });

    modal.querySelectorAll('[data-close-bulk-livestock]').forEach(button => {
        button.addEventListener('click', closeModal);
    });

    modal.addEventListener('click', event => {
        if (event.target === modal) {
            closeModal();
        }
    });

    document.addEventListener('keydown', event => {
        if (
            event.key === 'Escape'
            && !modal.classList.contains('hidden')
        ) {
            closeModal();
        }
    });

    prefixInput.addEventListener('input', updatePreview);

    form.addEventListener('input', event => {
        const field = event.target.name;

        if (fields.includes(field)) {
            const errorElement = modal.querySelector(
                `[data-error="${field}"]`
            );

            if (errorElement) {
                errorElement.textContent = '';
                errorElement.classList.add('hidden');
            }

            event.target.removeAttribute('aria-invalid');
        }

        if (field === 'prefix') {
            updatePreview();
        }
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();

        clearErrors();
        hideMessage();
        successBox.classList.add('hidden');

        if (!form.reportValidity()) {
            return;
        }

        setLoading(true);

        try {
            const formData = new FormData(form);
            const body = new URLSearchParams(formData);

            const response = await fetch('/livestock/bulk', {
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
                showFieldErrors(result.errors || {});
                throw new Error(
                    result.message || 'Livestock registration failed.'
                );
            }

            const registration = result.registration;

            nextNumber = Number(registration.next_number);
            prefixInput.value = registration.prefix;

            updatePreview();

            successDetails.textContent =
                `${registration.quantity} cattle registered. `
                + `Tags: ${registration.first_tag} to `
                + `${registration.last_tag}.`;

            successBox.classList.remove('hidden');

            showMessage(result.message, 'success');

            // Clear the quantity so another batch can be entered.
            form.elements.namedItem('quantity').value = '';

        } catch (error) {
            showMessage(error.message);
        } finally {
            setLoading(false);
        }
    });
});
