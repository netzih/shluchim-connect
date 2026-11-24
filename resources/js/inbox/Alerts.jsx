import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import { api } from './api.js';
import { currentSubscription, permission, pushSupport, subscribe, subscriptionBody } from './push.js';
import { useInbox } from './Shell.jsx';

function Toggle({ label, hint, checked, onChange, disabled }) {
    return (
        <label className="flex items-center justify-between gap-4 px-4 py-3">
            <span>
                <span className="block">{label}</span>
                {hint && <span className="block text-xs text-slate-500">{hint}</span>}
            </span>
            <input type="checkbox" className="h-6 w-6 accent-blue-600" checked={checked} onChange={(e) => onChange(e.target.checked)} disabled={disabled} />
        </label>
    );
}

function Steps({ title, steps }) {
    return (
        <div className="rounded-xl bg-slate-50 p-4">
            <p className="mb-2 font-medium">{title}</p>
            <ol className="list-decimal space-y-1 pl-5 text-sm text-slate-600">
                {steps.map((step) => (
                    <li key={step}>{step}</li>
                ))}
            </ol>
        </div>
    );
}

const EMAIL_CHOICES = [
    ['off', 'Off'],
    ['emergency', 'Emergency voicemails only'],
    ['all', 'Every voicemail'],
];

