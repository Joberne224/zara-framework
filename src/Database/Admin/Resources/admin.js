document.addEventListener('submit', (event) => {
    const form = event.target.closest('form[data-confirm-message]');
    if (!form) return;

    const targetName = form.dataset.confirmTarget;
    if (targetName) {
        const enteredName = window.prompt(`Type "${targetName}" exactly to confirm.`);
        if (enteredName !== targetName) {
            event.preventDefault();
            return;
        }
        const confirmation = form.querySelector('input[name="confirmation"]');
        if (confirmation) confirmation.value = enteredName;
    }

    if (!window.confirm(form.dataset.confirmMessage || 'Confirm this operation?')) {
        event.preventDefault();
    }
});
