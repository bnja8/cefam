// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
// Disables the login button for the server-assigned cooldown after rejected credentials.
export const initializeLoginCooldown = () => {
    const form = document.querySelector('[data-login-form]');
    const button = form?.querySelector('[data-login-submit]');
    const label = button?.querySelector('[data-login-button-label]');
    const countdown = form?.querySelector('[data-login-cooldown]');
    const remainingAtRender = Number(countdown?.dataset.remaining ?? 0);

    if (!form || !button || !label || !countdown || !Number.isFinite(remainingAtRender)) return;

    const originalLabel = button.dataset.defaultLabel || label.textContent;
    const until = Date.now() + remainingAtRender * 1000;
    let timer = null;

    const formatRemaining = (seconds) => {
        const minutes = Math.floor(seconds / 60);
        const remainingSeconds = seconds % 60;
        return `${String(minutes).padStart(2, '0')}:${String(remainingSeconds).padStart(2, '0')}`;
    };

    const updateCountdown = () => {
        const seconds = Math.max(0, Math.ceil((until - Date.now()) / 1000));
        if (seconds === 0) {
            button.disabled = false;
            label.textContent = originalLabel;
            countdown.textContent = 'Ya puedes volver a intentarlo.';
            if (timer !== null) window.clearInterval(timer);
            return;
        }

        button.disabled = true;
        label.textContent = `Espera ${formatRemaining(seconds)}`;
        countdown.textContent = `Podrás volver a intentarlo en ${formatRemaining(seconds)}.`;
    };

    updateCountdown();
    timer = window.setInterval(updateCountdown, 1000);
};
