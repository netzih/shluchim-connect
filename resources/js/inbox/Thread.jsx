import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router';
import { api } from './api.js';
import { duration, fullTime } from './format.js';
import { usePolling } from './usePolling.js';
import { useInbox } from './Shell.jsx';
import { ArchiveIcon, BackIcon, ExternalIcon, NoteIcon, HeartIcon, MicIcon, PaperclipIcon, PhoneIcon, SendIcon, WarningIcon } from './icons.jsx';

function BackButton() {
    return (
        <Link to="/app" className="-ml-2 flex h-11 w-11 items-center justify-center rounded-full text-brand active:bg-mist md:hidden" aria-label="Back to inbox">
            <BackIcon />
        </Link>
    );
}

const PILL = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2.5 py-1 text-[13px] font-medium disabled:opacity-50';

function CrmBadge({ crm, checking, note, onRematch, onChoose, onAdd }) {
    if (crm.status === 'matched' && crm.url) {
        return (
            <span className="flex items-center gap-1.5">
                <a href={crm.url} target="_blank" rel="noreferrer" className={`${PILL} bg-brand-soft text-brand-deep active:bg-brand-soft/70`}>
                    Open in CRM
                    <ExternalIcon />
                </a>
                <button onClick={onChoose} className={`${PILL} text-muted active:bg-mist`}>
                    Change
                </button>
            </span>
        );
    }
    if (crm.status === 'ambiguous') {
        return (
            <button onClick={onChoose} className={`${PILL} bg-brass-soft text-brass-ink active:bg-brass-soft/70`}>
                Several CRM contacts have this number. Choose one
            </button>
        );
    }
    if (crm.status === 'unmatched') {
        return (
            <span className="flex flex-wrap items-center gap-1.5">
                <span className="text-[13px] text-muted">{note || 'Not in the CRM'}</span>
                <button onClick={onAdd} className={`${PILL} bg-brand text-white active:bg-brand-deep`}>
                    Add to CRM
                </button>
                <button onClick={onRematch} disabled={checking} className={`${PILL} border border-line text-ink active:bg-mist`}>
                    {checking ? 'Checking…' : 'Recheck'}
                </button>
            </span>
        );
    }
    if (crm.connected) {
        return (
            <button onClick={onRematch} disabled={checking} className={`${PILL} border border-line text-ink active:bg-mist`}>
                {checking ? 'Checking…' : 'Look up in CRM'}
            </button>
        );
    }
    return null;
}

