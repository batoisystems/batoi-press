'use strict';

const countdowns = [...document.querySelectorAll('[data-bp-countdown]')].map(time => ({
    time,
    end: Date.parse(time.dateTime),
    display: document.createElement('span'),
})).filter(countdown => Number.isFinite(countdown.end));

for (const { time, display } of countdowns) {
    time.before(display, document.createTextNode(' · '));
}

function updateCountdowns() {
    const now = Date.now();
    let running = false;
    for (const { end, display } of countdowns) {
        const total = Math.max(0, Math.ceil((end - now) / 1000));
        if (total === 0) {
            display.textContent = 'Countdown complete';
            continue;
        }
        running = true;
        const days = Math.floor(total / 86400);
        const hours = Math.floor(total / 3600) % 24;
        const minutes = Math.floor(total / 60) % 60;
        const seconds = total % 60;
        display.textContent = (days ? `${days}d ` : '') + `${hours}h ${minutes}m ${seconds}s`;
    }
    if (running) window.setTimeout(updateCountdowns, 1000);
}

updateCountdowns();
