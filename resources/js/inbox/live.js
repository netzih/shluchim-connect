import { useEffect, useState } from 'react';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { request } from './api.js';

let echo = null;

/**
 * Connects to the Reverb server described by `settings` (from /api/v1/me), once per page.
 * Empty host, port or scheme mean "the same as this page", for Reverb behind the site's own proxy.
 */
export function liveConnection(settings) {
    if (echo || !settings?.key) {
        return echo;
    }

    const secure = (settings.scheme || window.location.protocol.replace(':', '')) === 'https';
    const port = settings.port || Number(window.location.port) || (secure ? 443 : 80);

    echo = new Echo({
        broadcaster: 'reverb',
        Pusher,
        key: settings.key,
        wsHost: settings.host || window.location.hostname,
        wsPort: port,
        wssPort: port,
        wsPath: settings.path || '',
        forceTLS: secure,
        enabledTransports: ['ws', 'wss'],
        // Sign in to private channels with the inbox's session cookie and XSRF token.
        channelAuthorization: {
            customHandler: ({ socketId, channelName }, callback) => {
                request('POST', '/api/broadcasting/auth', { socket_id: socketId, channel_name: channelName })
                    .then((data) => callback(null, data))
                    .catch((error) => callback(error, null));
            },
        },
    });

    return echo;
}

/**
 * Listens for changes to one organization's inbox.
 *
 * `live` is true while the channel is subscribed, so polling can slow down; `change` is the latest
 * `{ conversations: [ids], voicemails: bool }` announcement, a new object each time.
 */
export function useLiveInbox(settings, organizationId) {
    const [live, setLive] = useState(false);
    const [change, setChange] = useState(null);
    const key = settings?.key;

    useEffect(() => {
        const connection = liveConnection(settings);
        if (!connection || !organizationId) {
            return undefined;
        }

        const name = `organizations.${organizationId}`;
        const socket = connection.connector.pusher.connection;
        const onStateChange = ({ current }) => {
            if (current !== 'connected') setLive(false);
        };
        socket.bind('state_change', onStateChange);

        connection
            .private(name)
            .subscribed(() => setLive(true))
            .error(() => setLive(false))
            .listen('.inbox.changed', (event) => setChange({ conversations: event.conversations ?? [], voicemails: !!event.voicemails }));

        return () => {
            socket.unbind('state_change', onStateChange);
            connection.leave(name);
            setLive(false);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key, organizationId]);

    return { live, change };
}
