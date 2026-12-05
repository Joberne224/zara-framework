/**
 * Zara Database Admin — confirmation dialogs.
 *
 * Replaces the previous window.prompt()/window.confirm() flow with a native
 * <dialog> built here once and reused for every destructive operation.
 *
 * Declarative API (attributes on the <form>):
 *   data-confirm-message   Explanatory text shown in the dialog.
 *   data-confirm-title     Optional dialog title (default "Confirm operation").
 *   data-confirm-target    Resource name the operator must type exactly
 *                          (database, table or column). When set, the dialog
 *                          disables the confirm button until the typed value
 *                          matches, then fills the form's hidden
 *                          input[name="confirmation"].
 *   data-confirm-level     "danger" (default) or "warning" visual severity.
 *   data-confirm-label     Optional confirm button label.
 *
 * The dialog is an UX layer only: every destructive operation is re-validated
 * server-side (confirmation string, CSRF token, permissions) before it runs.
 */
document.addEventListener('submit', (event) => {
    const form = event.target.closest('form[data-confirm-message]');
    if (!form) return;

    event.preventDefault();
    openConfirmDialog(form);
});

function openConfirmDialog(form) {
    let dialog = document.getElementById('zdba-confirm-dialog');
    if (!dialog) dialog = buildConfirmDialog();

    const targetName = form.dataset.confirmTarget || null;
    const level = form.dataset.confirmLevel === 'warning' ? 'warning' : 'danger';

    dialog.classList.toggle('is-warning', level === 'warning');
    dialog.classList.toggle('is-danger', level === 'danger');
    dialog.querySelector('.zdba-confirm-icon').textContent = level === 'danger' ? '!' : '?';
    dialog.querySelector('h2').textContent = form.dataset.confirmTitle || 'Confirm operation';
    dialog.querySelector('.zdba-confirm-message').textContent = form.dataset.confirmMessage;

    const targetRow = dialog.querySelector('.zdba-confirm-target');
    const targetInput = targetRow.querySelector('input');
    if (targetName) {
        targetRow.querySelector('span').textContent = 'Type "' + targetName + '" exactly to confirm.';
        targetInput.value = '';
        targetInput.dataset.expected = targetName;
        targetRow.hidden = false;
    } else {
        targetInput.value = '';
        delete targetInput.dataset.expected;
        targetRow.hidden = true;
    }

    const accept = dialog.querySelector('.zdba-confirm-accept');
    accept.textContent = form.dataset.confirmLabel || 'Confirm';
    accept.dataset.loadingLabel = form.dataset.confirmLabel || 'Confirm';
    dialog.querySelector('.zdba-confirm-cancel').textContent = 'Cancel';

    syncConfirmState(dialog);
    dialog._pendingForm = form;
    dialog.showModal();
    if (!targetRow.hidden) targetInput.focus();
    else accept.focus();
}

function syncConfirmState(dialog) {
    const targetInput = dialog.querySelector('.zdba-confirm-target input');
    const accept = dialog.querySelector('.zdba-confirm-accept');
    const expected = targetInput.dataset.expected;
    accept.disabled = dialog.classList.contains('is-busy')
        || (expected !== undefined && targetInput.value !== expected);
}

function buildConfirmDialog() {
    const dialog = document.createElement('dialog');
    dialog.id = 'zdba-confirm-dialog';
    dialog.className = 'zdba-confirm-dialog is-danger';
    dialog.setAttribute('aria-labelledby', 'zdba-confirm-title');

    const content = document.createElement('div');
    content.className = 'zdba-confirm-content';

    const heading = document.createElement('div');
    heading.className = 'zdba-confirm-heading';
    const icon = document.createElement('span');
    icon.className = 'zdba-confirm-icon';
    icon.setAttribute('aria-hidden', 'true');
    icon.textContent = '!';
    const title = document.createElement('h2');
    title.id = 'zdba-confirm-title';
    title.textContent = 'Confirm operation';
    heading.appendChild(icon);
    heading.appendChild(title);

    const message = document.createElement('p');
    message.className = 'zdba-confirm-message';

    const targetRow = document.createElement('label');
    targetRow.className = 'zdba-confirm-target';
    const targetLabel = document.createElement('span');
    const targetInput = document.createElement('input');
    targetInput.type = 'text';
    targetInput.autocomplete = 'off';
    targetInput.spellcheck = false;
    targetInput.addEventListener('input', () => syncConfirmState(dialog));
    targetInput.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            acceptAction(dialog);
        }
    });
    targetRow.appendChild(targetLabel);
    targetRow.appendChild(targetInput);

    const actions = document.createElement('div');
    actions.className = 'zdba-confirm-actions';
    const cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.className = 'button zdba-confirm-cancel';
    cancel.textContent = 'Cancel';
    cancel.addEventListener('click', () => dialog.close('cancel'));
    const accept = document.createElement('button');
    accept.type = 'button';
    accept.className = 'button danger zdba-confirm-accept';
    accept.textContent = 'Confirm';
    accept.addEventListener('click', () => acceptAction(dialog));
    actions.appendChild(cancel);
    actions.appendChild(accept);

    content.appendChild(heading);
    content.appendChild(message);
    content.appendChild(targetRow);
    content.appendChild(actions);
    dialog.appendChild(content);

    dialog.addEventListener('cancel', () => resetConfirmDialog(dialog));
    dialog.addEventListener('close', () => resetConfirmDialog(dialog));
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close('cancel');
    });

    document.body.appendChild(dialog);
    return dialog;
}

function acceptAction(dialog) {
    const accept = dialog.querySelector('.zdba-confirm-accept');
    if (accept.disabled) return;

    const form = dialog._pendingForm;
    if (!form || !form.isConnected) {
        dialog.close('cancel');
        return;
    }

    const targetInput = dialog.querySelector('.zdba-confirm-target input');
    if (targetInput.dataset.expected !== undefined) {
        const field = form.querySelector('input[name="confirmation"]');
        if (field) field.value = targetInput.value;
    }

    dialog.classList.add('is-busy');
    dialog.querySelector('.zdba-confirm-cancel').disabled = true;
    accept.disabled = true;
    accept.textContent = accept.dataset.loadingLabel;

    // The dialog stays open in its busy state until the navigation happens.
    form.submit();
}

function resetConfirmDialog(dialog) {
    dialog.classList.remove('is-busy');
    dialog._pendingForm = null;
    dialog.querySelector('.zdba-confirm-cancel').disabled = false;
    const accept = dialog.querySelector('.zdba-confirm-accept');
    accept.disabled = false;
    syncConfirmState(dialog);
}
