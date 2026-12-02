import { useState } from 'react';
import { Link } from 'react-router';
import { MyPhoneForm } from './Calling.jsx';
import { useInbox } from './Shell.jsx';

const ROW = 'flex items-center justify-between gap-3 px-4 py-3.5 text-[15px]';

/**
 * The "You" tab: who is signed in, which organization is open, the phone calls ring, alerts, settings and sign out.
 */
export default function Account() {
    const { me, org, switchOrg, logout } = useInbox();
    const [changingPhone, setChangingPhone] = useState(false);
    const canManage = ['owner', 'admin'].includes(org.role);

    return (
        <div className="flex h-full flex-col bg-white">
            <header className="safe-top border-b border-line">
                <div className="px-4 pb-3 pt-4 md:px-6">
                    <h1 className="text-[28px] font-bold leading-tight tracking-tight md:text-2xl">{me.name}</h1>
                    <p className="text-[15px] text-muted">{me.email}</p>
                </div>
            </header>

            <div className="mx-auto w-full max-w-xl flex-1 space-y-6 overflow-y-auto p-4 md:p-6">
                {me.organizations.length > 1 && (
                    <section className="space-y-2">
                        <h2 className="text-lg font-semibold">Organization</h2>
                        <ul className="divide-y divide-line overflow-hidden rounded-xl border border-line">
                            {me.organizations.map((o) => (
                                <li key={o.slug}>
                                    <button onClick={() => switchOrg(o.slug)} className={`${ROW} w-full text-left active:bg-mist`} aria-current={o.slug === org.slug ? 'true' : undefined}>
                                        <span className="min-w-0">
                                            <span className={`block truncate ${o.slug === org.slug ? 'font-semibold' : ''}`}>{o.name}</span>
                                            {o.number && <span className="block text-[13px] text-muted">{o.number}</span>}
                                        </span>
                                        {o.slug === org.slug ? (
                                            <span className="text-[13px] font-medium text-brand">Open</span>
                                        ) : (
                                            o.unread > 0 && <span className="rounded-full bg-brand px-2 text-[13px] font-semibold leading-6 text-white">{o.unread}</span>
                                        )}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                <section className="space-y-2">
                    <h2 className="text-lg font-semibold">Your phone for calls</h2>
                    {changingPhone ? (
                        <MyPhoneForm intro="When you place a call and choose Ring my phone, we ring this number first." onSaved={() => setChangingPhone(false)} onCancel={() => setChangingPhone(false)} />
                    ) : (
                        <div className="flex items-center justify-between gap-3 rounded-xl border border-line px-4 py-3.5">
                            <span className={me.phone ? 'text-[15px]' : 'text-[15px] text-muted'}>{me.phone_display || 'Not set yet'}</span>
                            <button onClick={() => setChangingPhone(true)} className="text-[15px] font-medium text-brand">
                                {me.phone ? 'Change' : 'Add'}
                            </button>
                        </div>
                    )}
                </section>

                <section className="divide-y divide-line overflow-hidden rounded-xl border border-line">
                    <Link to="/app/alerts" className={`${ROW} active:bg-mist`}>
                        Alerts on this device
                        <span className="text-muted" aria-hidden="true">
                            ›
                        </span>
                    </Link>
                    {canManage && (
                        <a href={`/admin/${org.slug}/profile`} className={`${ROW} active:bg-mist`}>
                            Settings for {org.name}
                            <span className="text-muted" aria-hidden="true">
                                ›
                            </span>
                        </a>
                    )}
                    <button onClick={logout} className={`${ROW} w-full text-left text-red-700 active:bg-mist`}>
                        Sign out
                    </button>
                </section>
            </div>
        </div>
    );
}
