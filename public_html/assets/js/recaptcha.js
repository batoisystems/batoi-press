'use strict';

document.querySelectorAll('[data-bp-recaptcha-key]').forEach(verification => {
    const form = verification.closest('form');
    if (!form || verification.dataset.bpBound) return;
    verification.dataset.bpBound = '1';

    const token = verification.querySelector('input');
    const notice = verification.querySelector('[role="alert"]');
    let pending = false;
    let verified = false;

    form.addEventListener('submit', async event => {
        if (verified) return;
        event.preventDefault();
        if (pending) return;
        pending = true;
        notice.hidden = true;
        const submitter = event.submitter;
        let timeout;
        try {
            const api = window.grecaptcha;
            if (!api) throw new Error('reCAPTCHA unavailable');
            token.value = await Promise.race([
                new Promise((resolve, reject) => api.ready(() => {
                    Promise.resolve()
                        .then(() => api.execute(verification.dataset.bpRecaptchaKey, { action: verification.dataset.bpRecaptchaAction }))
                        .then(resolve, reject);
                })),
                new Promise((resolve, reject) => {
                    timeout = setTimeout(() => reject(new Error('reCAPTCHA timed out')), 12000);
                }),
            ]);
            if (!token.value) throw new Error('reCAPTCHA returned no token');
            verified = true;
            form.requestSubmit(submitter ?? undefined);
        } catch {
            notice.textContent = 'Human verification could not finish. Check your connection and submit again.';
            notice.hidden = false;
        } finally {
            clearTimeout(timeout);
            verified = false;
            pending = false;
            token.value = '';
        }
    });
});
