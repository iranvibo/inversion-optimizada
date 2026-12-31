import Echo from 'laravel-echo';

import Pusher from 'pusher-js';
window.Pusher = Pusher;

// En producción HTTPS, Nginx publica Reverb en /app del mismo dominio.
const useProxy = import.meta.env.PROD && window.location.protocol === 'https:';

window.Echo = new Echo({
    broadcaster: 'reverb',
    key: import.meta.env.VITE_REVERB_APP_KEY,
    wsHost: useProxy ? window.location.hostname : import.meta.env.VITE_REVERB_HOST,
    wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
    wssPort: useProxy ? (window.location.port || 443) : import.meta.env.VITE_REVERB_PORT ?? 443,
    forceTLS: useProxy || (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
    enabledTransports: ['ws', 'wss'],
});
