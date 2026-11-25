import { createContext, useCallback, useContext, useEffect, useState } from 'react';
import { Outlet, useMatch, useNavigate, useSearchParams } from 'react-router';
import { api } from './api.js';
import ConversationList from './ConversationList.jsx';
import { CallSheet } from './Calling.jsx';
import ActiveCall from './ActiveCall.jsx';
import { rememberMethod } from './browserCall.js';
import { currentSubscription, setBadge } from './push.js';
import { useLiveInbox } from './live.js';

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
        return <div className="flex h-full items-center justify-center text-slate-400">Loading…</div>;
    }

    if (me.organizations.length === 0) {
        return <div className="flex h-full items-center justify-center p-8 text-center text-slate-500">Your account is not part of any organization yet.</div>;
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
            <div className="flex h-full">
                <aside className={`${atIndex ? 'flex' : 'hidden'} w-full flex-col border-r border-slate-200 md:flex md:w-96 md:shrink-0`}>
                    <ConversationList />
                </aside>
                <main className={`${atIndex ? 'hidden' : 'flex'} min-w-0 flex-1 flex-col md:flex`}>
                    <Outlet />
                </main>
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
