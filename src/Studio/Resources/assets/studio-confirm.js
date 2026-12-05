(() => {
    'use strict';

    const dialog = document.getElementById('studio-confirm-dialog');

    // Legacy fallback: when the native <dialog> markup is unavailable, degrade
    // to window.confirm so destructive forms keep a last-resort gate.
    if (!dialog || typeof dialog.showModal !== 'function') {
        document.querySelectorAll('form[data-studio-confirm]').forEach(form => {
            form.addEventListener('submit', event => {
                if (!window.confirm(form.dataset.confirmMessage || 'Are you sure you want to continue?')) {
                    event.preventDefault();
                }
            });
        });
        window.StudioConfirm = { confirm: message => Promise.resolve(window.confirm(message)) };
        return;
    }

    const title = document.getElementById('studio-confirm-title');
    const message = document.getElementById('studio-confirm-message');
    // The enhanced-dialog elements (icon, details, acknowledge, target) may be
    // absent when a stale compiled layout still serves the original markup:
    // every feature below must degrade instead of throwing, or the modal
    // would never open at all.
    const icon = document.getElementById('studio-confirm-icon');
    const details = document.getElementById('studio-confirm-details');
    const acknowledgeRow = document.getElementById('studio-confirm-acknowledge');
    const acknowledgeInput = dialog.querySelector('[data-studio-confirm-acknowledge-input]');
    const acknowledgeLabel = dialog.querySelector('[data-studio-confirm-acknowledge-label]');
    const targetRow = document.getElementById('studio-confirm-target');
    const targetInput = dialog.querySelector('[data-studio-confirm-target-input]');
    const targetLabel = dialog.querySelector('[data-studio-confirm-target-label]');
    const cancelButton = dialog.querySelector('[data-studio-confirm-cancel]');
    const acceptButton = dialog.querySelector('[data-studio-confirm-accept]');
    const actionsRow = dialog.querySelector('.studio-confirm-actions');

    let pendingForm = null;
    let pendingSubmitter = null;
    let resolvePending = null;
    let expectedTarget = null;
    let busy = false;
    let choiceButtons = [];

    // ----------------------------------------------------------------------
    // Option plumbing: data attributes on the form -> dialog configuration.
    // ----------------------------------------------------------------------
    const LEVELS = new Set(['info', 'warning', 'danger']);

    const levelOf = form => {
        const explicit = form?.dataset.confirmLevel;
        if (explicit && LEVELS.has(explicit)) return explicit;
        if (form?.hasAttribute('data-confirm-danger')) return 'danger';
        return 'warning';
    };

    const optionsFromForm = form => ({
        title: form.dataset.confirmTitle || 'Confirm action',
        message: form.dataset.confirmMessage || 'Are you sure you want to continue?',
        confirmLabel: form.dataset.confirmLabel || 'Confirm',
        cancelLabel: form.dataset.confirmCancelLabel || 'Cancel',
        loadingLabel: form.dataset.confirmLoadingLabel || form.dataset.confirmLabel || 'Confirm',
        level: levelOf(form),
        details: form.dataset.confirmDetails || '',
        acknowledge: form.dataset.confirmAcknowledge || '',
        acknowledgeField: form.dataset.confirmAcknowledgeField || '',
        acknowledgeValue: form.dataset.confirmAcknowledgeValue || 'yes',
        target: form.dataset.confirmTarget || null,
        targetHint: form.dataset.confirmTargetHint || '',
    });

    // ----------------------------------------------------------------------
    // Rendering.
    // ----------------------------------------------------------------------
    const setLevel = level => {
        dialog.classList.toggle('is-info', level === 'info');
        dialog.classList.toggle('is-warning', level === 'warning');
        dialog.classList.toggle('is-danger', level === 'danger');
        acceptButton.classList.toggle('is-danger', level === 'danger');
        acceptButton.classList.toggle('btn-primary', level !== 'danger');
    };    const removeChoiceButtons = () => {
        choiceButtons.forEach(button => button.remove());
        choiceButtons = [];
    };

    const buildChoiceButtons = choices => {
        removeChoiceButtons();
        choices.forEach(choice => {
            if (!choice || typeof choice.label !== 'string') return;
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn' + (choice.level === 'danger' ? ' is-danger' : ' btn-primary');
            button.textContent = choice.label;
            button.addEventListener('click', () => finish(choice.value));
            actionsRow.insertBefore(button, acceptButton);
            choiceButtons.push(button);
        });
    };

    const renderChoices = raw => {
        if (!raw) return;
        try {
            const parsed = JSON.parse(raw);
            if (Array.isArray(parsed) && parsed.length > 0) buildChoiceButtons(parsed);
        } catch {
            // Malformed JSON: the plain confirm/accept pair stays.
        }
    };

    const syncAcceptState = () => {
        const acknowledgeReady = !acknowledgeRow || acknowledgeRow.hidden || acknowledgeInput.checked;
        const targetReady = expectedTarget === null || targetInput.value === expectedTarget;
        acceptButton.disabled = busy || !acknowledgeReady || !targetReady;
    };

    const configure = options => {
        title.textContent = options.title;
        message.textContent = options.message;
        setLevel(options.level);

        if (icon) icon.textContent = options.level === 'danger' ? '!' : options.level === 'info' ? 'i' : '?';

        if (details) {
            if (options.details) {
                details.textContent = options.details;
                details.hidden = false;
            } else {
                details.textContent = '';
                details.hidden = true;
            }
        }

        if (acknowledgeRow && acknowledgeInput && acknowledgeLabel) {
            if (options.acknowledge) {
                acknowledgeLabel.textContent = options.acknowledge;
                acknowledgeInput.checked = false;
                acknowledgeRow.hidden = false;
            } else {
                acknowledgeLabel.textContent = '';
                acknowledgeInput.checked = false;
                acknowledgeRow.hidden = true;
            }
        }

        expectedTarget = options.target !== null && targetInput ? options.target : null;
        if (targetRow && targetInput && targetLabel) {
            if (options.target) {
                targetLabel.textContent = options.targetHint || `Type "${options.target}" exactly to confirm.`;
                targetInput.value = '';
                targetRow.hidden = false;
            } else {
                targetLabel.textContent = '';
                targetInput.value = '';
                targetRow.hidden = true;
            }
        }

        cancelButton.textContent = options.cancelLabel;
        acceptButton.textContent = options.confirmLabel;
        acceptButton.dataset.loadingLabel = options.loadingLabel;
        acceptButton.disabled = false;
        cancelButton.disabled = false;
    };

    // ----------------------------------------------------------------------
    // Open / close lifecycle.
    // ----------------------------------------------------------------------
    const focusFirstField = () => {
        if (targetRow && !targetRow.hidden) targetInput.focus();
        else if (acknowledgeRow && !acknowledgeRow.hidden) acknowledgeInput.focus();
        else if (dialog.classList.contains('is-danger')) cancelButton.focus();
        else acceptButton.focus();
    };

    const open = options => new Promise(resolve => {
        if (busy) {
            resolve(false);
            return;
        }
        resolvePending = resolve;
        configure(options);
        renderChoices(options.choices);
        syncAcceptState();
        dialog.showModal();
        document.body.classList.add('studio-dialog-open');
        focusFirstField();
    });

    const clearPending = () => {
        pendingForm = null;
        pendingSubmitter = null;
        document.body.classList.remove('studio-dialog-open');
        busy = false;
        expectedTarget = null;
        removeChoiceButtons();
        acceptButton.disabled = false;
        cancelButton.disabled = false;
        if (resolvePending) {
            resolvePending(false);
            resolvePending = null;
        }
    };

    const setBusy = () => {
        busy = true;
        cancelButton.disabled = true;
        choiceButtons.forEach(button => { button.disabled = true; });
        acceptButton.disabled = true;
        acceptButton.textContent = acceptButton.dataset.loadingLabel || acceptButton.textContent;
        dialog.classList.add('is-busy');
    };

    // Accept (or a choice button) was activated: satisfy the managed fields on
    // the pending form, then submit it. The dialog stays open in a busy state
    // until the navigation happens, preventing double submissions.
    const finish = value => {
        const form = pendingForm;
        if (resolvePending) {
            const resolve = resolvePending;
            resolvePending = null;
            resolve(value === undefined ? true : value);
        }
        if (!form) {
            // Programmatic use: report the outcome and close.
            dialog.close('confirm');
            return;
        }
        if (!form.isConnected) {
            dialog.close('cancel');
            return;
        }
        if (acknowledgeRow && !acknowledgeRow.hidden && form.dataset.confirmAcknowledgeField) {
            let field = form.querySelector(`input[name="${CSS.escape(form.dataset.confirmAcknowledgeField)}"]`);
            if (!field) {
                field = document.createElement('input');
                field.type = 'hidden';
                field.name = form.dataset.confirmAcknowledgeField;
                form.appendChild(field);
            }
            field.value = form.dataset.confirmAcknowledgeValue || 'yes';
        }
        if (value !== undefined && form.dataset.confirmChoiceName) {
            let field = form.querySelector(`input[name="${CSS.escape(form.dataset.confirmChoiceName)}"]`);
            if (!field) {
                field = document.createElement('input');
                field.type = 'hidden';
                field.name = form.dataset.confirmChoiceName;
                form.appendChild(field);
            }
            field.value = String(value);
        }
        if (expectedTarget !== null && targetInput) {
            let field = form.querySelector('input[name="confirmation"]');
            if (!field) {
                field = document.createElement('input');
                field.type = 'hidden';
                field.name = 'confirmation';
                form.appendChild(field);
            }
            field.value = targetInput.value;
        }
        form.dataset.confirmed = 'true';
        setBusy();
        // The dialog stays open in its busy state until the navigation happens;
        // closing it now would reset the state before the request leaves.
        if (pendingSubmitter && pendingSubmitter.form === form) form.requestSubmit(pendingSubmitter);
        else form.requestSubmit();
    };

    // ----------------------------------------------------------------------
    // Events.
    // ----------------------------------------------------------------------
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
        const options = optionsFromForm(form);
        void open(options);
    });

    cancelButton.addEventListener('click', () => dialog.close('cancel'));

    acceptButton.addEventListener('click', () => {
        if (acceptButton.disabled) return;
        if (acknowledgeRow && !acknowledgeRow.hidden && !acknowledgeInput.checked) return;
        if (expectedTarget !== null && targetInput && targetInput.value !== expectedTarget) return;
        finish();
    });

    if (acknowledgeInput) acknowledgeInput.addEventListener('change', syncAcceptState);
    if (targetInput) {
        targetInput.addEventListener('input', syncAcceptState);

        targetInput.addEventListener('keydown', event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                if (!acceptButton.disabled) finish();
            }
        });
    }

    dialog.addEventListener('cancel', () => clearPending());
    dialog.addEventListener('close', () => {
        dialog.classList.remove('is-busy');
        clearPending();
    });
    dialog.addEventListener('click', event => {
        if (event.target === dialog) dialog.close('cancel');
    });

    // ----------------------------------------------------------------------
    // Programmatic API.
    //   StudioConfirm.confirm({title, message, level, details, acknowledge,
    //     target, targetHint, confirmLabel, cancelLabel, loadingLabel, choices})
    //   -> Promise<boolean|string> (false on cancel, true/value on accept).
    //   StudioConfirm.info({...}) — informational variant, level defaults to info.
    // ----------------------------------------------------------------------
    window.StudioConfirm = {
        confirm: options => open({ ...options }),
        info: options => open({ level: 'info', confirmLabel: 'OK', ...options }),
    };
})();
