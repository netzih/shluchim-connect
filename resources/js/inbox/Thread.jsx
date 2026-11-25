import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router';
import { api } from './api.js';
import { duration, fullTime } from './format.js';
import { usePolling } from './usePolling.js';
import { useInbox } from './Shell.jsx';
import { PhoneIcon } from './Calling.jsx';

function BackButton() {
    return (
        <Link to="/app" className="-ml-2 flex items-center rounded-full p-2 text-blue-600 active:bg-slate-100 md:hidden" aria-label="Back">
            <svg viewBox="0 0 24 24" className="h-6 w-6" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round">
                <path d="M15 18l-6-6 6-6" />
            </svg>
        </Link>
    );
}

const PILL = 'rounded-full px-2.5 py-0.5 text-xs font-medium disabled:opacity-50';

function CrmBadge({ crm, checking, note, onRematch, onChoose, onAdd }) {
    if (crm.status === 'matched' && crm.url) {
        return (
            <span className="flex items-center gap-1.5">
                <a href={crm.url} target="_blank" rel="noreferrer" className={`${PILL} bg-blue-50 text-blue-700 active:bg-blue-100`}>
                    Open in CRM ↗
                </a>
                <button onClick={onChoose} className={`${PILL} text-slate-500 active:bg-slate-100`}>
                    Change
                </button>
            </span>
        );
    }
    if (crm.status === 'ambiguous') {
        return (
            <button onClick={onChoose} className={`${PILL} bg-amber-50 text-amber-800 active:bg-amber-100`}>
                Several CRM contacts share this number · Choose
            </button>
        );
    }
    if (crm.status === 'unmatched') {
        return (
            <span className="flex flex-wrap items-center gap-1.5">
                <span className="text-xs text-slate-500">{note || 'Not in CRM'}</span>
                <button onClick={onAdd} className={`${PILL} bg-blue-600 text-white active:bg-blue-700`}>
                    + Add to CRM
                </button>
                <button onClick={onRematch} disabled={checking} className={`${PILL} border border-slate-300 text-slate-600 active:bg-slate-100`}>
                    {checking ? 'Checking…' : 'Recheck'}
                </button>
            </span>
        );
    }
    if (crm.connected) {
        return (
            <button onClick={onRematch} disabled={checking} className={`${PILL} border border-slate-300 text-slate-600 active:bg-slate-100`}>
                {checking ? 'Checking…' : 'Look up in CRM'}
            </button>
        );
    }
    return null;
}

const INPUT = 'w-full rounded-xl border border-slate-300 px-4 py-3 outline-none focus:border-blue-500';

/**
 * Adds the person behind an unmatched number to the CRM. Email is optional.
 */
