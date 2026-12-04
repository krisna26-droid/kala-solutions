import React from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { t } from '../i18n';
import LanguageSwitcher from '../Components/LanguageSwitcher';

export default function AppLayout({ title, children }) {
    const { url, props } = usePage();
    const { auth, activeProperty, flash, impersonation } = props;

    const nav = [
        { href: '/dashboard', label: 'Dashboard' },
        { href: '/tape-chart', label: 'Tape Chart (Live)' },
        { href: '/calendar', label: t('nav.calendar') },
        { href: '/reservations', label: t('nav.reservations') },
        { href: '/guests', label: 'Guests & Compliance' },
        { href: '/housekeeping', label: t('nav.housekeeping') },
        { href: '/cash-audit', label: t('nav.cash_audit') },
        { href: '/rates', label: 'Rates & Inventory' },
        { href: '/channels', label: 'Channel Manager' },
        { href: '/reports/analytics', label: 'Analytics & Reports' },
        { href: '/settings', label: 'Property Settings' },
    ];

    return (
        <div className="min-h-screen flex bg-slate-50 text-slate-900">
            <aside className="w-60 bg-[#0f2942] text-slate-100 flex flex-col shrink-0">
                <div className="px-5 py-5 border-b border-slate-700/60">
                    <div className="text-base font-bold tracking-tight text-white">{t('app.name')}</div>
                    <div className="text-xs text-teal-300 mt-0.5">{t('app.subtitle')}</div>
                </div>
                <nav className="flex-1 p-3 space-y-1">
                    {nav.map((item) => {
                        const isActive = url === item.href || url.startsWith(item.href + '/');
                        return (
                            <Link
                                key={item.href}
                                href={item.href}
                                className={`block px-3 py-2 rounded-md text-sm font-medium transition-colors ${
                                    isActive
                                        ? 'bg-teal-600 text-white shadow-sm'
                                        : 'text-slate-200 hover:bg-slate-800 hover:text-white'
                                }`}
                            >
                                {item.label}
                            </Link>
                        );
                    })}
                </nav>
                <div className="p-4 border-t border-slate-700/60 text-xs text-slate-300">
                    <div className="font-semibold text-white">{auth?.user?.name}</div>
                    <div className="truncate text-slate-400">{auth?.user?.email}</div>
                    <button
                        type="button"
                        onClick={() => router.post('/logout')}
                        className="mt-3 w-full text-left px-2.5 py-1.5 rounded bg-slate-800 hover:bg-slate-700 text-slate-200 font-medium"
                    >
                        {t('nav.logout')}
                    </button>
                </div>
            </aside>

            <div className="flex-1 flex flex-col min-w-0">
                                {impersonation?.active && (
                    <div className="bg-indigo-700 text-white px-6 py-2 text-xs flex items-center justify-between">
                        <span>
                            <strong>Platform Super Admin Mode:</strong> Viewing PMS as <strong>{impersonation.tenant_name}</strong>
                        </span>
                        <button
                            type="button"
                            onClick={() => router.post('/admin/stop-impersonating')}
                            className="px-3 py-1 rounded bg-white text-indigo-800 font-bold hover:bg-indigo-50"
                        >
                            Return to Super Admin
                        </button>
                    </div>
                )}
                <header className="h-14 bg-white border-b border-slate-200 px-6 flex items-center justify-between gap-4">
                    <h1 className="text-base font-semibold text-slate-800">{title}</h1>
                    <div className="flex items-center gap-4">
                        {activeProperty && (
                            <div className="flex items-center gap-3 text-xs text-slate-600">
                                <span className="font-semibold text-slate-800">
                                    {activeProperty.name} ({activeProperty.code})
                                </span>
                                <span className="px-2.5 py-1 rounded bg-teal-50 text-teal-800 font-semibold border border-teal-200">
                                    Business Date: {activeProperty.current_business_date}
                                </span>
                            </div>
                        )}
                        <LanguageSwitcher />
                    </div>
                </header>

                <main className="p-6 flex-1 overflow-x-auto">
                    {flash?.success && (
                        <div className="mb-4 px-4 py-3 rounded-md bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm">
                            {flash.success}
                        </div>
                    )}
                    {flash?.error && (
                        <div className="mb-4 px-4 py-3 rounded-md bg-rose-50 border border-rose-200 text-rose-800 text-sm">
                            {flash.error}
                        </div>
                    )}
                    {children}
                </main>
            </div>
        </div>
    );
}