import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;

// Live updates are optional: without a key the pages fall back to their slow poll.
const env = import.meta.env;

if (env.VITE_PUSHER_APP_KEY) {
    window.Echo = new Echo({
        broadcaster: 'pusher',
        key: env.VITE_PUSHER_APP_KEY,
        cluster: env.VITE_PUSHER_APP_CLUSTER || 'mt1',
        wsHost: env.VITE_PUSHER_HOST || undefined,
        wsPort: Number(env.VITE_PUSHER_PORT || 80),
        wssPort: Number(env.VITE_PUSHER_PORT || 443),
        forceTLS: (env.VITE_PUSHER_SCHEME || 'https') === 'https',
        enabledTransports: ['ws', 'wss'],
    });
}
