import { useEffect, useRef, useState } from 'react';
import { api } from './api.js';
import { useInbox } from './Shell.jsx';
import { preferredMethod, rememberMethod } from './browserCall.js';
import { PhoneIcon } from './icons.jsx';

export { PhoneIcon };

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
            {intro && <p className="text-muted">{intro}</p>}
            <input
                type="tel"
                inputMode="tel"
                autoComplete="tel"
                value={phone}
                onChange={(e) => setPhone(e.target.value)}
                placeholder="Your cell number"
                className="w-full rounded-xl border border-line px-4 py-3 text-lg outline-none focus:border-brand"
                autoFocus
            />
            {error && <p className="text-sm text-red-700">{error}</p>}
            <div className="flex gap-2">
                <button disabled={saving || !phone.trim()} className="flex-1 rounded-xl bg-brand px-4 py-3 font-semibold text-white disabled:opacity-50">
                    {saving ? 'Saving…' : 'Save'}
                </button>
                {onCancel && (
                    <button type="button" onClick={onCancel} className="rounded-xl px-4 py-3 font-medium text-muted active:bg-mist">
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
        <div className="fixed inset-0 z-40 flex items-end justify-center bg-ink/40 md:items-center" onClick={onClose}>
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
                        <p className="text-sm text-muted">Call as {org.number || org.name}</p>
                        <h2 className="mb-4 text-xl font-semibold">{call.label || call.to}</h2>
                        {error && <p className="mb-3 text-sm text-red-700">{error}</p>}
                        <div className="space-y-2">
                            {order.map((key, index) => (
                                <button
                                    key={key}
                                    onClick={options[key].run}
                                    disabled={phase === 'placing'}
                                    className={`flex w-full items-start gap-3 rounded-xl px-4 py-3 text-left disabled:opacity-50 ${
                                        index === 0 ? 'bg-answer text-white active:bg-answer/90' : 'border border-line active:bg-mist'
                                    }`}
                                >
                                    <PhoneIcon className="mt-0.5 h-5 w-5 shrink-0" />
                                    <span>
                                        <span className="block font-semibold">
                                            {phase === 'placing' && key === 'phone' ? 'Calling your phone…' : options[key].title}
                                        </span>
                                        <span className={`block text-xs ${index === 0 ? 'text-white/85' : 'text-muted'}`}>{options[key].hint}</span>
                                    </span>
                                </button>
                            ))}
                        </div>
                        <div className="mt-3 flex items-center justify-between">
                            {me.phone ? (
                                <button onClick={() => setPhase('need-phone')} className="text-xs text-brand">
                                    Change the phone we ring
                                </button>
                            ) : (
                                <span />
                            )}
                            <button onClick={onClose} className="rounded-lg px-3 py-2 text-sm font-medium text-muted active:bg-mist">
                                Cancel
                            </button>
                        </div>
                    </>
                )}

                {phase === 'ringing' && (
                    <>
                        <div className="mb-3 flex h-12 w-12 animate-pulse items-center justify-center rounded-full bg-answer-soft text-answer">
                            <PhoneIcon className="h-6 w-6" />
                        </div>
                        <h2 className="mb-1 text-lg font-semibold">Calling your phone…</h2>
                        <p className="mb-4 text-muted">
                            Answer the call on <span className="font-medium">{result.ringing}</span> from {org.number}, then press 1 to connect to {call.label || call.to}.
                        </p>
                        <button onClick={onClose} className="w-full rounded-xl bg-mist px-4 py-3 font-medium active:bg-line">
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
    const { me, org, placeCall } = useInbox();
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
            <header className="safe-top border-b border-line">
                <div className="px-4 pb-3 pt-4 md:px-6">
                    <h1 className="text-[28px] font-bold leading-tight tracking-tight md:text-2xl">New call</h1>
                    <p className="text-[15px] text-muted">The person you call sees {org.number || 'the organization’s number'}.</p>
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
                    className="mb-6 w-full bg-transparent text-center text-3xl font-light tracking-wide outline-none placeholder:text-muted/50"
                />

                <div className="mb-6 grid grid-cols-3 gap-4">
                    {KEYS.map((key, index) =>
                        key ? (
                            <button
                                key={key}
                                onClick={() => press(key)}
                                className={`mx-auto flex h-16 w-16 items-center justify-center rounded-full text-2xl ${key === '⌫' ? 'text-muted active:bg-mist' : 'bg-mist font-medium active:bg-line'}`}
                                aria-label={key === '⌫' ? 'Delete' : key}
                            >
                                {key}
                            </button>
                        ) : (
                            <span key={`blank-${index}`} />
                        ),
                    )}
                </div>

                <div className="mx-auto mb-5 flex w-full max-w-xs rounded-full bg-mist p-1 text-sm" role="radiogroup" aria-label="How to call">
                    {[
                        ['app', `From ${device}`],
                        ['phone', 'Ring my phone'],
                    ].map(([value, label]) => (
                        <button
                            key={value}
                            role="radio"
                            aria-checked={method === value}
                            onClick={() => choose(value)}
                            className={`flex-1 whitespace-nowrap rounded-full px-3 py-2 font-medium ${method === value ? 'bg-white text-ink shadow-sm' : 'text-muted'}`}
                        >
                            {label}
                        </button>
                    ))}
                </div>

                <button
                    onClick={call}
                    disabled={digits.length < 10}
                    className="mx-auto flex h-16 w-16 items-center justify-center rounded-full bg-answer text-white active:bg-answer/90 disabled:opacity-40"
                    aria-label="Call"
                >
                    <PhoneIcon className="h-7 w-7" />
                </button>

                <div className="mt-8 text-center text-sm text-muted">
                    {changingPhone ? (
                        <MyPhoneForm intro="Ring this phone when I place a call:" onSaved={() => setChangingPhone(false)} onCancel={() => setChangingPhone(false)} />
                    ) : method === 'app' ? (
                        <>Talk through {device} using your microphone. Costs less.</>
                    ) : me.phone ? (
                        <>
                            We ring {me.phone_display}; answer and press 1.{' '}
                            <button onClick={() => setChangingPhone(true)} className="text-brand">
                                Change
                            </button>
                        </>
                    ) : (
                        <button onClick={() => setChangingPhone(true)} className="text-brand">
                            Add the phone we should ring you on
                        </button>
                    )}
                </div>
                <p className="mt-3 text-center text-[13px] text-muted">US and Canadian numbers.</p>
            </div>
        </div>
    );
}
