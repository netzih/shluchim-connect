import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import { api } from './api.js';
import { duration, relativeTime } from './format.js';
import { usePolling } from './usePolling.js';
import { useInbox } from './Shell.jsx';

export default function Voicemails() {
    const { org, live, inboxChange } = useInbox();
    const [voicemails, setVoicemails] = useState(null);
    const [version, setVersion] = useState(0);

    useEffect(() => {
        if (inboxChange?.voicemails) setVersion((v) => v + 1);
    }, [inboxChange]);

    usePolling(
        async () => {
            try {
                setVoicemails((await api.voicemails(org.slug)).data);
            } catch {
                // Retry on the next poll.
            }
        },
        live ? 60000 : 15000,
        [org.slug, version],
    );

    return (
        <div className="flex h-full flex-col">
            <header className="safe-top border-b border-slate-200 bg-white/90 backdrop-blur">
                <div className="flex items-center gap-2 px-4 py-3">
                    <Link to="/app" className="-ml-2 rounded-full p-2 text-blue-600 active:bg-slate-100 md:hidden" aria-label="Back">
                        <svg viewBox="0 0 24 24" className="h-6 w-6" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round">
                            <path d="M15 18l-6-6 6-6" />
                        </svg>
                    </Link>
                    <h1 className="text-lg font-semibold">Voicemails</h1>
                </div>
            </header>
            <ul className="flex-1 divide-y divide-slate-100 overflow-y-auto">
                {voicemails === null && <li className="p-6 text-center text-slate-400">Loading…</li>}
                {voicemails?.length === 0 && <li className="p-8 text-center text-sm text-slate-400">No voicemails yet.</li>}
                {voicemails?.map((v) => (
                    <li key={v.id} className="px-4 py-3">
                        <div className="flex items-baseline justify-between gap-2">
                            <p className={`truncate ${v.heard ? 'font-medium' : 'font-semibold'}`}>
                                {!v.heard && <span className="mr-2 inline-block h-2 w-2 rounded-full bg-blue-600" />}
                                {v.name || v.from_display || 'Unknown caller'}
                            </p>
                            <span className="shrink-0 text-xs text-slate-400">{relativeTime(v.at)}</span>
                        </div>
                        <p className="mb-2 text-xs text-slate-500">
                            {v.emergency ? (
                                <span className="font-semibold text-red-600">🚨 Emergency mailbox</span>
                            ) : v.mailbox ? (
                                `For ${v.mailbox}`
                            ) : (
                                'General mailbox'
                            )} · {duration(v.duration)}
                            {v.conversation_id && (
                                <>
                                    {' · '}
                                    <Link to={`/app/c/${v.conversation_id}`} className="text-blue-600">
                                        Conversation
                                    </Link>
                                </>
                            )}
                        </p>
                        {v.transcript && <p className="mb-2 text-sm text-slate-700">“{v.transcript}”</p>}
                        <audio controls preload="none" src={v.audio_url} className="h-9 w-full" />
                    </li>
                ))}
            </ul>
        </div>
    );
}