function AddContactForm({ org, conversation, onAdded, onClose }) {
    const words = (conversation.name || '').trim().split(/\s+/).filter(Boolean);
    const [firstName, setFirstName] = useState(words.length > 1 ? words.slice(0, -1).join(' ') : words[0] || '');
    const [lastName, setLastName] = useState(words.length > 1 ? words[words.length - 1] : '');
    const [email, setEmail] = useState('');
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState({});
    const [error, setError] = useState('');

    async function save(event) {
        event.preventDefault();
        setSaving(true);
        setErrors({});
        setError('');
        try {
            await api.createContact(org.slug, conversation.id, { first_name: firstName, last_name: lastName, email: email.trim() || null });
            onAdded();
        } catch (e) {
            setErrors(e.errors || {});
            setError(Object.keys(e.errors || {}).length ? '' : e.message);
            setSaving(false);
        }
    }

    return (
        <div className="fixed inset-0 z-40 flex items-end justify-center bg-black/30 md:items-center" onClick={onClose}>
            <form onSubmit={save} className="safe-bottom w-full max-w-md space-y-3 rounded-t-2xl bg-white p-5 shadow-xl md:rounded-2xl" onClick={(e) => e.stopPropagation()}>
                <div>
                    <h2 className="text-lg font-semibold">Add to CRM</h2>
                    <p className="text-sm text-slate-500">
                        A new contact with {conversation.phone_display} as their mobile number. Texts, voicemails and calls will be logged on them from now on.
                    </p>
                </div>
                <div className="flex gap-2">
                    <div className="flex-1">
                        <input value={firstName} onChange={(e) => setFirstName(e.target.value)} placeholder="First name" autoComplete="off" className={INPUT} autoFocus required />
                        {errors.first_name && <p className="mt-1 text-sm text-red-600">{errors.first_name[0]}</p>}
                    </div>
                    <div className="flex-1">
                        <input value={lastName} onChange={(e) => setLastName(e.target.value)} placeholder="Last name" autoComplete="off" className={INPUT} required />
                        {errors.last_name && <p className="mt-1 text-sm text-red-600">{errors.last_name[0]}</p>}
                    </div>
                </div>
                <div>
                    <input type="email" inputMode="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="Email (optional)" autoComplete="off" className={INPUT} />
                    {errors.email && <p className="mt-1 text-sm text-red-600">{errors.email[0]}</p>}
                </div>
                {error && <p className="text-sm text-red-600">{error}</p>}
                <div className="flex gap-2">
                    <button disabled={saving || !firstName.trim() || !lastName.trim()} className="flex-1 rounded-xl bg-blue-600 px-4 py-3 font-semibold text-white disabled:opacity-50">
                        {saving ? 'Adding…' : 'Add contact'}
                    </button>
                    <button type="button" onClick={onClose} className="rounded-xl px-4 py-3 font-medium text-slate-600 active:bg-slate-100">
                        Cancel
                    </button>
                </div>
            </form>
        </div>
    );
}

/**
 * Lets a person pick which CRM contact a shared number belongs to.
 */
