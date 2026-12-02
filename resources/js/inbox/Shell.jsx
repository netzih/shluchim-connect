import { createContext, useCallback, useContext, useEffect, useState } from 'react';
import { Link, NavLink, Outlet, useLocation, useMatch, useNavigate, useSearchParams } from 'react-router';
import { api } from './api.js';
import ConversationList from './ConversationList.jsx';
import { CallSheet } from './Calling.jsx';
import ActiveCall from './ActiveCall.jsx';
import { rememberMethod } from './browserCall.js';
import { currentSubscription, setBadge } from './push.js';
import { useLiveInbox } from './live.js';
import { initials } from './format.js';
import { AppMark, ChatIcon, ChevronDownIcon, MicIcon, PersonIcon, PhoneIcon } from './icons.jsx';

const InboxContext = createContext(null);

export const useInbox = () => useContext(InboxContext);

const ORG_KEY = 'connect.org';

function storedOrg() {
    try {
        return localStorage.getItem(ORG_KEY);
    } catch {
        return null;
    }
}

function rememberOrg(slug) {
    try {
        localStorage.setItem(ORG_KEY, slug);
    } catch {
        // Private browsing: the choice just won't persist.
    }
}

export default function Shell() {
    const navigate = useNavigate();
    const [me, setMe] = useState(null);
    const [orgSlug, setOrgSlug] = useState(storedOrg);
    const [listVersion, setListVersion] = useState(0);
    const [pendingCall, setPendingCall] = useState(null);
    const [appCall, setAppCall] = useState(null);
    const endAppCall = useCallback(() => {
        setAppCall(null);
        setListVersion((v) => v + 1);
    }, []);
    const atIndex = useMatch('/app');
    const [searchParams, setSearchParams] = useSearchParams();
    // Alerts link to "/app/c/5?org=slug" so a tap opens the right organization.
    const requestedOrg = searchParams.get('org');

    const loadMe = useCallback(async () => {
        try {
            setMe(await api.me());
        } catch (e) {
            if (e.status === 401) navigate('/app/login', { replace: true });
        }
    }, [navigate]);

    useEffect(() => {
        loadMe();
    }, [loadMe]);

    useEffect(() => {
        if (!requestedOrg) return;
        rememberOrg(requestedOrg);
        setOrgSlug(requestedOrg);
        setSearchParams(
            (params) => {
                params.delete('org');
                return params;
            },
            { replace: true },
        );
    }, [requestedOrg, setSearchParams]);

    // After a deploy, reload into the new version, but never in the middle of a call.
    useEffect(() => {
        const loaded = document.querySelector('meta[name="app-version"]')?.content;
        const typing = [...document.querySelectorAll('textarea, input')].some((field) => field === document.activeElement || (field.tagName === 'TEXTAREA' && field.value));
        if (me?.app_version && loaded && me.app_version !== loaded && loaded !== 'dev' && !appCall && !typing) {
            window.location.reload();
        }
    }, [me, appCall]);

    const activeSlug = requestedOrg || orgSlug;
    const org = me?.organizations.find((o) => o.slug === activeSlug) || me?.organizations[0];
    const { live, change: inboxChange } = useLiveInbox(me?.live, org?.id);

    // Something changed in this inbox: reload the list, and the unread counts for the app badge.
    useEffect(() => {
        if (!inboxChange) return;
        setListVersion((v) => v + 1);
        loadMe();
    }, [inboxChange, loadMe]);

    useEffect(() => {
        if (me) setBadge(me.organizations.reduce((total, o) => total + o.unread, 0));
    }, [me]);

    if (!me) {
        return (
            <div className="flex h-full items-center justify-center">
                <AppMark className="h-14 w-14 animate-pulse" />
            </div>
        );
    }

    if (me.organizations.length === 0) {
        return <div className="flex h-full items-center justify-center p-8 text-center text-muted">Your account isn't part of an organization yet. Ask whoever runs your Chabad house's phone line to add you on the Team page.</div>;
    }

    const context = {
        me,
        org,
        refreshMe: loadMe,
        refreshList: () => setListVersion((v) => v + 1),
        live,
        inboxChange,
        // With a method, skip the choice: "app" starts the in-app call, "phone" rings the staff member's phone right away.
        placeCall: (to, label, method) => {
            if (method === 'app') {
                rememberMethod('app');
                setAppCall({ to, label, key: Date.now() });
            } else {
                setPendingCall({ to, label, autoStart: method === 'phone' });
            }
        },
        startAppCall: (to, label) => setAppCall({ to, label, key: Date.now() }),
        listVersion,
        switchOrg: (slug) => {
            rememberOrg(slug);
            setOrgSlug(slug);
            navigate('/app');
        },
        logout: async () => {
            // Stop alerts on this device so the next person to sign in here doesn't get them.
            const subscription = await currentSubscription().catch(() => null);
            if (subscription) {
                await api.pushRemove(subscription.endpoint).catch(() => {});
                await subscription.unsubscribe().catch(() => {});
            }
            setBadge(0);
            await api.logout().catch(() => {});
            navigate('/app/login', { replace: true });
        },
    };

    return (
        <InboxContext.Provider value={context}>
            <div className="flex h-full flex-col">
                <TopBar />
                <div className="flex min-h-0 flex-1">
                    <aside className={`${atIndex ? 'flex' : 'hidden'} w-full flex-col md:flex md:w-[380px] md:shrink-0 md:border-r md:border-line`}>
                        <ConversationList />
                    </aside>
                    <main className={`${atIndex ? 'hidden' : 'flex'} min-w-0 flex-1 flex-col md:flex`}>
                        <Outlet />
                    </main>
                </div>
                <TabBar />
            </div>
            {pendingCall && (
                <CallSheet
                    call={pendingCall}
                    onClose={() => {
                        setPendingCall(null);
                        setListVersion((v) => v + 1);
                    }}
                />
            )}
            {appCall && <ActiveCall key={appCall.key} to={appCall.to} label={appCall.label} onDone={endAppCall} />}
        </InboxContext.Provider>
    );
}

