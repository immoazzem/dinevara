import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

// Realtime (P2B-03): Reverb is the primary transport. Every screen
// keeps its Livewire polling fallback, so when the socket is down the
// badge flips to "Polling live" and the restaurant keeps working.
if (import.meta.env.VITE_REVERB_APP_KEY) {
    window.Pusher = Pusher;
    window.Echo = new Echo({
        broadcaster: 'reverb',
        key: import.meta.env.VITE_REVERB_APP_KEY,
        wsHost: import.meta.env.VITE_REVERB_HOST ?? window.location.hostname,
        wsPort: import.meta.env.VITE_REVERB_PORT ?? 8080,
        wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
        forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
        enabledTransports: ['ws', 'wss'],
    });
}

window.dinevaraRealtime = function (channel, events, refresh, badgeEl) {
    const setBadge = (live) => {
        if (badgeEl) badgeEl.textContent = live
            ? (badgeEl.dataset.liveText ?? 'Realtime live')
            : (badgeEl.dataset.pollingText ?? 'Polling live');
    };
    if (!window.Echo) {
        setBadge(false);
        return;
    }
    const connection = window.Echo.connector?.pusher?.connection;
    if (connection) {
        connection.bind('connected', () => setBadge(true));
        connection.bind('disconnected', () => setBadge(false));
        connection.bind('unavailable', () => setBadge(false));
        connection.bind('failed', () => setBadge(false));
    }
    const subscription = window.Echo.private(channel);
    events.forEach((name) => subscription.listen('.' + name, () => refresh()));
};
