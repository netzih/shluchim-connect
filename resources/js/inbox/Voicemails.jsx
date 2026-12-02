import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import { api } from './api.js';
import { duration, relativeTime } from './format.js';
import { usePolling } from './usePolling.js';
import { useInbox } from './Shell.jsx';
import { MicIcon, WarningIcon } from './icons.jsx';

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
        <div className="flex h-full flex-col bg-white">
            <header className="safe-top border-b border-line">
                <div className="px-4 pb-3 pt-4 md:px-6">
                    <h1 className="text-[28px] font-bold leading-tight tracking-tight md:text-2xl">Voicemails</h1>
                    <p className="text-[15px] text-muted">Every message left on {org.number || org.name}, newest first.</p>
                </div>
            </header>
            <ul className="flex-1 divide-y divide-line overflow-y-auto">
                {voicemails === null && <li className="p-6 text-center text-muted">Loading…</li>}
                {voicemails?.length === 0 && <li className="px-6 py-10 text-center text-[15px] text-muted">When a caller leaves a message, it shows up here.</li>}
                {voicemails?.map((v) => (
                    <li key={v.id} className="px-4 py-4 md:px-6">
                        <div className="flex items-baseline justify-between gap-2">
                            <p className={`flex min-w-0 items-center gap-2 text-[17px] ${v.heard ? 'font-medium' : 'font-semibold'}`}>
                                {!v.heard && (
                                    <span className="h-2.5 w-2.5 shrink-0 rounded-full bg-brass">
                                        <span className="sr-only">New</span>
                                    </span>
                                )}
                                <span className="truncate">{v.name || v.from_display || 'Unknown caller'}</span>
                            </p>
                            <span className="shrink-0 text-[13px] text-muted">{relativeTime(v.at)}</span>
                        </div>
                        <p className="mb-2 flex flex-wrap items-center gap-x-1.5 text-[13px] text-muted">
                            {v.emergency ? (
                                <span className="flex items-center gap-1 font-semibold text-red-700">
                                    <WarningIcon className="h-4 w-4" />
                                    Emergency mailbox
                                </span>
                            ) : (
                                <span className="flex items-center gap-1">
                                    <MicIcon className="h-4 w-4" />
                                    {v.mailbox ? `For ${v.mailbox}` : 'General mailbox'}
                                </span>
                            )}
                            <span>· {duration(v.duration)}</span>
                            {v.conversation_id && (
                                <>
                                    <span>·</span>
                                    <Link to={`/app/c/${v.conversation_id}`} className="font-medium text-brand">
                                        Open conversation
                                    </Link>
                                </>
                            )}
                        </p>
                        {v.transcript && <p className="mb-3 text-[15px] leading-relaxed">“{v.transcript}”</p>}
                        <audio controls preload="none" src={v.audio_url} className="h-9 w-full max-w-md" />
                    </li>
                ))}
            </ul>
        </div>
    );
}
