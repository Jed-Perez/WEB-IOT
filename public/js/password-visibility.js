(() => {
    "use strict";
    document.querySelectorAll('[data-password-toggle]').forEach((button) => {
        const input = document.getElementById(button.dataset.passwordToggle);
        if (!input || input.type !== 'password') return;
        const setVisible = (visible) => {
            input.type = visible ? 'text' : 'password';
            button.textContent = visible ? 'Hide' : 'Show';
            button.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
            button.setAttribute('aria-pressed', String(visible));
        };
        button.hidden = false;
        input.parentElement.classList.add('has-password-toggle');
        button.addEventListener('click', () => setVisible(input.type === 'password'));
        input.form?.addEventListener('reset', () => setVisible(false));
        input.form?.addEventListener('submit', () => setVisible(false));
        input.closest('dialog')?.addEventListener('close', () => setVisible(false));
    });
})();
