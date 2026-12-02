import { useState } from 'react';
import { useNavigate } from 'react-router';
import { api } from './api.js';
import { AppMark } from './icons.jsx';

export default function Login() {
    const navigate = useNavigate();
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);

    async function submit(event) {
        event.preventDefault();
        setBusy(true);
        setError('');
        try {
            await api.login(email, password);
            navigate('/app', { replace: true });
        } catch (e) {
            setError(e.errors?.email?.[0] || e.message);
        } finally {
            setBusy(false);
        }
    }

    return (
        <div className="safe-top flex min-h-full items-center justify-center bg-mist px-6">
            <form onSubmit={submit} className="w-full max-w-sm space-y-3">
                <div className="mb-8 text-center">
                    <AppMark className="mx-auto mb-5 h-16 w-16" />
                    <h1 className="text-[28px] font-bold tracking-tight">Sign in to Connect</h1>
                    <p className="mt-1 text-[15px] text-muted">Calls, texts and voicemails for your Chabad house</p>
                </div>
                <label className="sr-only" htmlFor="login-email">
                    Email
                </label>
                <input
                    id="login-email"
                    type="email"
                    autoComplete="username"
                    required
                    placeholder="Email"
                    value={email}
                    onChange={(e) => setEmail(e.target.value)}
                    className="w-full rounded-xl border border-line bg-white px-4 py-3 text-base outline-none focus:border-brand focus:ring-2 focus:ring-brand-soft"
                />
                <label className="sr-only" htmlFor="login-password">
                    Password
                </label>
                <input
                    id="login-password"
                    type="password"
                    autoComplete="current-password"
                    required
                    placeholder="Password"
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    className="w-full rounded-xl border border-line bg-white px-4 py-3 text-base outline-none focus:border-brand focus:ring-2 focus:ring-brand-soft"
                />
                {error && <p className="text-sm text-red-700">{error}</p>}
                <button
                    disabled={busy}
                    className="!mt-5 w-full rounded-xl bg-brand py-3.5 text-base font-semibold text-white hover:bg-brand-deep active:bg-brand-deep disabled:opacity-60"
                >
                    {busy ? 'Signing in…' : 'Sign in'}
                </button>
            </form>
        </div>
    );
}