function ContactPicker({ org, conversationId, onChosen, onClose }) {
    const [contacts, setContacts] = useState(null);
    const [saving, setSaving] = useState(null);
    const [error, setError] = useState('');

    useEffect(() => {
        api.contactCandidates(org.slug, conversationId)
            .then((result) => setContacts(result.data))
            .catch((e) => setError(e.message));
    }, [org.slug, conversationId]);

    async function choose(contact) {
        setSaving(contact.id);
        setError('');
        try {
            await api.chooseContact(org.slug, conversationId, contact.id);
            onChosen();
        } catch (e) {
            setError(e.errors?.contact_id?.[0] || e.message);
            setSaving(null);
        }
    }

    return (
        <div className="fixed inset-0 z-40 flex items-end justify-center bg-black/30 md:items-center" onClick={onClose}>
            <div className="safe-bottom w-full max-w-md rounded-t-2xl bg-white p-5 shadow-xl md:rounded-2xl" onClick={(e) => e.stopPropagation()}>
                <h2 className="text-lg font-semibold">Who is this?</h2>
                <p className="mb-4 text-sm text-slate-500">
                    These CRM contacts have this phone number. Texts, voicemails and calls will be logged on the one you choose. Anything already logged stays where it is.
                </p>
                {error && <p className="mb-3 text-sm text-red-600">{error}</p>}
                {contacts === null && !error && <p className="py-4 text-center text-slate-400">Loading…</p>}
                {contacts?.length === 0 && <p className="py-4 text-center text-sm text-slate-500">No CRM contact has this number anymore.</p>}
                <ul className="divide-y divide-slate-100 rounded-xl border border-slate-200">
                    {contacts?.map((contact) => (
                        <li key={contact.id} className="flex items-center gap-3 px-4 py-3">
                            <div className="min-w-0 flex-1">
                                <p className="truncate font-medium">{contact.name || '(no name)'}</p>
                                <p className="text-xs text-slate-500">
                                    Contact #{contact.id}
                                    {contact.url && (
                                        <>
                                            {' · '}
                                            <a href={contact.url} target="_blank" rel="noreferrer" className="text-blue-600">
                                                View ↗
                                            </a>
                                        </>
                                    )}
                                </p>
                            </div>
                            {contact.current ? (
                                <span className="text-sm text-green-700">Linked</span>
                            ) : (
                                <button
                                    onClick={() => choose(contact)}
                                    disabled={saving !== null}
                                    className="rounded-lg bg-blue-600 px-3 py-1.5 text-sm font-medium text-white disabled:opacity-50"
                                >
                                    {saving === contact.id ? 'Saving…' : 'Choose'}
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
                <button onClick={onClose} className="mt-4 w-full rounded-xl bg-slate-100 px-4 py-3 font-medium active:bg-slate-200">
                    Cancel
                </button>
            </div>
        </div>
    );
}

function VoicemailBubble({ item }) {
    return (
        <div className="max-w-[85%] rounded-2xl rounded-bl-md bg-slate-100 px-3 py-2">
            <p className="mb-1 text-xs font-medium text-slate-500">
                {item.emergency ? '🚨 Emergency voicemail' : `🎙 Voicemail${item.mailbox ? ` for ${item.mailbox}` : ''}`} · {duration(item.duration)}
            </p>
            {item.transcript && <p className="mb-2 whitespace-pre-line text-sm">“{item.transcript}”</p>}
            <audio controls preload="none" src={item.audio_url} className="h-9 w-64 max-w-full" />
        </div>
    );
}

const CALL_RESULTS = {
    connected: null,
    'no-answer': 'No answer',
    busy: 'Busy',
    failed: "Didn't go through",
    canceled: 'Hung up before they answered',
    'not-confirmed': 'Not connected (1 was not pressed)',
    'staff-missed': 'Not connected (you didn’t answer)',
    'ringing-staff': 'Ringing you…',
    'awaiting-confirmation': 'Waiting for you to press 1…',
    dialing: 'In progress…',
};

function CallBubble({ item }) {
    const result = item.outcome === 'connected' ? duration(item.duration) : (CALL_RESULTS[item.outcome] ?? item.outcome);
    return (
        <div className="flex max-w-[85%] flex-col items-end self-end">
            <div className="flex items-center gap-2 rounded-2xl rounded-br-md border border-slate-200 px-3 py-2 text-sm">
                <PhoneIcon className={`h-4 w-4 ${item.outcome === 'connected' ? 'text-green-600' : 'text-slate-400'}`} />
                <span>Outgoing call · {result}</span>
            </div>
            {item.placed_by && <p className="mt-0.5 text-[11px] text-slate-400">{item.placed_by}</p>}
        </div>
    );
}

const DONATION_RESULTS = {
    succeeded: null,
    declined: 'Declined',
    unknown: 'Not confirmed. Check the processor before trying again',
};

function DonationEntry({ item }) {
    const ok = item.status === 'succeeded';
    const details = [item.source, item.card, ok && item.receipt_sent ? 'Receipt sent' : null].filter(Boolean).join(' · ');
    return (
        <div className={`mx-auto max-w-[90%] rounded-2xl border px-4 py-2 text-center text-sm ${ok ? 'border-rose-200 bg-rose-50' : 'border-amber-200 bg-amber-50'}`}>
            <p className="font-semibold">
                {ok ? '💝' : '⚠️'} {ok ? 'Gave' : 'Tried to give'} {item.amount}
                {!ok && <span className="font-normal"> · {DONATION_RESULTS[item.status] ?? item.status}</span>}
            </p>
            {details && <p className="text-xs text-slate-500">{details}</p>}
            {item.dedication && <p className="text-xs italic text-slate-600">{item.dedication}</p>}
        </div>
    );
}

function MessageBubble({ item, org }) {
    const outbound = item.direction === 'outbound';
    const failed = ['failed', 'undelivered'].includes(item.status);

    return (
        <div className={`flex max-w-[85%] flex-col ${outbound ? 'items-end self-end' : 'items-start'}`}>
            {item.media.map((media) =>
                media.content_type?.startsWith('image/') ? (
                    <a key={media.url} href={media.url} target="_blank" rel="noreferrer">
                        <img src={media.url} alt="Attachment" className="mb-1 max-h-72 rounded-2xl" />
                    </a>
                ) : (
                    <a key={media.url} href={media.url} target="_blank" rel="noreferrer" className="mb-1 rounded-2xl bg-slate-100 px-3 py-2 text-sm text-blue-600">
                        📎 Attachment
                    </a>
                ),
            )}
            {item.body && (
                <div
                    className={`whitespace-pre-wrap break-words rounded-2xl px-3 py-2 text-[15px] leading-snug ${
                        outbound ? `rounded-br-md text-white ${failed ? 'bg-red-500' : 'bg-blue-600'}` : 'rounded-bl-md bg-slate-100'
                    }`}
                >
                    {item.body}
                </div>
            )}
            {outbound && (
                <p className={`mt-0.5 text-[11px] ${failed ? 'text-red-600' : 'text-slate-400'}`}>
                    {failed ? `Not delivered${item.error_code ? ` (${item.error_code})` : ''}` : item.sent_by ? `${item.sent_by} · ${item.status}` : item.status}
                </p>
            )}
        </div>
    );
}

export default function Thread() {
    const { conversationId } = useParams();
    const navigate = useNavigate();
    const { org, refreshList, placeCall, live, inboxChange } = useInbox();
    const [data, setData] = useState(null);
    const [draft, setDraft] = useState('');
    const [sending, setSending] = useState(false);
    const [error, setError] = useState('');
    const [picking, setPicking] = useState(false);
    const [adding, setAdding] = useState(false);
    const [checking, setChecking] = useState(false);
    const [crmNote, setCrmNote] = useState('');
    const bottom = useRef(null);
    const lastCount = useRef(0);
    const [version, setVersion] = useState(0);

    useEffect(() => {
        setData(null);
        lastCount.current = 0;
        api.markRead(org.slug, conversationId).then(refreshList).catch(() => {});
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [org.slug, conversationId]);

    useEffect(() => {
        if (inboxChange?.conversations.includes(Number(conversationId))) setVersion((v) => v + 1);
    }, [inboxChange, conversationId]);

    usePolling(
        async () => {
            try {
                setData(await api.conversation(org.slug, conversationId));
            } catch (e) {
                if (e.status === 404) navigate('/app', { replace: true });
            }
        },
        live ? 60000 : 5000,
        [org.slug, conversationId, version],
    );

    useLayoutEffect(() => {
        const count = data?.timeline.length ?? 0;
        if (count !== lastCount.current) {
            bottom.current?.scrollIntoView({ block: 'end' });
            if (lastCount.current !== 0) {
                api.markRead(org.slug, conversationId).catch(() => {});
            }
            lastCount.current = count;
        }
    }, [data, org.slug, conversationId]);

    if (!data) {
        return <div className="flex flex-1 items-center justify-center text-slate-400">Loading…</div>;
    }

    const { conversation, timeline } = data;
    const canReply = org.can_reply && !conversation.opted_out;

    async function send(event) {
        event.preventDefault();
        const body = draft.trim();
        if (!body) return;
        setSending(true);
        setError('');
        try {
            await api.reply(org.slug, conversationId, body);
            setDraft('');
            setData(await api.conversation(org.slug, conversationId));
            refreshList();
        } catch (e) {
            setError(e.message);
        } finally {
            setSending(false);
        }
    }

    async function toggleArchive() {
        await api.setStatus(org.slug, conversationId, conversation.status === 'archived' ? 'open' : 'archived');
        refreshList();
        navigate('/app');
    }

    async function rematch() {
        setChecking(true);
        setCrmNote('');
        try {
            const result = await api.rematch(org.slug, conversationId);
            setData(await api.conversation(org.slug, conversationId));
            refreshList();
            if (result.data?.crm?.status === 'unmatched') {
                setCrmNote('Still not in CRM');
                setTimeout(() => setCrmNote(''), 4000);
            }
        } catch (e) {
            setError(e.message);
        } finally {
            setChecking(false);
        }
    }

    return (
        <div className="flex h-full flex-col">
            <header className="safe-top border-b border-slate-200 bg-white/90 backdrop-blur">
                <div className="flex items-center gap-2 px-4 py-2">
                    <BackButton />
                    <div className="min-w-0 flex-1">
                        <p className="truncate font-semibold">{conversation.name || conversation.phone_display}</p>
                        <div className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1">
                            {conversation.name && (
                                <a href={`tel:${conversation.phone}`} className="text-xs text-slate-500">
                                    {conversation.phone_display}
                                </a>
                            )}
                            <CrmBadge
                                crm={conversation.crm}
                                checking={checking}
                                note={crmNote}
                                onRematch={rematch}
                                onChoose={() => setPicking(true)}
                                onAdd={() => setAdding(true)}
                            />
                        </div>
                    </div>
                    <button
                        onClick={() => placeCall(conversation.phone, conversation.name || conversation.phone_display)}
                        className="rounded-full p-2 text-green-600 active:bg-slate-100"
                        aria-label="Call"
                        title="Call as the organization"
                    >
                        <PhoneIcon />
                    </button>
                    <button onClick={toggleArchive} className="rounded-lg px-3 py-1.5 text-sm text-blue-600 active:bg-slate-100">
                        {conversation.status === 'archived' ? 'Move to inbox' : 'Archive'}
                    </button>
                </div>
            </header>

            <div className="flex-1 overflow-y-auto px-4 py-4">
                <div className="flex flex-col gap-2">
                    {timeline.map((item, index) => {
                        const previous = timeline[index - 1];
                        const showTime = !previous || new Date(item.at) - new Date(previous.at) > 30 * 60000;
                        return (
                            <div key={`${item.type}-${item.id}`} className="flex flex-col">
                                {showTime && <p className="my-2 text-center text-[11px] text-slate-400">{fullTime(item.at)}</p>}
                                {item.type === 'voicemail' ? (
                                    <VoicemailBubble item={item} />
                                ) : item.type === 'call' ? (
                                    <CallBubble item={item} />
                                ) : item.type === 'donation' ? (
                                    <DonationEntry item={item} />
                                ) : (
                                    <MessageBubble item={item} org={org} />
                                )}
                            </div>
                        );
                    })}
                </div>
                <div ref={bottom} />
            </div>

            {picking && (
                <ContactPicker
                    org={org}
                    conversationId={conversationId}
                    onClose={() => setPicking(false)}
                    onChosen={async () => {
                        setPicking(false);
                        setData(await api.conversation(org.slug, conversationId));
                        refreshList();
                    }}
                />
            )}

            {adding && (
                <AddContactForm
                    org={org}
                    conversation={conversation}
                    onClose={() => setAdding(false)}
                    onAdded={async () => {
                        setAdding(false);
                        setData(await api.conversation(org.slug, conversationId));
                        refreshList();
                    }}
                />
            )}

            <footer className="safe-bottom border-t border-slate-200 bg-white px-3 pt-2">
                {error && <p className="mb-2 px-1 text-sm text-red-600">{error}</p>}
                {conversation.opted_out ? (
                    <p className="px-1 pb-2 text-center text-sm text-slate-500">This person texted STOP. They need to text START before you can reply.</p>
                ) : !org.can_reply ? (
                    <p className="px-1 pb-2 text-center text-sm text-slate-500">Replies turn on once texting registration (A2P 10DLC) is approved.</p>
                ) : null}
                {canReply && (
                    <form onSubmit={send} className="flex items-end gap-2 pb-1">
                        <textarea
                            rows={1}
                            value={draft}
                            onChange={(e) => setDraft(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter' && !e.shiftKey && window.matchMedia('(pointer: fine)').matches) send(e);
                            }}
                            placeholder="Text message"
                            className="max-h-32 min-h-10 flex-1 resize-none rounded-2xl border border-slate-300 px-4 py-2 text-base outline-none focus:border-blue-500"
                        />
                        <button
                            disabled={sending || !draft.trim()}
                            className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-blue-600 text-white disabled:opacity-40"
                            aria-label="Send"
                        >
                            <svg viewBox="0 0 24 24" className="h-5 w-5" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round">
                                <path d="M12 19V5M5 12l7-7 7 7" />
                            </svg>
                        </button>
                    </form>
                )}
            </footer>
        </div>
    );
}