const INPUT = 'w-full rounded-xl border border-line px-4 py-3 text-base outline-none focus:border-brand focus:ring-2 focus:ring-brand-soft';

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
        <div className="fixed inset-0 z-40 flex items-end justify-center bg-ink/40 md:items-center" onClick={onClose}>
            <form onSubmit={save} className="safe-bottom w-full max-w-md space-y-3 rounded-t-2xl bg-white p-5 shadow-xl md:rounded-2xl" onClick={(e) => e.stopPropagation()}>
                <div>
                    <h2 className="text-lg font-semibold">Add to CRM</h2>
                    <p className="text-[15px] text-muted">
                        A new contact with {conversation.phone_display} as their mobile number. Texts, voicemails and calls will be logged on them from now on.
                    </p>
                </div>
                <div className="flex gap-2">
                    <div className="flex-1">
                        <input value={firstName} onChange={(e) => setFirstName(e.target.value)} placeholder="First name" autoComplete="off" className={INPUT} autoFocus required />
                        {errors.first_name && <p className="mt-1 text-sm text-red-700">{errors.first_name[0]}</p>}
                    </div>
                    <div className="flex-1">
                        <input value={lastName} onChange={(e) => setLastName(e.target.value)} placeholder="Last name" autoComplete="off" className={INPUT} required />
                        {errors.last_name && <p className="mt-1 text-sm text-red-700">{errors.last_name[0]}</p>}
                    </div>
                </div>
                <div>
                    <input type="email" inputMode="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="Email (optional)" autoComplete="off" className={INPUT} />
                    {errors.email && <p className="mt-1 text-sm text-red-700">{errors.email[0]}</p>}
                </div>
                {error && <p className="text-sm text-red-700">{error}</p>}
                <div className="flex gap-2">
                    <button disabled={saving || !firstName.trim() || !lastName.trim()} className="flex-1 rounded-xl bg-brand px-4 py-3 font-semibold text-white disabled:opacity-50">
                        {saving ? 'Adding…' : 'Add contact'}
                    </button>
                    <button type="button" onClick={onClose} className="rounded-xl px-4 py-3 font-medium text-ink active:bg-mist">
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
        <div className="fixed inset-0 z-40 flex items-end justify-center bg-ink/40 md:items-center" onClick={onClose}>
            <div className="safe-bottom w-full max-w-md rounded-t-2xl bg-white p-5 shadow-xl md:rounded-2xl" onClick={(e) => e.stopPropagation()}>
                <h2 className="text-lg font-semibold">Who is this?</h2>
                <p className="mb-4 text-[15px] text-muted">
                    These CRM contacts have this phone number. Texts, voicemails and calls will be logged on the one you choose. Anything already logged stays where it is.
                </p>
                {error && <p className="mb-3 text-sm text-red-700">{error}</p>}
                {contacts === null && !error && <p className="py-4 text-center text-muted">Loading…</p>}
                {contacts?.length === 0 && <p className="py-4 text-center text-[15px] text-muted">No CRM contact has this number anymore.</p>}
                <ul className="divide-y divide-line rounded-xl border border-line">
                    {contacts?.map((contact) => (
                        <li key={contact.id} className="flex items-center gap-3 px-4 py-3">
                            <div className="min-w-0 flex-1">
                                <p className="truncate font-medium">{contact.name || '(no name)'}</p>
                                <p className="text-[13px] text-muted">
                                    Contact #{contact.id}
                                    {contact.url && (
                                        <>
                                            {' · '}
                                            <a href={contact.url} target="_blank" rel="noreferrer" className="text-brand">
                                                View
                                            </a>
                                        </>
                                    )}
                                </p>
                            </div>
                            {contact.current ? (
                                <span className="text-sm font-medium text-answer">Linked</span>
                            ) : (
                                <button
                                    onClick={() => choose(contact)}
                                    disabled={saving !== null}
                                    className="rounded-lg bg-brand px-3 py-2 text-sm font-medium text-white disabled:opacity-50"
                                >
                                    {saving === contact.id ? 'Saving…' : 'Choose'}
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
                <button onClick={onClose} className="mt-4 w-full rounded-xl bg-mist px-4 py-3 font-medium active:bg-line">
                    Cancel
                </button>
            </div>
        </div>
    );
}

/**
 * Fills {first name} with the person's first name, or drops it when we don't know their name.
 */
export function fillSavedReply(body, name) {
    const firstName = (name || '').trim().split(/\s+/)[0] || '';
    return body
        .replace(/\{\s*first name\s*\}/gi, firstName)
        .replace(/ +([,.!?])/g, '$1')
        .replace(/ {2,}/g, ' ')
        .trim();
}

/**
 * Lists the organization's saved replies. Choosing one puts it in the reply box to check before sending.
 */
function SavedReplyPicker({ org, onChoose, onClose }) {
    const [replies, setReplies] = useState(null);
    const [error, setError] = useState('');
    const canManage = ['owner', 'admin'].includes(org.role);

    useEffect(() => {
        api.savedReplies(org.slug)
            .then((result) => setReplies(result.data))
            .catch((e) => setError(e.message));
    }, [org.slug]);

    return (
        <div className="fixed inset-0 z-40 flex items-end justify-center bg-ink/40 md:items-center" onClick={onClose}>
            <div className="safe-bottom flex max-h-[80vh] w-full max-w-md flex-col rounded-t-2xl bg-white p-5 shadow-xl md:rounded-2xl" onClick={(e) => e.stopPropagation()}>
                <h2 className="text-lg font-semibold">Saved replies</h2>
                <p className="mb-4 text-[15px] text-muted">Pick one to put it in the reply box. You can change it before sending.</p>
                {error && <p className="mb-3 text-sm text-red-700">{error}</p>}
                {replies === null && !error && <p className="py-4 text-center text-muted">Loading…</p>}
                {replies?.length === 0 && (
                    <p className="py-4 text-center text-[15px] text-muted">
                        No saved replies yet.{' '}
                        {canManage ? (
                            <a href={`/admin/${org.slug}/saved-replies/create`} className="font-medium text-brand">
                                Add one
                            </a>
                        ) : (
                            'Ask an admin to add some.'
                        )}
                    </p>
                )}
                <ul className="-mx-2 flex-1 overflow-y-auto">
                    {replies?.map((reply) => (
                        <li key={reply.id}>
                            <button onClick={() => onChoose(reply.body)} className="w-full rounded-xl px-3 py-3 text-left active:bg-mist md:hover:bg-mist">
                                <span className="block font-medium">{reply.title}</span>
                                <span className="line-clamp-2 block text-[15px] text-muted">{reply.body}</span>
                            </button>
                        </li>
                    ))}
                </ul>
                <button onClick={onClose} className="mt-3 w-full rounded-xl bg-mist px-4 py-3 font-medium active:bg-line">
                    Cancel
                </button>
            </div>
        </div>
    );
}

const CRM_STATUS = {
    matched: 'Linked to a CRM contact',
    unmatched: 'Not in the CRM yet',
    ambiguous: 'Several CRM contacts have this number',
};

function monthYear(iso) {
    return new Date(iso).toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
}

function shortDate(iso) {
    return new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
}

/**
 * Who this person is to the organization: their CRM record, gifts and the team's notes.
 * A side column on wide screens, and a sheet on phones.
 */
function PersonDetails({ conversation, person, notes, onToggleBlock, onAssign }) {
    const { crm } = conversation;
    const { me, org } = useInbox();

    return (
        <div className="space-y-6">
            <section>
                <h2 className="text-lg font-semibold">{conversation.name || conversation.phone_display}</h2>
                <a href={`tel:${conversation.phone}`} className="block text-[15px] text-brand">
                    {conversation.phone_display}
                </a>
                {person?.first_contact_at && <p className="text-[13px] text-muted">In touch since {monthYear(person.first_contact_at)}</p>}
            </section>

            <section className="space-y-1">
                <label htmlFor="assigned-to" className="block text-[13px] font-semibold text-muted">
                    Assigned to
                </label>
                <select
                    id="assigned-to"
                    value={conversation.assigned_to?.id ?? ''}
                    onChange={(e) => onAssign(e.target.value ? Number(e.target.value) : null)}
                    className="h-10 w-full rounded-xl border border-line bg-white px-3 text-[15px] outline-none focus:border-brand focus:ring-2 focus:ring-brand-soft"
                >
                    <option value="">Nobody</option>
                    {(org.members ?? []).map((member) => (
                        <option key={member.id} value={member.id}>
                            {member.id === me.id ? `${member.name} (you)` : member.name}
                        </option>
                    ))}
                </select>
            </section>

            {crm.connected && (
                <section className="space-y-1">
                    <h3 className="text-[13px] font-semibold text-muted">CRM</h3>
                    <p className="text-[15px]">{CRM_STATUS[crm.status] ?? 'Not checked yet'}</p>
                    {crm.status === 'matched' && crm.url && (
                        <a href={crm.url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-[15px] font-medium text-brand">
                            Open their record
                            <ExternalIcon />
                        </a>
                    )}
                </section>
            )}

            <section className="space-y-1">
                <h3 className="text-[13px] font-semibold text-muted">Gifts</h3>
                {person?.gifts.count > 0 ? (
                    <>
                        <p className="text-[15px]">
                            {person.gifts.count === 1 ? '1 gift' : `${person.gifts.count} gifts`}, {person.gifts.total} in all
                        </p>
                        {person.gifts.last_at && <p className="text-[13px] text-muted">Last gift {shortDate(person.gifts.last_at)}</p>}
                    </>
                ) : (
                    !person?.monthly && <p className="text-[15px] text-muted">No gifts yet</p>
                )}
                {person?.monthly && (
                    <p className="text-[15px]">
                        Gives <strong className="font-semibold">{person.monthly.amount} a month</strong>
                        {person.monthly.status === 'paused' && <span className="text-brass-ink"> (paused: their card needs updating)</span>}
                    </p>
                )}
            </section>

            <section className="space-y-2">
                <h3 className="text-[13px] font-semibold text-muted">Notes for the team</h3>
                {notes.length === 0 && <p className="text-[15px] text-muted">No notes yet. Switch the reply box to Note to add one.</p>}
                {notes.map((note) => (
                    <div key={note.id} className="space-y-0.5">
                        <p className="whitespace-pre-wrap break-words text-[15px]">{note.body}</p>
                        <p className="text-[13px] text-muted">
                            {note.written_by ? `${note.written_by}, ` : ''}
                            {shortDate(note.at)}
                        </p>
                    </div>
                ))}
            </section>

            <section className="space-y-1 border-t border-line pt-4">
                {conversation.blocked && <p className="text-[15px]">This number is blocked. Its calls get a busy signal and its texts stay out of the inbox.</p>}
                <button onClick={onToggleBlock} className={`text-[15px] font-medium ${conversation.blocked ? 'text-brand' : 'text-red-700'}`}>
                    {conversation.blocked ? 'Unblock this number' : 'Block this number'}
                </button>
            </section>
        </div>
    );
}

function NoteEntry({ item, onDelete }) {
    return (
        <div className="mx-auto w-full max-w-[90%] rounded-2xl border border-dashed border-muted/50 bg-white px-4 py-3 md:max-w-[70%]">
            <p className="mb-1 flex items-center justify-between gap-2 text-[13px] font-semibold text-muted">
                <span className="flex items-center gap-1.5">
                    <NoteIcon className="h-4 w-4" />
                    Note for the team{item.written_by ? ` · ${item.written_by}` : ''}
                </span>
                {item.mine && (
                    <button onClick={() => onDelete(item)} className="font-medium text-muted underline-offset-2 hover:underline">
                        Delete
                    </button>
                )}
            </p>
            <p className="whitespace-pre-wrap break-words text-[15px]">{item.body}</p>
        </div>
    );
}

function VoicemailBubble({ item }) {
    return (
        <div className={`max-w-[85%] rounded-2xl px-4 py-3 ${item.emergency ? 'bg-red-50' : 'bg-mist'} md:max-w-[70%]`}>
            <p className={`mb-1.5 flex items-center gap-1.5 text-[13px] font-semibold ${item.emergency ? 'text-red-700' : 'text-brand-deep'}`}>
                {item.emergency ? <WarningIcon className="h-4 w-4" /> : <MicIcon className="h-4 w-4" />}
                {item.emergency ? 'Emergency voicemail' : `Voicemail${item.mailbox ? ` for ${item.mailbox}` : ''}`} · {duration(item.duration)}
            </p>
            {item.transcript && <p className="mb-2 whitespace-pre-line text-[15px] leading-relaxed">“{item.transcript}”</p>}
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
            <div className="flex items-center gap-2 rounded-2xl border border-line px-3.5 py-2 text-sm">
                <PhoneIcon className={`h-4 w-4 ${item.outcome === 'connected' ? 'text-answer' : 'text-muted'}`} />
                <span>Outgoing call · {result}</span>
            </div>
            {item.placed_by && <p className="mt-0.5 text-xs text-muted">{item.placed_by}</p>}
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
        <div className={`mx-auto flex max-w-[90%] items-center gap-3 rounded-2xl px-4 py-3 ${ok ? 'bg-brass-soft text-brass-ink' : 'bg-red-50 text-red-800'}`}>
            {ok ? <HeartIcon className="h-5 w-5 shrink-0" /> : <WarningIcon className="h-5 w-5 shrink-0" />}
            <div className="min-w-0">
                <p className="text-[15px] font-semibold">
                    {ok ? 'Gave' : 'Tried to give'} {item.amount}
                    {!ok && <span className="font-normal"> · {DONATION_RESULTS[item.status] ?? item.status}</span>}
                </p>
                {details && <p className="text-[13px]">{details}</p>}
                {item.dedication && <p className="text-[13px] italic">{item.dedication}</p>}
            </div>
        </div>
    );
}

function MessageBubble({ item, org }) {
    const outbound = item.direction === 'outbound';
    const failed = ['failed', 'undelivered'].includes(item.status);

    return (
        <div className={`flex max-w-[85%] flex-col md:max-w-[70%] ${outbound ? 'items-end self-end' : 'items-start'}`}>
            {item.media.map((media) =>
                media.content_type?.startsWith('image/') ? (
                    <a key={media.url} href={media.url} target="_blank" rel="noreferrer">
                        <img src={media.url} alt="Attachment" className="mb-1 max-h-72 rounded-2xl" />
                    </a>
                ) : (
                    <a key={media.url} href={media.url} target="_blank" rel="noreferrer" className="mb-1 flex items-center gap-1.5 rounded-2xl bg-mist px-3 py-2 text-sm text-brand">
                        <PaperclipIcon />
                        Attachment
                    </a>
                ),
            )}
            {item.body && (
                <div
                    className={`whitespace-pre-wrap break-words rounded-2xl px-3.5 py-2 text-[15px] leading-snug ${
                        outbound ? `rounded-br-md text-white ${failed ? 'bg-red-700' : 'bg-brand'}` : 'rounded-bl-md bg-mist'
                    }`}
                >
                    {item.body}
                </div>
            )}
            {outbound && (
                <p className={`mt-0.5 text-xs ${failed ? 'text-red-700' : 'text-muted'}`}>
                    {failed ? `Not delivered${item.error_code ? ` (${item.error_code})` : ''}` : item.sent_by ? `${item.sent_by} · ${item.status}` : item.status}
                </p>
            )}
        </div>
    );
}

export default function Thread() {
    const { conversationId } = useParams();
    const navigate = useNavigate();
    const { org, refreshList, refreshMe, placeCall, live, inboxChange } = useInbox();
    const [data, setData] = useState(null);
    const [draft, setDraft] = useState('');
    const [sending, setSending] = useState(false);
    const [error, setError] = useState('');
    const [picking, setPicking] = useState(false);
    const [adding, setAdding] = useState(false);
    const [pickingReply, setPickingReply] = useState(false);
    const [mode, setMode] = useState('text');
    const [showingPerson, setShowingPerson] = useState(false);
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
        return <div className="flex flex-1 items-center justify-center text-muted">Loading…</div>;
    }

    const { conversation, timeline, person } = data;
    const notes = timeline.filter((item) => item.type === 'note').reverse().slice(0, 5);
    const canReply = org.can_reply && !conversation.opted_out;
    const writingNote = mode === 'note' || !canReply;

    async function send(event) {
        event.preventDefault();
        const body = draft.trim();
        if (!body) return;
        setSending(true);
        setError('');
        try {
            if (writingNote) {
                await api.addNote(org.slug, conversationId, body);
            } else {
                await api.reply(org.slug, conversationId, body);
            }
            setDraft('');
            setData(await api.conversation(org.slug, conversationId));
            refreshList();
            refreshMe();
        } catch (e) {
            setError(e.message);
        } finally {
            setSending(false);
        }
    }

    async function assign(userId) {
        try {
            await api.assign(org.slug, conversationId, userId);
            setData(await api.conversation(org.slug, conversationId));
            refreshList();
            refreshMe();
        } catch (e) {
            setError(e.message);
        }
    }

    async function toggleBlock() {
        const blocking = !conversation.blocked;
        if (blocking && !window.confirm(`Block ${conversation.name || conversation.phone_display}? Their calls will get a busy signal and their texts won't reach the inbox.`)) return;
        try {
            await (blocking ? api.block : api.unblock)(org.slug, conversationId);
            setData(await api.conversation(org.slug, conversationId));
            setShowingPerson(false);
            refreshList();
            refreshMe();
        } catch (e) {
            setError(e.message);
        }
    }

    async function deleteNote(note) {
        if (!window.confirm('Delete this note?')) return;
        try {
            await api.deleteNote(org.slug, conversationId, note.id);
            setData(await api.conversation(org.slug, conversationId));
        } catch (e) {
            setError(e.message);
        }
    }

    async function toggleArchive() {
        await api.setStatus(org.slug, conversationId, conversation.status === 'archived' ? 'open' : 'archived');
        refreshList();
        refreshMe();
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
        <div className="flex h-full">
            <div className="flex min-w-0 flex-1 flex-col">
                <header className="safe-top border-b border-line bg-white">
                    <div className="flex items-center gap-2 px-4 py-2.5 md:px-6 md:py-3">
                        <BackButton />
                        <div className="min-w-0 flex-1">
                            <h1 className="truncate text-[17px] font-semibold md:text-xl">
                                <button onClick={() => setShowingPerson(true)} className="max-w-full truncate text-left xl:pointer-events-none" aria-label={`About ${conversation.name || conversation.phone_display}`}>
                                    {conversation.name || conversation.phone_display}
                                </button>
                            </h1>
                            <div className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1">
                                {conversation.name && (
                                    <a href={`tel:${conversation.phone}`} className="text-[13px] text-muted">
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
                            className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-answer-soft text-answer active:bg-answer-soft/70"
                            aria-label="Call"
                            title="Call as the organization"
                        >
                            <PhoneIcon />
                        </button>
                        <button
                            onClick={toggleArchive}
                            aria-label={conversation.status === 'archived' ? 'Move to inbox' : 'Archive'}
                            className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-muted active:bg-mist md:w-auto md:rounded-xl md:border md:border-line md:px-3.5 md:text-[15px] md:text-ink md:hover:bg-mist"
                        >
                            <ArchiveIcon className="h-5 w-5 md:hidden" />
                            <span className="hidden md:inline">{conversation.status === 'archived' ? 'Move to inbox' : 'Archive'}</span>
                        </button>
                    </div>
                </header>

                {conversation.blocked && (
                    <p className="border-b border-line bg-red-50 px-4 py-2 text-[15px] text-red-800 md:px-6">This number is blocked. Its calls get a busy signal and its texts stay out of the inbox.</p>
                )}
                <div className="flex-1 overflow-y-auto px-4 py-4 md:px-6">
                    <div className="flex flex-col gap-2">
                        {timeline.map((item, index) => {
                            const previous = timeline[index - 1];
                            const showTime = !previous || new Date(item.at) - new Date(previous.at) > 30 * 60000;
                            return (
                                <div key={`${item.type}-${item.id}`} className="flex flex-col">
                                    {showTime && <p className="my-3 text-center text-[13px] text-muted">{fullTime(item.at)}</p>}
                                    {item.type === 'voicemail' ? (
                                        <VoicemailBubble item={item} />
                                    ) : item.type === 'call' ? (
                                        <CallBubble item={item} />
                                    ) : item.type === 'donation' ? (
                                        <DonationEntry item={item} />
                                    ) : item.type === 'note' ? (
                                        <NoteEntry item={item} onDelete={deleteNote} />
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

                {pickingReply && (
                    <SavedReplyPicker
                        org={org}
                        onClose={() => setPickingReply(false)}
                        onChoose={(body) => {
                            setDraft(fillSavedReply(body, conversation.name));
                            setPickingReply(false);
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

                <footer className="safe-bottom border-t border-line bg-white px-3 pt-2 md:px-6 md:pt-3">
                    {error && <p className="mb-2 px-1 text-sm text-red-700">{error}</p>}
                    {!canReply && (
                        <p className="px-1 pb-2 text-center text-[15px] text-muted">
                            {conversation.opted_out
                                ? 'This person texted STOP. They need to text START before you can reply.'
                                : 'Replies turn on once texting registration (A2P 10DLC) is approved.'}{' '}
                            You can still leave a note for the team.
                        </p>
                    )}
                    <div className="flex items-center gap-1.5 pb-2">
                        {canReply && (
                            <div className="mr-1 flex rounded-full bg-mist p-0.5 text-[13px]" role="radiogroup" aria-label="Write">
                                {[
                                    ['text', 'Text'],
                                    ['note', 'Note'],
                                ].map(([value, label]) => (
                                    <button
                                        key={value}
                                        type="button"
                                        role="radio"
                                        aria-checked={mode === value}
                                        onClick={() => setMode(value)}
                                        className={`rounded-full px-3 py-1 font-medium ${mode === value ? 'bg-white text-ink shadow-sm' : 'text-muted'}`}
                                    >
                                        {label}
                                    </button>
                                ))}
                            </div>
                        )}
                        {canReply && !writingNote && (
                            <button type="button" onClick={() => setPickingReply(true)} className="rounded-full border border-line px-3 py-1 text-[13px] font-medium active:bg-mist md:hover:bg-mist">
                                Saved replies
                            </button>
                        )}
                    </div>
                    <form onSubmit={send} className="flex items-end gap-2 pb-1">
                        <label className="flex flex-1">
                            <span className="sr-only">{writingNote ? 'Note for the team' : 'Text message'}</span>
                            <textarea
                                rows={1}
                                value={draft}
                                onChange={(e) => setDraft(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter' && !e.shiftKey && window.matchMedia('(pointer: fine)').matches) send(e);
                                }}
                                placeholder={writingNote ? 'Note only your team can see' : `Text ${conversation.name ? conversation.name.split(/\s+/)[0] : conversation.phone_display}`}
                                className={`max-h-32 min-h-11 flex-1 resize-none rounded-[22px] border px-4 py-2.5 text-base outline-none focus:ring-2 ${
                                    writingNote ? 'border-dashed border-muted/60 bg-mist focus:ring-line' : 'border-line focus:border-brand focus:ring-brand-soft'
                                }`}
                            />
                        </label>
                        <button
                            disabled={sending || !draft.trim()}
                            className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-white disabled:opacity-40 ${writingNote ? 'bg-ink' : 'bg-brand'}`}
                            aria-label={writingNote ? 'Save note' : 'Send'}
                        >
                            <SendIcon />
                        </button>
                    </form>
                </footer>
            </div>

            <aside className="hidden w-80 shrink-0 overflow-y-auto border-l border-line bg-white p-6 xl:block" aria-label="About this person">
                <PersonDetails conversation={conversation} person={person} notes={notes} onToggleBlock={toggleBlock} onAssign={assign} />
            </aside>

            {showingPerson && (
                <div className="fixed inset-0 z-40 flex items-end justify-center bg-ink/40 md:items-center xl:hidden" onClick={() => setShowingPerson(false)}>
                    <div className="safe-bottom max-h-[85vh] w-full max-w-md overflow-y-auto rounded-t-2xl bg-white p-5 shadow-xl md:rounded-2xl" onClick={(e) => e.stopPropagation()}>
                        <PersonDetails conversation={conversation} person={person} notes={notes} onToggleBlock={toggleBlock} onAssign={assign} />
                        <button onClick={() => setShowingPerson(false)} className="mt-6 w-full rounded-xl bg-mist px-4 py-3 font-medium active:bg-line">
                            Done
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}
