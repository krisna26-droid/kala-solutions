import React, { useEffect, useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
// Realtime is for staff screens only: guest pages never load this layout, so they open no socket.
import '../echo';
import { useI18n } from '../i18n';
import LanguageSwitcher from '../Components/LanguageSwitcher';
import FlashBanner from '../Components/FlashBanner';
import CloseButton from '../Components/CloseButton';
import BrandMark from '../Components/BrandMark';

function NavIcon({ name }) {
    const props = {
        className: 'w-4 h-4 shrink-0',
        fill: 'none',
        viewBox: '0 0 24 24',
        stroke: 'currentColor',
        strokeWidth: 1.75,
        strokeLinecap: 'round',
        strokeLinejoin: 'round',
    };

    switch (name) {
        case 'dashboard':
            return <svg {...props}><rect x="3" y="3" width="7" height="7" rx="1" /><rect x="14" y="3" width="7" height="7" rx="1" /><rect x="3" y="14" width="7" height="7" rx="1" /><rect x="14" y="14" width="7" height="7" rx="1" /></svg>;
        case 'frontdesk':
            return <svg {...props}><path d="M3 21h18M5 21V10l7-5 7 5v11" /><path d="M9 21v-6h6v6" /></svg>;
        case 'tape':
            return <svg {...props}><path d="M3 6h18M3 12h18M3 18h18" /><rect x="6" y="4" width="6" height="4" rx="1" fill="currentColor" fillOpacity="0.25" /><rect x="11" y="10" width="8" height="4" rx="1" fill="currentColor" fillOpacity="0.25" /></svg>;
        case 'calendar':
            return <svg {...props}><rect x="3" y="4" width="18" height="18" rx="2" /><path d="M16 2v4M8 2v4M3 10h18" /></svg>;
        case 'reservations':
            return <svg {...props}><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2" /><rect x="9" y="3" width="6" height="4" rx="1" /><path d="M9 12h6M9 16h4" /></svg>;
        case 'guests':
            return <svg {...props}><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" /><circle cx="9" cy="7" r="4" /><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75" /></svg>;
        case 'housekeeping':
            return <svg {...props}><path d="M3 21h18M5 21V7l7-4 7 4v14" /><path d="M9 21v-6h6v6" /></svg>;
        case 'maintenance':
            return <svg {...props}><path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2.4-.6-.6-2.4z" /></svg>;
        case 'cash':
            return <svg {...props}><rect x="2" y="5" width="20" height="14" rx="2" /><path d="M2 10h20M6 15h4" /></svg>;
        case 'rates':
            return <svg {...props}><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6" /></svg>;
        case 'items':
            return <svg {...props}><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z" /><path d="M3 6h18M16 10a4 4 0 0 1-8 0" /></svg>;
        case 'channels':
            return <svg {...props}><circle cx="12" cy="12" r="9" /><path d="M3.6 9h16.8M3.6 15h16.8M12 3a14 14 0 0 0 0 18M12 3a14 14 0 0 1 0 18" /></svg>;
        case 'analytics':
            return <svg {...props}><path d="M3 3v18h18" /><path d="M7 15l4-4 4 3 5-6" /></svg>;
        case 'admin':
            return <svg {...props}><path d="M12 2l7 4v6c0 5-3.5 9-7 10-3.5-1-7-5-7-10V6l7-4z" /></svg>;
        default:
            return <svg {...props}><circle cx="12" cy="12" r="3" /><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33h.08a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82v.08a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" /></svg>;
    }
}

export default function AppLayout({ title, children }) {
    const [mobileNavOpen, setMobileNavOpen] = useState(false);
    useEffect(() => {
        if (!mobileNavOpen) return undefined;
        const onKey = (e) => { if (e.key === 'Escape') setMobileNavOpen(false); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [mobileNavOpen]);
    const { url, props } = usePage();
    const { t } = useI18n();
    const { auth, activeProperty, properties = [], flash, impersonation, errors = {} } = props;
    // Status errors from actions like check-in or check-out come back as validation errors; show them like flash errors.
    const bannerFlash = errors.status && !flash?.error ? { ...flash, error: errors.status } : flash;
    const user = auth?.user;
    // Fail-closed: a missing or empty permission list shows only items without a permission.
    const perms = Array.isArray(user?.permissions) ? user.permissions : [];
    // A list means any one of the permissions is enough.
    const can = (perm) => !perm || (Array.isArray(perm) ? perm.some((p) => perms.includes(p)) : perms.includes(perm));

    const rawGroups = [
        {
            heading: t('nav.group_operations'),
            items: [
                { href: '/dashboard', label: t('nav.dashboard'), icon: 'dashboard', perm: 'view_dashboard' },
                { href: '/front-desk', label: t('nav.front_desk'), icon: 'frontdesk', perm: 'manage_operations' },
                { href: '/tape-chart', label: t('nav.tape_chart'), icon: 'tape', perm: 'manage_operations' },
                { href: '/calendar', label: t('nav.calendar'), icon: 'calendar', perm: 'manage_operations' },
                { href: '/reservations', label: t('nav.reservations'), icon: 'reservations', perm: 'manage_operations' },
                { href: '/guests', label: t('nav.guests'), icon: 'guests', perm: 'manage_guests' },
                { href: '/housekeeping', label: t('nav.housekeeping'), icon: 'housekeeping', perm: 'manage_housekeeping' },
                { href: '/maintenance', label: t('nav.maintenance'), icon: 'maintenance', perm: 'manage_housekeeping' },
            ],
        },
        {
            heading: t('nav.group_finance'),
            items: [
                { href: '/cash-audit', label: t('nav.cash_audit'), icon: 'cash', perm: ['manage_operations', 'manage_finance'] },
                { href: '/house-accounts', label: t('nav.house_accounts'), icon: 'cash', perm: ['manage_operations', 'manage_finance'] },
                { href: '/rates', label: t('nav.rates'), icon: 'rates', perm: 'manage_rates' },
                { href: '/items', label: t('nav.items'), icon: 'items', perm: 'manage_rates' },
                { href: '/promotions', label: t('nav.promotions'), icon: 'rates', perm: 'manage_rates' },
                { href: '/segments', label: t('nav.segments'), icon: 'analytics', perm: 'manage_rates' },
                { href: '/allotments', label: t('nav.allotments'), icon: 'calendar', perm: 'manage_rates' },
                { href: '/channels', label: t('nav.channels'), icon: 'channels', perm: 'manage_rates' },
                { href: '/reports/manager', label: t('nav.manager_report'), icon: 'analytics', perm: 'manage_finance' },
                { href: '/reports/finance', label: t('nav.finance_report'), icon: 'analytics', perm: 'manage_finance' },
                { href: '/reports/forecast', label: t('nav.forecast_report'), icon: 'analytics', perm: 'manage_finance' },
                { href: '/reports/sources', label: t('nav.source_report'), icon: 'analytics', perm: 'manage_finance' },
                { href: '/reports/analytics', label: t('nav.analytics'), icon: 'analytics', perm: 'manage_finance' },
            ],
        },
        {
            heading: t('nav.group_config'),
            items: [
                { href: '/settings', label: t('nav.settings'), icon: 'settings', perm: 'manage_settings' },
                { href: '/settings/activity', label: t('nav.activity'), icon: 'analytics', perm: 'manage_settings' },
                { href: '/settings/import/reservations', label: t('nav.import_reservations'), icon: 'settings', perm: 'manage_settings' },
                ...(user?.is_platform_admin
                    ? [{ href: '/admin', label: t('nav.admin'), icon: 'admin', perm: null }]
                    : []),
            ],
        },
    ];

    const navGroups = rawGroups
        .map((g) => ({ ...g, items: g.items.filter((i) => can(i.perm)) }))
        .filter((g) => g.items.length > 0);

    const roleLabel = user?.is_platform_admin
        ? 'Platform Admin'
        : (user?.roles && user.roles.length > 0 ? user.roles[0].replace(/_/g, ' ') : 'Property Owner');

    const initials = (user?.name || 'KS')
        .split(' ')
        .map((w) => w[0])
        .join('')
        .slice(0, 2)
        .toUpperCase();

    return (
        <div className="min-h-screen flex bg-canvas text-zinc-900">
            <Head title={title ? `${title} · Kala Solutions` : 'Kala Solutions PMS'} />
            {mobileNavOpen && <div className="fixed inset-0 z-30 bg-zinc-950/50 lg:hidden" onClick={() => setMobileNavOpen(false)} />}<aside className={`fixed inset-y-0 left-0 z-40 w-60 bg-sidebar text-zinc-300 flex flex-col shrink-0 transform transition-transform duration-200 lg:static lg:translate-x-0 ${mobileNavOpen ? 'translate-x-0' : '-translate-x-full'}`}>
                <div className="h-14 px-4 flex items-center justify-between gap-2 border-b border-white/[0.08]">
                    <div className="flex items-center gap-2.5 min-w-0">
                        {activeProperty?.logo_url ? (
                            // The hotel's own logo sits on cream so a dark logo stays readable on the navy sidebar.
                            <span className="h-9 max-w-[7.5rem] shrink-0 rounded-md bg-cream px-1.5 py-1 flex items-center">
                                <img src={activeProperty.logo_url} alt={activeProperty.name} className="max-h-7 w-auto object-contain" />
                            </span>
                        ) : (
                            <BrandMark size="sm" />
                        )}
                        <div className="min-w-0">
                            <div className="text-[13px] font-medium tracking-tight text-white leading-tight truncate">
                                {activeProperty?.logo_url ? activeProperty.name : t('app.name')}
                            </div>
                            <div className="text-[11px] text-sky-300 leading-tight truncate">
                                {activeProperty?.logo_url ? t('app.name') : t('app.subtitle')}
                            </div>
                        </div>
                    </div>
                    <CloseButton onClick={() => setMobileNavOpen(false)} className="lg:hidden text-zinc-400 hover:text-white hover:bg-white/10" />
                </div>

                <nav className="flex-1 overflow-y-auto px-3 py-4 space-y-5">
                    {navGroups.map((group) => (
                        <div key={group.heading}>
                            <div className="px-2.5 mb-1.5 text-[10px] font-medium uppercase tracking-widest text-sky-300/80">
                                {group.heading}
                            </div>
                            <div className="space-y-0.5">
                                {group.items.map((item) => {
                                    const matches = (href) => url === href || url.startsWith(href + '/') || url.startsWith(href + '?');
                                    // A more specific item (e.g. /settings/activity) wins over its parent (/settings).
                                    const isActive = matches(item.href)
                                        && !group.items.some((other) => other.href !== item.href && other.href.startsWith(item.href + '/') && matches(other.href));
                                    return (
                                        <Link
                                            key={item.href}
                                            href={item.href}
                                            aria-current={isActive ? 'page' : undefined}
                                            className={`flex items-center gap-2.5 px-2.5 py-1.5 rounded-md border-l-2 text-[13px] transition-colors ${
                                                isActive
                                                    ? 'border-terracotta-400 bg-white/10 text-white font-medium'
                                                    : 'border-transparent text-zinc-300 hover:bg-white/[0.06] hover:text-white'
                                            }`}
                                        >
                                            <NavIcon name={item.icon} />
                                            <span className="truncate">{item.label}</span>
                                        </Link>
                                    );
                                })}
                            </div>
                        </div>
                    ))}
                </nav>

                <div className="p-3 border-t border-white/[0.08]">
                    <div className="flex items-center gap-2.5 px-2 py-1.5">
                        <div className="w-7 h-7 rounded-full bg-white/10 border border-white/15 text-[11px] font-medium text-white flex items-center justify-center shrink-0">
                            {initials}
                        </div>
                        <div className="min-w-0 flex-1">
                            <div className="text-xs font-medium text-zinc-100 truncate">{user?.name}</div>
                            <div className="text-[10px] uppercase tracking-wider text-terracotta-300 font-medium truncate">
                                {roleLabel}
                            </div>
                        </div>
                    </div>
                    <Link
                        href="/account/security"
                        className="mt-2 block w-full text-left px-2.5 py-1.5 rounded-md text-xs text-zinc-300 hover:bg-white/[0.06] hover:text-white transition-colors"
                    >
                        {t('nav.account_security')}
                    </Link>
                    <button
                        type="button"
                        onClick={() => router.post('/logout')}
                        className="w-full text-left px-2.5 py-1.5 rounded-md text-xs text-zinc-300 hover:bg-white/[0.06] hover:text-white transition-colors"
                    >
                        {t('nav.logout')}
                    </button>
                </div>
            </aside>

            <div className="flex-1 flex flex-col min-w-0">
                {impersonation?.active && (
                    <div className="bg-zinc-900 text-amber-200 px-6 py-2 text-xs flex items-center justify-between border-b border-zinc-800">
                        <span>
                            <strong>{t('layout.super_admin')}</strong> {t('layout.viewing_as')} <strong className="text-white">{impersonation.tenant_name}</strong>
                            <span className="ml-2 px-1.5 py-0.5 rounded bg-amber-400/15 text-amber-200 font-semibold uppercase tracking-wide">{t('layout.read_only')}</span>
                        </span>
                        <button
                            type="button"
                            onClick={() => router.post('/admin/stop-impersonating')}
                            className="px-2.5 py-1 rounded bg-white text-zinc-900 font-semibold hover:bg-zinc-100"
                        >
                            {t('layout.exit_impersonation')}
                        </button>
                    </div>
                )}

                <header className="h-14 bg-white/90 backdrop-blur border-b border-line px-6 flex items-center justify-between gap-4 sticky top-0 z-20">
                    <div className="flex items-center gap-3 min-w-0">
                        <button type="button" onClick={() => setMobileNavOpen(true)} aria-label={t('layout.open_menu')} className="lg:hidden inline-flex items-center justify-center w-8 h-8 rounded-md border border-line-strong text-zinc-700 hover:bg-zinc-50"><svg className="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M4 6h16M4 12h16M4 18h16" /></svg></button>
                        <h1 className="text-[15px] font-medium tracking-tight text-zinc-900 truncate">{title}</h1>
                    </div>
                    <div className="flex items-center gap-3 shrink-0">
                        {activeProperty && (
                            <div className="hidden sm:flex items-center gap-2 text-xs">
                                {properties.length > 1 ? (
                                    <select
                                        aria-label={t('layout.switch_property')}
                                        value={activeProperty.id}
                                        onChange={(e) => router.post('/properties/switch', { property_id: Number(e.target.value) }, { preserveScroll: true })}
                                        className="rounded-md border border-line-strong bg-surface-muted px-2.5 py-1 text-xs font-medium text-zinc-800 focus:outline-none focus:border-zinc-900"
                                    >
                                        {properties.map((p) => (
                                            <option key={p.id} value={p.id}>
                                                {p.name} ({p.code})
                                            </option>
                                        ))}
                                    </select>
                                ) : (
                                    <>
                                        <span className="font-medium text-zinc-700">{activeProperty.name}</span>
                                        <span className="font-mono text-[11px] px-1.5 py-0.5 rounded bg-zinc-100 text-zinc-600 border border-zinc-200">
                                            {activeProperty.code}
                                        </span>
                                    </>
                                )}
                                <span className="text-zinc-300">|</span>
                                <span className="font-mono text-[11px] px-2 py-0.5 rounded bg-sky-50 text-sky-800 border border-sky-200 tabular-nums" title={t('layout.business_date')}>
                                    BD {activeProperty.current_business_date}
                                </span>
                            </div>
                        )}
                        <LanguageSwitcher />
                    </div>
                </header>

                <main className="p-6 flex-1 overflow-x-auto max-w-[1600px] w-full mx-auto">
                    <FlashBanner flash={bannerFlash} />
                    {children}
                </main>
            </div>
        </div>
    );
}
