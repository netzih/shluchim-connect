import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import { api } from './api.js';
import { initials, relativeTime } from './format.js';
import { usePolling } from './usePolling.js';
import { useInbox } from './Shell.jsx';
import { BackIcon, PhoneIcon } from './icons.jsx';

/**
 * Everyone who called and nobody answered. Calling or texting someone back takes them off the list.
 */
export default function MissedCalls() {
    const { org, placeCall, refreshMe, live, inboxChange } = useInbox();
    const [callers, setCallers] = useState(null);
    const [version, setVersion] = useState(0);
    const [error, setError] = useState('');

    useEffect(() => {
        if (inboxChange) setVersion((v) => v + 1);
    }, [inboxChange]);

    usePolling(
        async () => {
            try {
                setCallers((await api.missedCalls(org.slug)).data);
            } catch {
                // Retry on the next poll.
            }
        },
        live ? 60000 : 15000,
        [org.slug, version],
    );

    async function clear(caller = null) {
        setError('');
        try {
            await api.clearMissedCalls(org.slug, caller ? caller.call_ids : null);
            setCallers(caller ? (list) => list.filter((other) => other !== caller) : []);
            refreshMe();
        } catch (e) {
            setError(e.message);
        }
    }

    return (
        <div className="flex h-full flex-col bg-white">
            <header className="safe-top border-b border-line">
                <div className="flex items-center gap-1 px-4 pb-3 pt-4 md:px-6">
                    <Link to="/app" className="-ml-3 flex h-11 w-11 items-center justify-center rounded-full text-brand active:bg-mist md:hidden" aria-label="Back to inbox">
                        <BackIcon />
                    </Link>
                    <div className="min-w-0 flex-1">
                        <h1 className="text-[28px] font-bold leading-tight tracking-tight md:text-2xl">Missed calls</h1>
                        <p className="text-[15px] text-muted">Call or text someone back and they come off this list.</p>
                    </div>
                    {callers?.length > 1 && (
                        <button onClick={() => clear()} className="shrink-0 rounded-xl border border-line px-3.5 py-2 text-[15px] active:bg-mist md:hover:bg-mist">
                            Clear all
                        </button>
                    )}
                </div>
            </header>

            {error && <p className="mx-4 mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}

            <ul className="flex-1 divide-y divide-line overflow-y-auto">
                {callers === null && <li className="p-6 text-center text-muted">Loading…</li>}
                {callers?.length === 0 && <li className="px-6 py-10 text-center text-[15px] text-muted">Nobody is waiting for a call back.</li>}
                {callers?.map((caller) => (
                    <li key={caller.call_ids[0]} className="flex flex-wrap items-center gap-3 px-4 py-4 md:px-6">
                        <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-mist text-[15px] font-semibold text-muted">{initials(caller.name)}</span>
                        <div className="min-w-0 flex-1">
                            <p className="truncate text-[17px] font-semibold">{caller.name || caller.phone_display}</p>
                            <p className="text-[13px] text-muted">
                                {caller.calls > 1 ? `${caller.calls} calls · ` : ''}
                                {caller.what_happened} · {relativeTime(caller.at)}
                            </p>
                        </div>
                        <div className="flex w-full items-center gap-2 pl-14 sm:w-auto sm:pl-0">
                            {caller.callable && (
                                <button
                                    onClick={() => placeCall(caller.phone, caller.name || caller.phone_display)}
                                    className="flex h-10 items-center gap-1.5 rounded-xl bg-answer px-3.5 text-[15px] font-semibold text-white active:bg-answer/90"
                                >
                                    <PhoneIcon className="h-4 w-4" />
                                    Call back
                                </button>
                            )}
                            {caller.conversation_id && (
                                <Link to={`/app/c/${caller.conversation_id}`} className="flex h-10 items-center rounded-xl border border-line px-3.5 text-[15px] active:bg-mist md:hover:bg-mist">
                                    Open
                                </Link>
                            )}
                            <button onClick={() => clear(caller)} className="flex h-10 items-center rounded-xl px-3 text-[15px] text-muted active:bg-mist md:hover:bg-mist">
                                Done
                            </button>
                        </div>
                    </li>
                ))}
            </ul>
        </div>
    );
}
