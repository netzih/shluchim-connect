import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router';
import { api } from './api.js';
import { useInbox } from './Shell.jsx';
import { preferredMethod, rememberMethod } from './browserCall.js';

export function PhoneIcon({ className = 'h-5 w-5' }) {
    return (
        <svg viewBox="0 0 24 24" className={className} fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2z" />
        </svg>
    );
}

/**
 * Asks for, or changes, the phone that rings when this person places a call.
 */
export function MyPhoneForm({ onSaved, onCancel, intro }) {
    const { me, refreshMe } = useInbox();
    const [phone, setPhone] = useState(me.phone_display || '');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');

    async function save(event) {
        event.preventDefault();
        setSaving(true);
        setError('');
        try {
            await api.updateMe({ phone });
            await refreshMe();
            onSaved?.();
        } catch (e) {
            setError(e.errors?.phone?.[0] || e.message);
        } finally {
            setSaving(false);
        }
    }

    return (
        <form onSubmit={save} className="space-y-3">
            {intro && <p className="text-slate-600">{intro}</p>}
            <input
                type="tel"
                inputMode="tel"
                autoComplete="tel"
                value={phone}
                onChange={(e) => setPhone(e.target.value)}
                placeholder="Your cell number"
                className="w-full rounded-xl border border-slate-300 px-4 py-3 text-lg outline-none focus:border-blue-500"
                autoFocus
            />
            {error && <p className="text-sm text-red-600">{error}</p>}
            <div className="flex gap-2">
                <button disabled={saving || !phone.trim()} className="flex-1 rounded-xl bg-blue-600 px-4 py-3 font-semibold text-white disabled:opacity-50">
                    {saving ? 'Saving…' : 'Save'}
                </button>
                {onCancel && (
                    <button type="button" onClick={onCancel} className="rounded-xl px-4 py-3 font-medium text-slate-600 active:bg-slate-100">
                        Cancel
                    </button>
                )}
            </div>
        </form>
    );
}

/**
 * The sheet that appears after tapping Call. `call` is { to, label } from Shell.
 */
