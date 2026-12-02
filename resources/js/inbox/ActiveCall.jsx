import { useEffect, useRef, useState } from 'react';
import { connectFromApp } from './browserCall.js';
import { duration } from './format.js';
import { CloseIcon, PhoneIcon } from './icons.jsx';
import { useInbox } from './Shell.jsx';

const KEYS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'];

function errorMessage(error) {
    const text = `${error?.name || ''} ${error?.message || ''}`;
    if (/permission|notallowed|31401|31208/i.test(text)) {
        return 'Microphone access is blocked. Allow the microphone for this app, then try again.';
    }
    return error?.message || 'The call could not be connected.';
}

/**
 * The in-call screen for calls placed from the app. Stays on top while you move around the inbox.
 */
export default function ActiveCall({ to, label, onDone }) {
    const { org } = useInbox();
    const callRef = useRef(null);
    const started = useRef(false);
    const [status, setStatus] = useState('connecting');
    const [startedAt, setStartedAt] = useState(null);
    const [now, setNow] = useState(Date.now());
    const [muted, setMuted] = useState(false);
    const [keypad, setKeypad] = useState(false);
    const [typed, setTyped] = useState('');
    const [error, setError] = useState('');

    useEffect(() => {
        if (started.current) return;
        started.current = true;

        (async () => {
            try {
                const call = await connectFromApp(org.slug, to);
                callRef.current = call;
                call.on('ringing', () => setStatus('ringing'));
                call.on('accept', () => {
                    setStatus('open');
                    setStartedAt(Date.now());
                });
                call.on('mute', (isMuted) => setMuted(isMuted));
                call.on('disconnect', () => setStatus('ended'));
                call.on('cancel', () => setStatus('ended'));
                call.on('reject', () => setStatus('ended'));
                call.on('error', (e) => {
                    setError(errorMessage(e));
                    setStatus('ended');
                });
            } catch (e) {
                setError(errorMessage(e));
                setStatus('ended');
            }
        })();
    }, [org.slug, to]);

    useEffect(() => {
        if (status !== 'open') return undefined;
        const timer = setInterval(() => setNow(Date.now()), 1000);
        return () => clearInterval(timer);
    }, [status]);

    useEffect(() => {
        if (status !== 'ended' || error) return undefined;
        const timer = setTimeout(onDone, 1500);
        return () => clearTimeout(timer);
    }, [status, error, onDone]);

    const elapsed = startedAt ? duration((now - startedAt) / 1000) : null;
    const statusText = {
        connecting: 'Connecting…',
        ringing: 'Ringing…',
        open: elapsed,
        ended: error ? 'Call failed' : `Call ended${elapsed ? ` · ${elapsed}` : ''}`,
    }[status];

    function press(key) {
        callRef.current?.sendDigits(key);
        setTyped((t) => (t + key).slice(-20));
    }

    function hangUp() {
        if (callRef.current && status !== 'ended') callRef.current.disconnect();
        else onDone();
    }

    return (
        <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/40 md:items-center">
            <div className="safe-bottom safe-top flex h-full w-full flex-col items-center justify-between bg-brand-deep px-6 py-10 text-white md:h-auto md:max-w-sm md:rounded-3xl md:py-8">
                <div className="text-center">
                    <p className="text-sm text-white/70">Calling as {org.number || org.name}</p>
                    <h2 className="mt-2 text-3xl font-light">{label || to}</h2>
                    <p className="mt-2 text-white/80">{keypad && typed ? typed : statusText}</p>
                    {error && <p className="mx-auto mt-4 max-w-xs rounded-lg bg-red-500/20 px-3 py-2 text-sm text-red-200">{error}</p>}
                </div>

                {keypad ? (
                    <div className="my-6 grid grid-cols-3 gap-4">
                        {KEYS.map((key) => (
                            <button key={key} onClick={() => press(key)} className="h-16 w-16 rounded-full bg-white/10 text-2xl active:bg-white/25">
                                {key}
                            </button>
                        ))}
                    </div>
                ) : (
                    <div className="my-6 flex gap-8">
                        <button
                            onClick={() => callRef.current?.mute(!muted)}
                            disabled={status !== 'open'}
                            className={`flex h-16 w-16 flex-col items-center justify-center rounded-full text-xs disabled:opacity-30 ${muted ? 'bg-white text-ink' : 'bg-white/10'}`}
                        >
                            {muted ? 'Unmute' : 'Mute'}
                        </button>
                        <button
                            onClick={() => setKeypad(true)}
                            disabled={status === 'ended'}
                            className="flex h-16 w-16 items-center justify-center rounded-full bg-white/10 text-xs disabled:opacity-30"
                        >
                            Keypad
                        </button>
                    </div>
                )}

                <div className="flex flex-col items-center gap-3">
                    <button
                        onClick={hangUp}
                        className={`flex h-16 w-16 items-center justify-center rounded-full ${status === 'ended' ? 'bg-white/20' : 'bg-red-600 active:bg-red-700'}`}
                        aria-label={status === 'ended' ? 'Close' : 'Hang up'}
                    >
                        {status === 'ended' ? <CloseIcon className="h-7 w-7" /> : <PhoneIcon className="h-7 w-7 rotate-[135deg]" />}
                    </button>
                    {keypad && (
                        <button onClick={() => setKeypad(false)} className="text-sm text-white/80">
                            Hide keypad
                        </button>
                    )}
                </div>
            </div>
        </div>
    );
}
