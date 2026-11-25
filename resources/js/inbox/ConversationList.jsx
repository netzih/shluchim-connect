import { useState } from 'react';
import { Link, NavLink, useParams } from 'react-router';
import { api } from './api.js';
import { initials, relativeTime } from './format.js';
import { usePolling } from './usePolling.js';
import { useInbox } from './Shell.jsx';
import { permission, pushSupport } from './push.js';
import { PhoneIcon } from './Calling.jsx';

const BANNER_KEY = 'connect.alertsPromptDismissed';

function bannerDismissed() {
    try {
        return localStorage.getItem(BANNER_KEY) === '1';
    } catch {
        return false;
    }
}

export default function ConversationList() {
    const { me, org, switchOrg, logout, listVersion, refreshMe, live } = useInbox();
    const { conversationId } = useParams();
    const [status, setStatus] = useState('open');
    const [search, setSearch] = useState('');
    const [conversations, setConversations] = useState(null);
    const [menuOpen, setMenuOpen] = useState(false);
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

    const canManage = ['owner', 'admin'].includes(org.role);

    return (
        <div className="flex h-full flex-col">
            <header className="safe-top border-b border-slate-200 bg-white/90 backdrop-blur">
                <div className="flex items-center justify-between px-4 pt-3">
                    <div className="min-w-0">
                        {me.organizations.length > 1 ? (
                            <select
                                value={org.slug}
                                onChange={(e) => switchOrg(e.target.value)}
                                className="max-w-full truncate bg-transparent text-lg font-semibold outline-none"
                            >
                                {me.organizations.map((o) => (
                                    <option key={o.slug} value={o.slug}>
                                        {o.name}
                                    </option>
                                ))}
                            </select>
                        ) : (
                            <h1 className="truncate text-lg font-semibold">{org.name}</h1>
                        )}
                        {org.number && <p className="text-xs text-slate-500">{org.number}</p>}
                    </div>
                    <div className="relative flex items-center">
                        <Link to="/app/call" className="rounded-full p-2 text-green-600 active:bg-slate-100" aria-label="New call" title="New call">
                            <PhoneIcon className="h-6 w-6" />
                        </Link>
                        <button onClick={() => setMenuOpen((open) => !open)} className="rounded-full p-2 text-slate-500 active:bg-slate-100" aria-label="Menu">
                            <svg viewBox="0 0 24 24" className="h-6 w-6" fill="currentColor">
                                <circle cx="5" cy="12" r="2" />
                                <circle cx="12" cy="12" r="2" />
                                <circle cx="19" cy="12" r="2" />
                            </svg>
                        </button>
                        {menuOpen && (
                            <div className="absolute right-0 top-full z-20 mt-1 w-52 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-lg" onClick={() => setMenuOpen(false)}>
                                <Link to="/app/voicemails" className="block px-4 py-3 text-sm active:bg-slate-50">
                                    All voicemails
                                </Link>
                                <Link to="/app/alerts" className="block px-4 py-3 text-sm active:bg-slate-50">
                                    Alerts
                                </Link>
                                {canManage && (
                                    <a href={`/admin/${org.slug}/profile`} className="block px-4 py-3 text-sm active:bg-slate-50">
                                        Settings
                                    </a>
                                )}
                                <button onClick={logout} className="block w-full px-4 py-3 text-left text-sm text-red-600 active:bg-slate-50">
                                    Sign out
                                </button>
                            </div>
                        )}
                    </div>
                </div>
                <div className="px-4 py-2">
                    <input
                        type="search"
                        placeholder="Search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        className="w-full rounded-lg bg-slate-100 px-3 py-2 text-base outline-none placeholder:text-slate-400"
                    />
                </div>
                <div className="flex gap-1 px-4 pb-2">
                    {['open', 'archived'].map((value) => (
                        <button
                            key={value}
                            onClick={() => setStatus(value)}
                            className={`rounded-full px-3 py-1 text-sm ${status === value ? 'bg-blue-600 text-white' : 'text-slate-600 active:bg-slate-100'}`}
                        >
                            {value === 'open' ? 'Inbox' : 'Archived'}
                        </button>
                    ))}
                </div>
            </header>

            {showAlertsPrompt && (
                <div className="flex items-center gap-3 border-b border-blue-100 bg-blue-50 px-4 py-2 text-sm">
                    <p className="flex-1 text-blue-900">Get alerts for new texts and voicemails.</p>
                    <Link to="/app/alerts" className="font-semibold text-blue-700">
                        Set up
                    </Link>
                    <button onClick={dismissAlertsPrompt} className="-mr-2 p-2 text-blue-400" aria-label="Dismiss">
                        ✕
                    </button>
                </div>
            )}

            <ul className="flex-1 overflow-y-auto">
                {conversations === null && <li className="p-6 text-center text-slate-400">Loading…</li>}
                {conversations?.length === 0 && (
                    <li className="p-8 text-center text-sm text-slate-400">{search ? 'No matches.' : status === 'open' ? 'No conversations yet.' : 'Nothing archived.'}</li>
                )}
                {conversations?.map((c) => (
                    <li key={c.id}>
                        <NavLink
                            to={`/app/c/${c.id}`}
                            className={`flex items-center gap-3 px-4 py-3 active:bg-slate-50 ${String(c.id) === conversationId ? 'bg-blue-50' : ''}`}
                        >
                            <div className="relative">
                                <div className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-slate-200 text-sm font-semibold text-slate-600">
                                    {initials(c.name)}
                                </div>
                                {c.unread_count > 0 && <span className="absolute -left-1 top-1/2 h-2.5 w-2.5 -translate-y-1/2 rounded-full bg-blue-600" />}
                            </div>
                            <div className="min-w-0 flex-1 border-b border-slate-100 pb-3">
                                <div className="flex items-baseline justify-between gap-2">
                                    <p className={`truncate ${c.unread_count > 0 ? 'font-semibold' : 'font-medium'}`}>{c.name || c.phone_display}</p>
                                    <span className="shrink-0 text-xs text-slate-400">{relativeTime(c.last_activity_at)}</span>
                                </div>
                                <p className={`truncate text-sm ${c.unread_count > 0 ? 'text-slate-800' : 'text-slate-500'}`}>{c.last_preview}</p>
                            </div>
                        </NavLink>
                    </li>
                ))}
            </ul>
        </div>
    );
}
