(() => {
    'use strict';

    const dialog = document.getElementById('studio-confirm-dialog');
    if (!dialog || typeof dialog.showModal !== 'function') {
        document.querySelectorAll('form[data-studio-confirm]').forEach(form => {
            form.addEventListener('submit', event => {
                if (!window.confirm(form.dataset.confirmMessage || 'Are you sure you want to continue?')) {
                    event.preventDefault();
                }
            });
        });
        return;
    }

    const title = document.getElementById('studio-confirm-title');
    const message = document.getElementById('studio-confirm-message');
    const cancelButton = dialog.querySelector('[data-studio-confirm-cancel]');
    const acceptButton = dialog.querySelector('[data-studio-confirm-accept]');
    let pendingForm = null;
    let pendingSubmitter = null;

    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.matches('form[data-studio-confirm]')) return;
        if (form.dataset.confirmed === 'true') {
            delete form.dataset.confirmed;
            return;
        }

        event.preventDefault();
        pendingForm = form;
        pendingSubmitter = event.submitter instanceof HTMLElement ? event.submitter : null;
        title.textContent = form.dataset.confirmTitle || 'Confirm action';
        message.textContent = form.dataset.confirmMessage || 'Are you sure you want to continue?';
        acceptButton.textContent = form.dataset.confirmLabel || 'Confirm';
        acceptButton.classList.toggle('is-danger', form.hasAttribute('data-confirm-danger'));
        dialog.showModal();
        document.body.classList.add('studio-dialog-open');
    });

    const clearPending = () => {
        pendingForm = null;
        pendingSubmitter = null;
        document.body.classList.remove('studio-dialog-open');
        acceptButton.classList.remove('is-danger');
    };

    cancelButton.addEventListener('click', () => dialog.close('cancel'));
    dialog.addEventListener('cancel', () => clearPending());
    dialog.addEventListener('close', () => clearPending());
    dialog.addEventListener('click', event => {
        if (event.target === dialog) dialog.close('cancel');
    });
    acceptButton.addEventListener('click', () => {
        const form = pendingForm;
        const submitter = pendingSubmitter;
        if (!form?.isConnected) {
            dialog.close('cancel');
            return;
        }
        form.dataset.confirmed = 'true';
        dialog.close('confirm');
        if (submitter && submitter.form === form) form.requestSubmit(submitter);
        else form.requestSubmit();
    });
})();
