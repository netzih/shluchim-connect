/**
 * In-app calling through the organization's provider: the Twilio Voice SDK or the Telnyx WebRTC SDK.
 * One client per organization, created on the first call. Both are wrapped in the same small call object
 * (on, mute, sendDigits, disconnect), which is the shape ActiveCall uses.
 */
import { api } from './api.js';

let client = null;

async function twilioClient(org, token) {
    const { Device } = await import('@twilio/voice-sdk');
    const device = new Device(token, { codecPreferences: ['opus', 'pcmu'], closeProtection: 'A call is in progress. Leave anyway?' });

    device.on('tokenWillExpire', async () => {
        try {
            device.updateToken((await api.voiceToken(org)).token);
        } catch {
            // The next call will fetch a fresh token.
        }
    });

    return {
        // Twilio's Call already has the shape ActiveCall uses.
        connect: (to) => device.connect({ params: { To: to } }),
        destroy: () => device.destroy(),
    };
}

/**
 * Telnyx sign-in tokens last 24 hours; a client older than this is replaced before the next call.
 */
const TELNYX_CLIENT_MAX_AGE_MS = 20 * 60 * 60 * 1000;

async function telnyxClient(token, number) {
    const { TelnyxRTC } = await import('@telnyx/webrtc');
    const rtc = new TelnyxRTC({ login_token: token });
    const audio = document.createElement('audio');
    audio.autoplay = true;
    document.body.appendChild(audio);
    rtc.remoteElement = audio;

    const calls = new Map();

    rtc.on('telnyx.notification', (notification) => {
        if (notification.type !== 'callUpdate') return;
        calls.get(notification.call.id)?.update(notification.call);
    });

    await new Promise((resolve, reject) => {
        rtc.on('telnyx.ready', resolve);
        rtc.on('telnyx.error', (error) => {
            calls.forEach((call) => call.fail(error));
            reject(error);
        });
        rtc.connect();
    });

    return {
        createdAt: Date.now(),
        connect(to) {
            const call = wrapTelnyxCall(rtc.newCall({ destinationNumber: to, callerNumber: number, audio: true, video: false }));
            calls.set(call.id, call);
            return call;
        },
        destroy() {
            rtc.disconnect();
            audio.remove();
        },
    };
}

/**
 * Turns Telnyx call states into the events Twilio's Call emits.
 */
function wrapTelnyxCall(telnyxCall) {
    const listeners = {};
    const emit = (event, ...args) => (listeners[event] || []).forEach((listener) => listener(...args));
    let lastState = null;
    let muted = false;

    return {
        id: telnyxCall.id,
        on(event, listener) {
            (listeners[event] ||= []).push(listener);
        },
        update(call) {
            if (call.state === lastState) return;
            lastState = call.state;

            if (call.state === 'ringing' || call.state === 'early') emit('ringing');
            else if (call.state === 'active') emit('accept');
            else if (call.state === 'hangup' || call.state === 'destroy') emit('disconnect');
        },
        fail(error) {
            emit('error', error);
        },
        mute(shouldMute) {
            if (shouldMute) telnyxCall.muteAudio();
            else telnyxCall.unmuteAudio();
            muted = shouldMute;
            emit('mute', muted);
        },
        sendDigits(digits) {
            telnyxCall.dtmf(digits);
        },
        disconnect() {
            telnyxCall.hangup();
        },
    };
}

async function clientFor(org) {
    const stale = client?.provider === 'telnyx' && Date.now() - client.createdAt > TELNYX_CLIENT_MAX_AGE_MS;
    if (client && client.org === org && !stale) return client;

    client?.destroy();
    client = null;

    // Loaded on first use so the inbox itself stays small.
    const { provider, token, number } = await api.voiceToken(org);
    const created = provider === 'telnyx' ? await telnyxClient(token, number) : await twilioClient(org, token);
    client = { ...created, org, provider, createdAt: created.createdAt ?? Date.now() };

    return client;
}

export async function connectFromApp(org, to) {
    return (await clientFor(org)).connect(to);
}

const METHOD_KEY = 'connect.callMethod';

export function preferredMethod() {
    try {
        const saved = localStorage.getItem(METHOD_KEY);
        if (saved === 'app' || saved === 'phone') return saved;
    } catch {
        // Fall through to the default.
    }
    // Phones default to ringing the real phone (works with Bluetooth and the lock screen); computers call from the app.
    return window.matchMedia('(pointer: coarse)').matches ? 'phone' : 'app';
}

export function rememberMethod(method) {
    try {
        localStorage.setItem(METHOD_KEY, method);
    } catch {
        // Private browsing: the choice just won't persist.
    }
}
