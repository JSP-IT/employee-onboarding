// Progressive enhancements. Every page works without JavaScript.

// Ask for confirmation before submitting forms marked with data-confirm (deleting, archiving, reopening).
document.addEventListener('submit', (event) => {
    const message = event.target instanceof HTMLFormElement ? event.target.dataset.confirm : undefined;
    if (message && !window.confirm(message)) {
        event.preventDefault();
    }
});

// After a form that returns to a part of the page (#workspace-result), move the focus there, so that screen readers
// read what happened. Only elements marked with data-focus-target take the focus.
const focusTarget = window.location.hash ? document.getElementById(window.location.hash.slice(1)) : null;
if (focusTarget && focusTarget.hasAttribute('data-focus-target') && focusTarget.textContent.trim() !== '') {
    focusTarget.focus();
}

// Show only the fields that apply to the selected option: <div data-show-when="renewal_type" data-show-values="automatic manual">.
function updateConditionalFields() {
    document.querySelectorAll('[data-show-when]').forEach((element) => {
        const name = element.dataset.showWhen;
        const control = document.querySelector(`select[name="${name}"], input[name="${name}"]:checked`);
        if (!control) {
            return;
        }
        const values = (element.dataset.showValues || '').split(' ');
        const visible = values.includes(control.value);
        element.hidden = !visible;
        element.querySelectorAll('input, select, textarea').forEach((input) => {
            input.disabled = !visible;
        });
    });
}

document.addEventListener('change', (event) => {
    if (event.target instanceof HTMLSelectElement || event.target instanceof HTMLInputElement) {
        updateConditionalFields();
    }
});
updateConditionalFields();