const LINE = {
    open: {
        dot: 'bg-answer',
        title: 'Line open.',
        text: (line) => {
            const what = line.special_day ? `the ${line.special_day} greeting and the menu` : 'the menu';
            return line.until ? `Callers hear ${what} until ${line.until}.` : `Callers hear ${what}.`;
        },
    },
    after_hours: { dot: 'bg-brand', title: 'After hours.', text: () => 'Callers hear the after-hours message.' },
    closed: {
        dot: 'bg-brass',
        title: 'Closed today.',
        text: (line) => `Callers hear the ${line.special_day ? `${line.special_day} ` : ''}message and can leave a voicemail.`,
    },
    shabbos: { dot: 'bg-muted', title: 'Shabbos mode.', text: () => 'Callers hear the Shabbos message.' },
};

/**
 * What a caller hears if they call right now. Shown at the top of the inbox.
 */
export function LineStrip({ className = '' }) {
    const { org } = useInbox();
    const state = org.line && LINE[org.line.status];
    if (!state) return null;

    return (
        <p className={`flex items-center gap-2.5 text-[15px] ${className}`}>
            <span className={`h-2.5 w-2.5 shrink-0 rounded-full ${state.dot}`} />
            <span className="min-w-0">
                <strong className="font-semibold">{state.title}</strong> {state.text(org.line)}
            </span>
        </p>
    );
}

/**
 * The organization's name, as a switcher when the person belongs to more than one.
 */
export function OrgName({ className = '' }) {
    const { me, org, switchOrg } = useInbox();

    if (me.organizations.length < 2) {
        return <span className={`block truncate ${className}`}>{org.name}</span>;
    }

    return (
        <label className={`relative flex min-w-0 items-center gap-1 ${className}`}>
            <span className="sr-only">Organization</span>
            <select value={org.slug} onChange={(e) => switchOrg(e.target.value)} className="min-w-0 cursor-pointer appearance-none truncate bg-transparent pr-5 outline-none">
                {me.organizations.map((o) => (
                    <option key={o.slug} value={o.slug}>
                        {o.name}
                        {o.unread ? ` (${o.unread})` : ''}
                    </option>
                ))}
            </select>
            <ChevronDownIcon className="pointer-events-none absolute right-0 h-4 w-4 text-muted" />
        </label>
    );
}

function inInbox(pathname) {
    return pathname === '/app' || pathname.startsWith('/app/c/') || pathname === '/app/missed';
}

const NAV_LINK = 'rounded-lg px-3 py-2 text-[15px] text-ink hover:bg-mist';
const NAV_ACTIVE = 'rounded-lg px-3 py-2 text-[15px] font-semibold bg-brand-soft text-brand-deep';

/**
 * The bar across the top on a computer: organization, line status, sections and the call button.
 */
