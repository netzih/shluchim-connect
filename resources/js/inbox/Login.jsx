import { useState } from 'react';
import { useNavigate } from 'react-router';
import { api } from './api.js';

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
        <div className="safe-top flex min-h-full items-center justify-center bg-slate-50 px-6">
            <form onSubmit={submit} className="w-full max-w-sm space-y-4">
                <div className="mb-8 text-center">
                    <img src="/app-icons/icon-192.png" alt="" className="mx-auto mb-4 h-16 w-16 rounded-2xl shadow" />
                    <h1 className="text-2xl font-semibold">Connect</h1>
                    <p className="mt-1 text-sm text-slate-500">Texts and voicemails for your organization</p>
                </div>
                <input
                    type="email"
                    autoComplete="username"
                    required
                    placeholder="Email"
                    value={email}
                    onChange={(e) => setEmail(e.target.value)}
                    className="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-base outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                />
                <input
                    type="password"
                    autoComplete="current-password"
                    required
                    placeholder="Password"
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    className="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-base outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                />
                {error && <p className="text-sm text-red-600">{error}</p>}
                <button
                    disabled={busy}
                    className="w-full rounded-xl bg-blue-600 py-3 text-base font-semibold text-white active:bg-blue-700 disabled:opacity-60"
                >
                    {busy ? 'Signing in…' : 'Sign in'}
                </button>
            </form>
        </div>
    );
}
