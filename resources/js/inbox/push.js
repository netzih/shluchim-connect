/**
 * Web Push helpers. On iPhone and iPad, alerts only work in the Home Screen app (iOS 16.4+), not in Safari itself.
 */
export function pushSupport() {
    const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    if (supported) return 'supported';

    const ios = /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    return ios && !standalone ? 'ios-install' : 'unsupported';
}

export function permission() {
    return 'Notification' in window ? Notification.permission : 'default';
}

function keyToBytes(base64) {
    const padded = (base64 + '='.repeat((4 - (base64.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
    return Uint8Array.from(atob(padded), (c) => c.charCodeAt(0));
}

async function registration() {
    if (!('serviceWorker' in navigator)) return null;
    return (await navigator.serviceWorker.getRegistration('/app')) ?? null;
}

export async function currentSubscription() {
    const reg = await registration();
    return reg ? reg.pushManager.getSubscription() : null;
}

/**
 * Must be called straight from a tap: iOS only shows the permission prompt in response to one.
 */
export async function subscribe(publicKey) {
    const result = await Notification.requestPermission();
    if (result !== 'granted') {
        throw new Error(result === 'denied' ? 'denied' : 'dismissed');
    }

    const reg = (await registration()) ?? (await navigator.serviceWorker.ready);
    const existing = await reg.pushManager.getSubscription();
    if (existing) return existing;

    return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyToBytes(publicKey) });
}

export function subscriptionBody(subscription, choices = {}) {
    const json = subscription.toJSON();
    const encodings = window.PushManager?.supportedContentEncodings ?? ['aes128gcm'];
    return {
        endpoint: json.endpoint,
        keys: json.keys,
        content_encoding: encodings.includes('aes128gcm') ? 'aes128gcm' : 'aesgcm',
        ...choices,
    };
}

export function setBadge(count) {
    if (!navigator.setAppBadge) return;
    (count > 0 ? navigator.setAppBadge(count) : navigator.clearAppBadge()).catch(() => {});
}
