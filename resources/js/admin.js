// The loyalty dashboard (/admin).

// A form with data-confirm asks first, in the layout's <dialog>:
// data-confirm (the question), data-confirm-text, data-confirm-ok (the button).
const dialog = document.querySelector('[data-confirm-dialog]');

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.dataset.confirm || !dialog) {
        return;
    }
    if (form.dataset.confirmed === 'yes') {
        return;
    }

    event.preventDefault();
    dialog.querySelector('[data-confirm-title]').textContent = form.dataset.confirm;
    dialog.querySelector('[data-confirm-text]').textContent = form.dataset.confirmText ?? '';
    dialog.querySelector('[data-confirm-ok]').textContent = form.dataset.confirmOk ?? 'Ya';
    dialog.returnValue = '';
    dialog.addEventListener('close', () => {
        if (dialog.returnValue === 'ok') {
            form.dataset.confirmed = 'yes';
            form.requestSubmit();
        }
    }, { once: true });
    dialog.showModal();
});

// A filter form with data-auto-submit: shown as soon as a choice is made.
document.addEventListener('change', (event) => {
    const form = event.target instanceof Element ? event.target.closest('form[data-auto-submit]') : null;
    form?.requestSubmit();
});

// data-copy="#input": copies that input's value (the new POS token).
document.addEventListener('click', async (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-copy]') : null;
    const input = button ? document.querySelector(button.dataset.copy) : null;
    if (!input) {
        return;
    }

    try {
        await navigator.clipboard.writeText(input.value);
    } catch {
        input.select();
        document.execCommand('copy');
    }
    const label = button.textContent;
    button.textContent = 'Tersalin';
    setTimeout(() => { button.textContent = label; }, 1500);
});
