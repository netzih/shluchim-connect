import { useState } from 'react';
import { Link, NavLink, useParams } from 'react-router';
import { api } from './api.js';
import { initials, relativeTime } from './format.js';
import { usePolling } from './usePolling.js';
import { LineStrip, OrgName, useInbox } from './Shell.jsx';
import { permission, pushSupport } from './push.js';
import { CloseIcon, PhoneIcon, SearchIcon } from './icons.jsx';

const BANNER_KEY = 'connect.alertsPromptDismissed';

function bannerDismissed() {
    try {
        return localStorage.getItem(BANNER_KEY) === '1';
    } catch {
        return false;
    }
}

export default function ConversationList() {
    const { me, org, listVersion, refreshMe, live } = useInbox();
    const { conversationId } = useParams();
    const [status, setStatus] = useState('open');
    const [search, setSearch] = useState('');
    const [conversations, setConversations] = useState(null);
    const [hideAlertsPrompt, setHideAlertsPrompt] = useState(bannerDismissed);
    const support = pushSupport();
    const showAlertsPrompt =
        !hideAlertsPrompt && me.push_public_key && (support === 'ios-install' || (support === 'supported' && permission() === 'default'));

    function dismissAlertsPrompt() {
        try {
            localStorage.setItem(BANNER_KEY, '1');
        } catch {
            // Private browsing: it will show again next time.
        }
        setHideAlertsPrompt(true);
    }

    usePolling(
        async () => {
            try {
                const result = await api.conversations(org.slug, { status, search });
                setConversations(result.data);
            } catch {
                // Keep showing the last list; the next poll will retry.
            }
        },
        // While live updates are connected, polling is only a safety net.
        live ? 60000 : 10000,
        [org.slug, status, search, listVersion],
    );

    usePolling(refreshMe, 30000, [org.slug]);

    return (
        <div className="flex h-full flex-col bg-white">
            <header className="safe-top">
                <LineStrip className="bg-mist px-4 py-3 md:hidden" />
                <div className="px-4 pt-4 md:hidden">
                    <h1 className="text-[28px] font-bold leading-tight tracking-tight">Inbox</h1>
                    <OrgName className="text-[15px] text-muted" />
                </div>
                <div className="px-4 pt-3 md:pt-4">
                    <label className="flex items-center gap-2 rounded-xl bg-mist px-3 focus-within:ring-2 focus-within:ring-brand">
                        <SearchIcon className="h-[18px] w-[18px] shrink-0 text-muted" />
                        <span className="sr-only">Search</span>
                        <input
                            type="search"
                            placeholder="Search names, numbers, messages"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            className="min-w-0 flex-1 bg-transparent py-2.5 text-base outline-none placeholder:text-muted"
                        />
                    </label>
                </div>
                <div className="flex gap-1.5 overflow-x-auto px-4 py-3" role="tablist" aria-label="Show">
                    {[
                        ['open', 'Inbox'],
                        ['mine', org.mine ? `Mine · ${org.mine}` : 'Mine'],
                        ['needs_reply', org.needs_reply ? `Needs reply · ${org.needs_reply}` : 'Needs reply'],
                        ['archived', 'Archived'],
                    ].map(([value, label]) => (
                        <button
                            key={value}
                            role="tab"
                            aria-selected={status === value}
                            onClick={() => setStatus(value)}
                            className={`shrink-0 whitespace-nowrap rounded-full px-3.5 py-1.5 text-sm ${status === value ? 'bg-ink font-medium text-white' : 'bg-mist text-ink md:bg-transparent md:hover:bg-mist'}`}
                        >
                            {label}
                        </button>
                    ))}
                </div>
            </header>

            {showAlertsPrompt && (
                <div className="mx-4 mb-2 flex items-center gap-3 rounded-xl bg-brand-soft px-4 py-2.5 text-sm">
                    <p className="flex-1 text-brand-deep">Get an alert on this device for new texts and voicemails.</p>
                    <Link to="/app/alerts" className="font-semibold text-brand">
                        Turn on
                    </Link>
                    <button onClick={dismissAlertsPrompt} className="-mr-2 p-2 text-brand-deep/70" aria-label="Dismiss">
                        <CloseIcon className="h-4 w-4" />
                    </button>
                </div>
            )}

            {status === 'open' && !search && org.missed_callers > 0 && (
                <Link to="/app/missed" className="mx-4 mb-2 flex items-center gap-3 rounded-2xl bg-mist px-4 py-3 active:bg-line md:hover:bg-brand-soft">
                    <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-white text-brand">
                        <PhoneIcon className="h-5 w-5" />
                    </span>
                    <span className="min-w-0 flex-1">
                        <span className="block font-semibold">Missed calls</span>
                        <span className="block text-[15px] text-muted">
                            {org.missed_callers === 1 ? '1 person called' : `${org.missed_callers} people called`} and nobody answered.
                        </span>
                    </span>
                    <span className="text-[15px] font-medium text-brand">See who</span>
                </Link>
            )}

            <ul className="flex-1 overflow-y-auto px-2 pb-4">
                {conversations === null && <li className="p-6 text-center text-muted">Loading…</li>}
                {conversations?.length === 0 && (
                    <li className="px-6 py-10 text-center text-[15px] text-muted">
                        {search
                            ? `Nothing matches "${search}".`
                            : { open: 'When someone texts or leaves a voicemail, it shows up here.', mine: 'Conversations assigned to you show up here.', needs_reply: 'Everyone has an answer. Nice work.', archived: 'Conversations you archive show up here.' }[status]}
                    </li>
                )}
                {conversations?.map((c) => {
                    const unread = c.unread_count > 0;
                    const selected = String(c.id) === conversationId;
                    return (
                        <li key={c.id}>
                            <NavLink
                                to={`/app/c/${c.id}`}
                                className={`flex items-center gap-3 rounded-xl px-3 py-3 ${selected ? 'bg-brand-soft' : 'active:bg-mist md:hover:bg-mist'}`}
                            >
                                <span
                                    className={`relative flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-[15px] font-semibold ${
                                        unread ? 'bg-brand text-white' : 'bg-mist text-muted'
                                    }`}
                                >
                                    {initials(c.name)}
                                    {unread && <span className="absolute -right-0.5 -top-0.5 h-3 w-3 rounded-full border-2 border-white bg-brass" />}
                                </span>
                                <span className="min-w-0 flex-1">
                                    <span className="flex items-baseline justify-between gap-2">
                                        <span className={`truncate text-[17px] ${unread ? 'font-semibold' : 'font-medium'}`}>
                                            {c.name || c.phone_display}
                                            {c.blocked && <span className="ml-2 rounded-full bg-red-50 px-2 py-0.5 align-middle text-xs font-medium text-red-800">Blocked</span>}
                                            {c.assigned_to && status !== 'mine' && (
                                                <span className="ml-2 rounded-full bg-brand-soft px-2 py-0.5 align-middle text-xs font-medium text-brand-deep">
                                                    {c.assigned_to.id === me.id ? 'You' : c.assigned_to.name.split(/\s+/)[0]}
                                                </span>
                                            )}
                                        </span>
                                        <span className="shrink-0 text-[13px] text-muted">{relativeTime(c.last_activity_at)}</span>
                                    </span>
                                    <span className={`block truncate text-[15px] ${unread ? 'text-ink' : 'text-muted'}`}>
                                        {unread && <span className="sr-only">Unread: </span>}
                                        {c.last_preview}
                                    </span>
                                </span>
                            </NavLink>
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}
