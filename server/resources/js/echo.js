import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;

// Live updates are optional: without a key the pages fall back to their slow poll.
// The server puts its public socket settings in the page (layouts/base.blade.php), read here at runtime.
const config = JSON.parse(document.querySelector('meta[name="pusher-config"]')?.content || '{}');

if (config.key) {
    window.Echo = new Echo({
        broadcaster: 'pusher',
        key: config.key,
        cluster: config.cluster,
        wsHost: config.host,
        wsPort: config.port,
        wssPort: config.port,
        forceTLS: config.tls,
        enabledTransports: ['ws', 'wss'],
    });
}