function EmailAlerts() {
    const { me, refreshMe } = useInbox();
    const [saving, setSaving] = useState(null);
    const [error, setError] = useState('');

    async function choose(slug, choice) {
        setSaving(slug);
        setError('');
        try {
            await api.setEmailAlerts(slug, choice);
            await refreshMe();
        } catch (e) {
            setError(e.message || 'Could not save. Try again.');
        } finally {
            setSaving(null);
        }
    }

    return (
        <section className="space-y-2">
            <h2 className="font-semibold">Email</h2>
            <p className="text-sm text-slate-600">
                Get voicemails by email at {me.email}, with the recording attached{me.organizations.length > 1 ? '. Choose for each organization.' : '.'}
            </p>
            {error && <p className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
            <div className="divide-y divide-slate-100 rounded-xl border border-slate-200">
                {me.organizations.map((o) => (
                    <label key={o.slug} className="flex items-center justify-between gap-4 px-4 py-3">
                        <span>{me.organizations.length > 1 ? o.name : 'Voicemail emails'}</span>
                        <select
                            className="rounded-lg border border-slate-300 bg-white px-2 py-1 text-sm"
                            value={o.email_voicemails}
                            onChange={(e) => choose(o.slug, e.target.value)}
                            disabled={saving === o.slug}
                        >
                            {EMAIL_CHOICES.map(([value, label]) => (
                                <option key={value} value={value}>
                                    {label}
                                </option>
                            ))}
                        </select>
                    </label>
                ))}
            </div>
        </section>
    );
}

export default function Alerts() {
    const { me } = useInbox();
    const support = pushSupport();
    const [subscription, setSubscription] = useState(undefined);
    const [choices, setChoices] = useState(null);
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState('');
    const [error, setError] = useState('');

    useEffect(() => {
        if (support !== 'supported') return;
        (async () => {
            const sub = await currentSubscription().catch(() => null);
            setSubscription(sub);
            if (sub) {
                const { subscription: saved } = await api.pushStatus(sub.endpoint).catch(() => ({ subscription: null }));
                setChoices(saved);
            }
        })();
    }, [support]);

    async function run(action) {
        setBusy(true);
        setError('');
        setNotice('');
        try {
            await action();
        } catch (e) {
            if (e.message === 'denied') setError('Alerts were blocked. See the steps below to allow them.');
            else if (e.message === 'dismissed') setError('Tap "Allow" when asked, so this app can show alerts.');
            else setError(e.message || 'Something went wrong. Try again.');
        } finally {
            setBusy(false);
        }
    }

    const turnOn = () =>
        run(async () => {
            const sub = await subscribe(me.push_public_key);
            const { subscription: saved } = await api.pushSave(subscriptionBody(sub, { texts: true, voicemails: true }));
            setSubscription(sub);
            setChoices(saved);
            await api.pushTest(sub.endpoint);
            setNotice('Alerts are on. A test alert is on its way.');
        });

    const change = (key, value) =>
        run(async () => {
            const { subscription: saved } = await api.pushSave(subscriptionBody(subscription, { [key]: value }));
            setChoices(saved);
        });

    const test = () =>
        run(async () => {
            await api.pushTest(subscription.endpoint);
            setNotice('Test alert sent. It can take a few seconds to arrive.');
        });

    const turnOff = () =>
        run(async () => {
            await api.pushRemove(subscription.endpoint);
            await subscription.unsubscribe().catch(() => {});
            setSubscription(null);
            setChoices(null);
            setNotice('Alerts are off on this device.');
        });

    let content;

    if (support === 'ios-install') {
        content = (
            <Steps
                title="On iPhone, alerts work from the Home Screen app"
                steps={[
                    'In Safari, tap the Share button (the square with an arrow).',
                    'Choose "Add to Home Screen", then "Add".',
                    'Open Connect from your Home Screen, sign in, and come back to Alerts.',
                ]}
            />
        );
    } else if (support === 'unsupported') {
        content = <p className="text-sm text-slate-500">This browser can't show alerts. Try Safari on iPhone (from the Home Screen), or Chrome, Edge or Firefox.</p>;
    } else if (!me.push_public_key) {
        content = <p className="text-sm text-slate-500">Alerts aren't set up on the server yet.</p>;
    } else if (subscription === undefined) {
        content = <p className="text-slate-400">Loading…</p>;
    } else if (subscription && choices) {
        content = (
            <>
                <div className="divide-y divide-slate-100 rounded-xl border border-slate-200">
                    <Toggle label="New texts" checked={choices.texts} onChange={(v) => change('texts', v)} disabled={busy} />
                    <Toggle label="New voicemails" checked={choices.voicemails} onChange={(v) => change('voicemails', v)} disabled={busy} />
                </div>
                <div className="flex flex-wrap gap-2">
                    <button onClick={test} disabled={busy} className="rounded-lg bg-slate-100 px-4 py-2 text-sm font-medium active:bg-slate-200 disabled:opacity-50">
                        Send a test alert
                    </button>
                    <button onClick={turnOff} disabled={busy} className="rounded-lg px-4 py-2 text-sm font-medium text-red-600 active:bg-red-50 disabled:opacity-50">
                        Turn off on this device
                    </button>
                </div>
                <p className="text-xs text-slate-500">These choices are for this device only. Turn alerts on separately on each phone or computer you use.</p>
            </>
        );
    } else {
        content = (
            <>
                <p className="text-slate-600">Get an alert on this device when someone texts or leaves a voicemail.</p>
                <button onClick={turnOn} disabled={busy} className="w-full rounded-xl bg-blue-600 px-4 py-3 font-semibold text-white active:bg-blue-700 disabled:opacity-50">
                    {busy ? 'Turning on…' : 'Turn on alerts'}
                </button>
            </>
        );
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
                    <h1 className="text-lg font-semibold">Alerts</h1>
                </div>
            </header>
            <div className="flex-1 space-y-4 overflow-y-auto p-4">
                <h2 className="font-semibold">This device</h2>
                {notice && <p className="rounded-lg bg-green-50 px-3 py-2 text-sm text-green-800">{notice}</p>}
                {error && <p className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
                {content}
                {support === 'supported' && permission() === 'denied' && (
                    <Steps
                        title="Alerts are blocked for this app"
                        steps={[
                            'iPhone: open Settings, then Notifications, then Connect, and turn on Allow Notifications.',
                            'Computer: click the icon left of the address bar and allow notifications.',
                            'Come back here and tap "Turn on alerts".',
                        ]}
                    />
                )}
                <EmailAlerts />
            </div>
        </div>
    );
}
