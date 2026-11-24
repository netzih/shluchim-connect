// Service worker for the Connect inbox: makes "Add to Home Screen" work and shows alerts.
// v2
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

// Network-first: the inbox is live data, so nothing is served stale. This handler exists so the app is installable.
self.addEventListener('fetch', () => {});

function setBadge(count) {
    if (typeof count !== 'number' || !self.navigator.setAppBadge) {
        return Promise.resolve();
    }
    return (count > 0 ? self.navigator.setAppBadge(count) : self.navigator.clearAppBadge()).catch(() => {});
}

// Every push must show a notification; iPhones stop delivering alerts to apps that push silently.
self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch {
        data = { body: event.data ? event.data.text() : '' };
    }

    event.waitUntil(
        Promise.all([
            self.registration.showNotification(data.title || 'Shluchim Connect', {
                body: data.body || '',
                tag: data.tag,
                icon: '/app-icons/icon-192.png',
                badge: '/app-icons/icon-192.png',
                data: { url: data.url || '/app' },
            }),
            setBadge(data.badge),
        ]),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL(event.notification.data?.url || '/app', self.location.origin);

    event.waitUntil(
        (async () => {
            const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
            const open = windows.find((client) => new URL(client.url).pathname.startsWith('/app'));

            if (open) {
                await open.focus();
                open.postMessage({ type: 'open', url: url.pathname + url.search });
                return;
            }

            await self.clients.openWindow(url.href);
        })(),
    );
});