function TopBar() {
    const { me, org, logout } = useInbox();
    const { pathname } = useLocation();
    const [menuOpen, setMenuOpen] = useState(false);
    const canManage = ['owner', 'admin'].includes(org.role);

    return (
        <header className="hidden items-center gap-5 border-b border-line bg-white px-5 py-3 md:flex">
            <Link to="/app" className="flex min-w-0 shrink items-center gap-3" aria-label="Inbox">
                <AppMark className="h-9 w-9 shrink-0" />
            </Link>
            <div className="min-w-0 max-w-xs">
                <OrgName className="text-[17px] font-semibold" />
                {org.number && <p className="text-[13px] text-muted">{org.number}</p>}
            </div>
            <LineStrip className="hidden rounded-full bg-mist px-4 py-2 lg:flex" />
            <nav aria-label="Main" className="ml-auto flex items-center gap-1">
                <Link to="/app" className={inInbox(pathname) ? NAV_ACTIVE : NAV_LINK} aria-current={inInbox(pathname) ? 'page' : undefined}>
                    Inbox
                </Link>
                <NavLink to="/app/voicemails" className={({ isActive }) => (isActive ? NAV_ACTIVE : NAV_LINK)}>
                    Voicemails
                </NavLink>
                <NavLink to="/app/alerts" className={({ isActive }) => (isActive ? NAV_ACTIVE : NAV_LINK)}>
                    Alerts
                </NavLink>
                {canManage && (
                    <a href={`/admin/${org.slug}/profile`} className={NAV_LINK}>
                        Settings
                    </a>
                )}
            </nav>
            <Link to="/app/call" className="flex items-center gap-2 rounded-lg bg-answer px-4 py-2 text-[15px] font-semibold text-white hover:bg-answer/90">
                <PhoneIcon className="h-[18px] w-[18px]" />
                Call
            </Link>
            <div className="relative">
                <button
                    onClick={() => setMenuOpen((open) => !open)}
                    className="flex h-10 w-10 items-center justify-center rounded-full bg-mist text-sm font-semibold text-brand-deep"
                    aria-label="Your account"
                    aria-expanded={menuOpen}
                >
                    {initials(me.name, '?')}
                </button>
                {menuOpen && (
                    <div className="absolute right-0 top-full z-30 mt-2 w-64 overflow-hidden rounded-xl border border-line bg-white shadow-lg" onClick={() => setMenuOpen(false)}>
                        <div className="border-b border-line px-4 py-3">
                            <p className="truncate font-medium">{me.name}</p>
                            <p className="truncate text-[13px] text-muted">{me.email}</p>
                        </div>
                        <Link to="/app/me" className="block px-4 py-3 text-[15px] hover:bg-mist">
                            Your phone and alerts
                        </Link>
                        <button onClick={logout} className="block w-full px-4 py-3 text-left text-[15px] text-red-700 hover:bg-mist">
                            Sign out
                        </button>
                    </div>
                )}
            </div>
        </header>
    );
}

const TABS = [
    { to: '/app', label: 'Inbox', Icon: ChatIcon, match: inInbox },
    { to: '/app/voicemails', label: 'Voicemail', Icon: MicIcon, match: (p) => p === '/app/voicemails' },
    { to: '/app/call', label: 'Call', Icon: PhoneIcon, match: (p) => p === '/app/call' },
    { to: '/app/me', label: 'You', Icon: PersonIcon, match: (p) => p === '/app/me' || p === '/app/alerts' },
];

/**
 * The tabs along the bottom on a phone. Hidden inside a conversation, where the reply box needs the room.
 */
function TabBar() {
    const { me } = useInbox();
    const { pathname } = useLocation();
    const unread = me.organizations.reduce((total, o) => total + o.unread, 0);

    if (pathname.startsWith('/app/c/')) return null;

    return (
        <nav aria-label="Main" className="safe-bottom grid grid-cols-4 border-t border-line bg-white px-2 pt-1.5 md:hidden">
            {TABS.map(({ to, label, Icon, match }) => {
                const active = match(pathname);
                return (
                    <Link
                        key={to}
                        to={to}
                        aria-current={active ? 'page' : undefined}
                        className={`relative flex flex-col items-center gap-1 py-1.5 text-xs ${active ? 'font-semibold text-brand' : 'text-muted'}`}
                    >
                        <Icon className="h-6 w-6" />
                        {label}
                        {to === '/app' && unread > 0 && (
                            <span className="absolute left-1/2 top-0.5 ml-2 min-w-[18px] rounded-full bg-brand px-1 text-center text-[11px] font-semibold leading-[18px] text-white">
                                {unread > 99 ? '99+' : unread}
                            </span>
                        )}
                    </Link>
                );
            })}
        </nav>
    );
}