export function CallSheet({ call, onClose }) {
    const { me, org, startAppCall } = useInbox();
    const [method] = useState(preferredMethod);
    const [phase, setPhase] = useState('confirm');
    const [result, setResult] = useState(null);
    const [error, setError] = useState('');
    const autoStarted = useRef(false);

    useEffect(() => {
        if (call.autoStart && !autoStarted.current) {
            autoStarted.current = true;
            ringMyPhone();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    function callFromApp() {
        rememberMethod('app');
        onClose();
        startAppCall(call.to, call.label);
    }

    async function ringMyPhone() {
        rememberMethod('phone');
        if (!me.phone) {
            setPhase('need-phone');
            return;
        }
        setPhase('placing');
        setError('');
        try {
            setResult(await api.placeCall(org.slug, call.to));
            setPhase('ringing');
        } catch (e) {
            if (e.errors?.phone) {
                setPhase('need-phone');
                return;
            }
            setError(e.errors?.to?.[0] || e.message);
            setPhase('confirm');
        }
    }

    const options = {
        app: {
            title: 'Call from this device',
            hint: 'Talk through this app over the internet using your microphone. Costs less.',
            run: callFromApp,
        },
        phone: {
            title: 'Ring my phone',
            hint: me.phone
                ? `We ring ${me.phone_display}; answer and press 1. Best for Bluetooth, the car, or a locked screen.`
                : 'We ring your cell first, then connect you. Best for Bluetooth, the car, or a locked screen.',
            run: ringMyPhone,
        },
    };
    const order = method === 'app' ? ['app', 'phone'] : ['phone', 'app'];

    return (
        <div className="fixed inset-0 z-40 flex items-end justify-center bg-black/30 md:items-center" onClick={onClose}>
            <div className="safe-bottom w-full max-w-md rounded-t-2xl bg-white p-5 shadow-xl md:rounded-2xl" onClick={(e) => e.stopPropagation()}>
                {phase === 'need-phone' && (
                    <>
                        <h2 className="mb-1 text-lg font-semibold">Which phone should we ring?</h2>
                        <MyPhoneForm
                            intro="We'll call you there first, then connect you. The other person sees the organization's number."
                            onSaved={() => setPhase('confirm')}
                            onCancel={() => setPhase('confirm')}
                        />
                    </>
                )}

                {(phase === 'confirm' || phase === 'placing') && (
                    <>
                        <p className="text-sm text-slate-500">Call as {org.number || org.name}</p>
                        <h2 className="mb-4 text-xl font-semibold">{call.label || call.to}</h2>
                        {error && <p className="mb-3 text-sm text-red-600">{error}</p>}
                        <div className="space-y-2">
                            {order.map((key, index) => (
                                <button
                                    key={key}
                                    onClick={options[key].run}
                                    disabled={phase === 'placing'}
                                    className={`flex w-full items-start gap-3 rounded-xl px-4 py-3 text-left disabled:opacity-50 ${
                                        index === 0 ? 'bg-green-600 text-white active:bg-green-700' : 'border border-slate-200 active:bg-slate-50'
                                    }`}
                                >
                                    <PhoneIcon className="mt-0.5 h-5 w-5 shrink-0" />
                                    <span>
                                        <span className="block font-semibold">
                                            {phase === 'placing' && key === 'phone' ? 'Calling your phone…' : options[key].title}
                                        </span>
                                        <span className={`block text-xs ${index === 0 ? 'text-green-50' : 'text-slate-500'}`}>{options[key].hint}</span>
                                    </span>
                                </button>
                            ))}
                        </div>
                        <div className="mt-3 flex items-center justify-between">
                            {me.phone ? (
                                <button onClick={() => setPhase('need-phone')} className="text-xs text-blue-600">
                                    Change the phone we ring
                                </button>
                            ) : (
                                <span />
                            )}
                            <button onClick={onClose} className="rounded-lg px-3 py-2 text-sm font-medium text-slate-600 active:bg-slate-100">
                                Cancel
                            </button>
                        </div>
                    </>
                )}

                {phase === 'ringing' && (
                    <>
                        <div className="mb-3 flex h-12 w-12 animate-pulse items-center justify-center rounded-full bg-green-100 text-green-700">
                            <PhoneIcon className="h-6 w-6" />
                        </div>
                        <h2 className="mb-1 text-lg font-semibold">Calling your phone…</h2>
                        <p className="mb-4 text-slate-600">
                            Answer the call on <span className="font-medium">{result.ringing}</span> from {org.number}, then press 1 to connect to {call.label || call.to}.
                        </p>
                        <button onClick={onClose} className="w-full rounded-xl bg-slate-100 px-4 py-3 font-medium active:bg-slate-200">
                            Done
                        </button>
                    </>
                )}
            </div>
        </div>
    );
}

const KEYS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '', '0', '⌫'];

function formatTyped(value) {
    const digits = value.replace(/\D/g, '').replace(/^1(?=\d{10})/, '');
    if (digits.length <= 3) return digits;
    if (digits.length <= 6) return `(${digits.slice(0, 3)}) ${digits.slice(3)}`;
    return `(${digits.slice(0, 3)}) ${digits.slice(3, 6)}-${digits.slice(6, 10)}`;
}

/**
 * Keypad screen for calling any number, not just people who have texted.
 */
export default function Dialer() {
    const { me, placeCall } = useInbox();
    const [number, setNumber] = useState('');
    const [changingPhone, setChangingPhone] = useState(false);
    const [method, setMethod] = useState(preferredMethod);
    const digits = number.replace(/\D/g, '');
    const device = window.matchMedia('(pointer: coarse)').matches ? 'this phone' : 'this computer';

    function choose(value) {
        rememberMethod(value);
        setMethod(value);
    }

    function call() {
        if (digits.length >= 10) placeCall(digits, formatTyped(digits), method);
    }

    function press(key) {
        if (key === '⌫') setNumber((n) => n.replace(/\D/g, '').slice(0, -1));
        else if (key) setNumber((n) => (n.replace(/\D/g, '') + key).slice(0, 11));
    }

    return (
        <div className="flex h-full flex-col">
            <header className="safe-top border-b border-slate-200 bg-white/90 backdrop-blur">
                <div className="flex items-center gap-2 px-4 py-3">
                    <Link to="/app" className="-ml-2 rounded-full p-2 text-blue-600 active:bg-slate-100 md:hidden" aria-label="Back">
                        <svg viewBox="0 0 24 24" className="h-6 w-6" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round">
                            <path d="M15 18l-6-6 6-6" />
                        </svg>
                    </Link>
                    <h1 className="text-lg font-semibold">New call</h1>
                </div>
            </header>

            <div className="mx-auto flex w-full max-w-sm flex-1 flex-col overflow-y-auto px-6 py-4">
                <input
                    type="tel"
                    inputMode="tel"
                    value={formatTyped(number)}
                    onChange={(e) => setNumber(e.target.value)}
                    onPaste={(e) => {
                        e.preventDefault();
                        setNumber(e.clipboardData.getData('text').replace(/\D/g, '').slice(-11));
                    }}
                    onKeyDown={(e) => e.key === 'Enter' && call()}
                    placeholder="Enter a number"
                    className="mb-6 w-full bg-transparent text-center text-3xl font-light tracking-wide outline-none placeholder:text-slate-300"
                />

                <div className="mb-6 grid grid-cols-3 gap-4">
                    {KEYS.map((key, index) =>
                        key ? (
                            <button
                                key={key}
                                onClick={() => press(key)}
                                className={`mx-auto flex h-16 w-16 items-center justify-center rounded-full text-2xl ${key === '⌫' ? 'text-slate-500 active:bg-slate-100' : 'bg-slate-100 active:bg-slate-200'}`}
                                aria-label={key === '⌫' ? 'Delete' : key}
                            >
                                {key}
                            </button>
                        ) : (
                            <span key={`blank-${index}`} />
                        ),
                    )}
                </div>

                <div className="mx-auto mb-5 flex w-full max-w-xs rounded-full bg-slate-100 p-1 text-sm" role="radiogroup" aria-label="How to call">
                    {[
                        ['app', `From ${device}`],
                        ['phone', 'Ring my phone'],
                    ].map(([value, label]) => (
                        <button
                            key={value}
                            role="radio"
                            aria-checked={method === value}
                            onClick={() => choose(value)}
                            className={`flex-1 rounded-full px-3 py-2 font-medium ${method === value ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500'}`}
                        >
                            {label}
                        </button>
                    ))}
                </div>

                <button
                    onClick={call}
                    disabled={digits.length < 10}
                    className="mx-auto flex h-16 w-16 items-center justify-center rounded-full bg-green-600 text-white active:bg-green-700 disabled:opacity-40"
                    aria-label="Call"
                >
                    <PhoneIcon className="h-7 w-7" />
                </button>

                <div className="mt-8 text-center text-sm text-slate-500">
                    {changingPhone ? (
                        <MyPhoneForm intro="Ring this phone when I place a call:" onSaved={() => setChangingPhone(false)} onCancel={() => setChangingPhone(false)} />
                    ) : method === 'app' ? (
                        <>Talk through {device} using your microphone. Costs less.</>
                    ) : me.phone ? (
                        <>
                            We ring {me.phone_display}; answer and press 1.{' '}
                            <button onClick={() => setChangingPhone(true)} className="text-blue-600">
                                Change
                            </button>
                        </>
                    ) : (
                        <button onClick={() => setChangingPhone(true)} className="text-blue-600">
                            Add the phone we should ring you on
                        </button>
                    )}
                </div>
                <p className="mt-3 text-center text-xs text-slate-400">
                    US and Canadian numbers. The person you call sees the organization's number.
                </p>
            </div>
        </div>
    );
}
