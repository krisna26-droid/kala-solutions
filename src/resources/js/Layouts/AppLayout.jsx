import React, { useEffect, useMemo, useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Building2, CalendarCheck, CalendarDays, CalendarRange, ChartColumn, ChartLine, ChartPie, ChevronDown,
    ClipboardList, ConciergeBell, FileChartColumn, Globe, History, KeyRound, Landmark, LayoutGrid, LogOut,
    Menu, Package, Settings, ShieldCheck, SprayCan, Tag, TicketPercent, TrendingUp, Upload, Users, Wallet, Wrench,
} from 'lucide-react';
// Realtime is for staff screens only: guest pages never load this layout, so they open no socket.
import '../echo';
import { useI18n } from '../i18n';
import LanguageSwitcher from '../Components/LanguageSwitcher';
import FlashBanner from '../Components/FlashBanner';
import CloseButton from '../Components/CloseButton';
import BrandMark from '../Components/BrandMark';
import { PageSkeleton } from '../Components/Skeleton';

const COLLAPSED_KEY = 'kala.nav.collapsed';

function readCollapsed() {
    try {
        const value = JSON.parse(window.localStorage.getItem(COLLAPSED_KEY) ?? '[]');
        return Array.isArray(value) ? value : [];
    } catch {
        return [];
    }
}

function writeCollapsed(value) {
    try {
        window.localStorage.setItem(COLLAPSED_KEY, JSON.stringify(value));
    } catch {
        // Storage can be unavailable (private mode); the menu still works, it just forgets.
    }
}

/**
 * Tracks Inertia visits. A visit to another page shows a page skeleton; anything else (filters,
 * reloads, form posts) keeps what is on screen and shows only Inertia's thin bar at the top.
 * It waits a moment, so a fast response never flashes a placeholder.
 */
function useVisitState() {
    const [state, setState] = useState({ busy: false, page: false });

    useEffect(() => {
        let timer = null;
        const offStart = router.on('start', (event) => {
            const visit = event.detail.visit;
            if (visit.prefetch || visit.async) return;
            const toAnotherPage = visit.method === 'get'
                && (visit.only?.length ?? 0) === 0
                && visit.url.pathname !== window.location.pathname;
            window.clearTimeout(timer);
            timer = window.setTimeout(() => setState({ busy: true, page: toAnotherPage }), 160);
        });
        const offFinish = router.on('finish', () => {
            window.clearTimeout(timer);
            setState({ busy: false, page: false });
        });

        return () => {
            window.clearTimeout(timer);
            offStart();
            offFinish();
        };
    }, []);

    return state;
}

function formatBusinessDate(date, locale) {
    if (!date) return '';
    try {
        return new Intl.DateTimeFormat(locale === 'en' ? 'en-GB' : 'id-ID', {
            weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC',
        }).format(new Date(`${date}T00:00:00Z`));
    } catch {
        return date;
    }
}

export default function AppLayout({ title, children }) {
    const [mobileNavOpen, setMobileNavOpen] = useState(false);
    const [collapsed, setCollapsed] = useState(readCollapsed);
    const visit = useVisitState();

    useEffect(() => {
        if (!mobileNavOpen) return undefined;
        const onKey = (e) => { if (e.key === 'Escape') setMobileNavOpen(false); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [mobileNavOpen]);

    const { url, props } = usePage();
    const { t, locale } = useI18n();
    const { auth, activeProperty, properties = [], flash, impersonation, errors = {} } = props;
    // Status errors from actions like check-in or check-out come back as validation errors; show them like flash errors.
    const bannerFlash = errors.status && !flash?.error ? { ...flash, error: errors.status } : flash;
    const user = auth?.user;
    // Fail-closed: a missing or empty permission list shows only items without a permission.
    const perms = Array.isArray(user?.permissions) ? user.permissions : [];
    // A list means any one of the permissions is enough.
    const can = (perm) => !perm || (Array.isArray(perm) ? perm.some((p) => perms.includes(p)) : perms.includes(perm));

    const navGroups = useMemo(() => [
        {
            id: 'operations',
            heading: t('nav.group_operations'),
            items: [
                { href: '/dashboard', label: t('nav.dashboard'), icon: LayoutGrid, perm: 'view_dashboard' },
                { href: '/front-desk', label: t('nav.front_desk'), icon: ConciergeBell, perm: 'manage_operations' },
                { href: '/tape-chart', label: t('nav.tape_chart'), icon: CalendarRange, perm: 'manage_operations' },
                { href: '/calendar', label: t('nav.calendar'), icon: CalendarDays, perm: 'manage_operations' },
                { href: '/reservations', label: t('nav.reservations'), icon: ClipboardList, perm: 'manage_operations' },
                { href: '/guests', label: t('nav.guests'), icon: Users, perm: 'manage_guests' },
                { href: '/housekeeping', label: t('nav.housekeeping'), icon: SprayCan, perm: 'manage_housekeeping' },
                { href: '/maintenance', label: t('nav.maintenance'), icon: Wrench, perm: 'manage_housekeeping' },
            ],
        },
        {
            id: 'finance',
            heading: t('nav.group_finance'),
            items: [
                { href: '/cash-audit', label: t('nav.cash_audit'), icon: Wallet, perm: ['manage_operations', 'manage_finance'] },
                { href: '/house-accounts', label: t('nav.house_accounts'), icon: Building2, perm: ['manage_operations', 'manage_finance'] },
            ],
        },
        {
            id: 'sales',
            heading: t('nav.group_sales'),
            items: [
                { href: '/rates', label: t('nav.rates'), icon: Tag, perm: 'manage_rates' },
                { href: '/items', label: t('nav.items'), icon: Package, perm: 'manage_rates' },
                { href: '/promotions', label: t('nav.promotions'), icon: TicketPercent, perm: 'manage_rates' },
                { href: '/segments', label: t('nav.segments'), icon: ChartPie, perm: 'manage_rates' },
                { href: '/allotments', label: t('nav.allotments'), icon: CalendarCheck, perm: 'manage_rates' },
                { href: '/channels', label: t('nav.channels'), icon: Globe, perm: 'manage_rates' },
            ],
        },
        {
            id: 'reports',
            heading: t('nav.group_reports'),
            items: [
                { href: '/reports/manager', label: t('nav.manager_report'), icon: FileChartColumn, perm: 'manage_finance' },
                { href: '/reports/finance', label: t('nav.finance_report'), icon: Landmark, perm: 'manage_finance' },
                { href: '/reports/forecast', label: t('nav.forecast_report'), icon: TrendingUp, perm: 'manage_finance' },
                { href: '/reports/sources', label: t('nav.source_report'), icon: ChartColumn, perm: 'manage_finance' },
                { href: '/reports/analytics', label: t('nav.analytics'), icon: ChartLine, perm: 'manage_finance' },
            ],
        },
        {
            id: 'config',
            heading: t('nav.group_config'),
            items: [
                { href: '/settings', label: t('nav.settings'), icon: Settings, perm: 'manage_settings' },
                { href: '/settings/activity', label: t('nav.activity'), icon: History, perm: 'manage_settings' },
                { href: '/settings/import/reservations', label: t('nav.import_reservations'), icon: Upload, perm: 'manage_settings' },
                ...(user?.is_platform_admin ? [{ href: '/admin', label: t('nav.admin'), icon: ShieldCheck, perm: null }] : []),
            ],
        },
    ]
        .map((g) => ({ ...g, items: g.items.filter((i) => can(i.perm)) }))
        .filter((g) => g.items.length > 0), [t, perms.join('|'), user?.is_platform_admin]);

    const path = url.split('?')[0];
    const matches = (href) => path === href || path.startsWith(`${href}/`);
    // A more specific item (e.g. /settings/activity) wins over its parent (/settings).
    const isActive = (item, items) => matches(item.href)
        && !items.some((other) => other.href !== item.href && other.href.startsWith(`${item.href}/`) && matches(other.href));

    const toggleGroup = (id) => {
        const next = collapsed.includes(id) ? collapsed.filter((g) => g !== id) : [...collapsed, id];
        setCollapsed(next);
        writeCollapsed(next);
    };

    const roleKey = user?.roles?.[0];
    const roleLabel = user?.is_platform_admin
        ? t('nav.admin')
        : (roleKey ? (t(`settings_page.roles.${roleKey}`) === `settings_page.roles.${roleKey}` ? roleKey.replace(/_/g, ' ') : t(`settings_page.roles.${roleKey}`)) : '');

    const initials = (user?.name || 'KS').split(' ').map((w) => w[0]).join('').slice(0, 2).toUpperCase();

    return (
        <div className="min-h-screen flex bg-canvas text-zinc-900">
            <Head title={title ? `${title} · Kala Solutions` : 'Kala Solutions PMS'} />

            {mobileNavOpen && <div className="fixed inset-0 z-30 bg-zinc-950/40 lg:hidden" onClick={() => setMobileNavOpen(false)} />}
            <aside
                className={`fixed inset-y-0 left-0 z-40 w-64 bg-white border-r border-line flex flex-col shrink-0 transform transition-transform duration-200 lg:sticky lg:top-0 lg:h-screen lg:translate-x-0 ${mobileNavOpen ? 'translate-x-0' : '-translate-x-full'}`}
            >
                <div className="h-16 px-4 flex items-center justify-between gap-2">
                    <div className="flex items-center gap-2.5 min-w-0">
                        {activeProperty?.logo_url ? (
                            <img src={activeProperty.logo_url} alt="" className="h-9 max-w-[6.5rem] w-auto object-contain shrink-0" />
                        ) : (
                            <BrandMark size="md" />
                        )}
                        <div className="min-w-0">
                            <div className="text-sm font-semibold tracking-tight text-zinc-950 leading-tight truncate">
                                {activeProperty?.name ?? t('app.name')}
                            </div>
                            <div className="text-[12px] text-zinc-500 leading-tight truncate">{t('app.name')}</div>
                        </div>
                    </div>
                    <CloseButton onClick={() => setMobileNavOpen(false)} label={t('common.close')} className="lg:hidden" />
                </div>

                <nav aria-label={t('layout.main_menu')} className="flex-1 overflow-y-auto px-3 pb-4 pt-1 space-y-4">
                    {navGroups.map((group) => {
                        const hasActive = group.items.some((item) => isActive(item, group.items));
                        // A group with the current page always stays open.
                        const open = hasActive || !collapsed.includes(group.id);
                        const groupId = `nav-group-${group.id}`;
                        return (
                            <div key={group.id}>
                                <button
                                    type="button"
                                    onClick={() => toggleGroup(group.id)}
                                    aria-expanded={open}
                                    aria-controls={groupId}
                                    disabled={hasActive}
                                    className="w-full flex items-center justify-between px-2.5 py-1 text-[12px] font-medium text-zinc-500 hover:text-zinc-800 disabled:hover:text-zinc-500 disabled:cursor-default rounded-md"
                                >
                                    <span>{group.heading}</span>
                                    {!hasActive && <ChevronDown aria-hidden="true" className={`w-3.5 h-3.5 transition-transform ${open ? '' : '-rotate-90'}`} />}
                                </button>
                                {open && (
                                    <div id={groupId} className="mt-0.5 space-y-0.5">
                                        {group.items.map((item) => {
                                            const active = isActive(item, group.items);
                                            const Icon = item.icon;
                                            return (
                                                <Link
                                                    key={item.href}
                                                    href={item.href}
                                                    aria-current={active ? 'page' : undefined}
                                                    onClick={() => setMobileNavOpen(false)}
                                                    className={`group flex items-center gap-2.5 px-2.5 py-2 rounded-lg text-[13.5px] transition-colors ${
                                                        active
                                                            ? 'bg-cream text-zinc-950 font-medium'
                                                            : 'text-zinc-600 hover:bg-surface-hover hover:text-zinc-950'
                                                    }`}
                                                >
                                                    <Icon aria-hidden="true" strokeWidth={1.75} className={`w-[18px] h-[18px] shrink-0 ${active ? 'text-terracotta-500' : 'text-zinc-400 group-hover:text-zinc-600'}`} />
                                                    <span className="truncate">{item.label}</span>
                                                </Link>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </nav>

                <div className="p-3 border-t border-line-soft">
                    <div className="flex items-center gap-2.5 px-2 py-1.5">
                        <div className="w-8 h-8 rounded-full bg-sky-100 text-sky-900 text-[12px] font-semibold flex items-center justify-center shrink-0">
                            {initials}
                        </div>
                        <div className="min-w-0 flex-1">
                            <div className="text-[13px] font-medium text-zinc-900 truncate">{user?.name}</div>
                            <div className="text-[12px] text-zinc-500 truncate">{roleLabel}</div>
                        </div>
                    </div>
                    <div className="mt-1 grid grid-cols-2 gap-1">
                        <Link
                            href="/account/security"
                            className="flex items-center justify-center gap-1.5 px-2 py-1.5 rounded-lg text-[12px] text-zinc-600 hover:bg-surface-hover hover:text-zinc-950"
                        >
                            <KeyRound aria-hidden="true" className="w-3.5 h-3.5" /> {t('nav.account_security')}
                        </Link>
                        <button
                            type="button"
                            onClick={() => router.post('/logout')}
                            className="flex items-center justify-center gap-1.5 px-2 py-1.5 rounded-lg text-[12px] text-zinc-600 hover:bg-surface-hover hover:text-zinc-950"
                        >
                            <LogOut aria-hidden="true" className="w-3.5 h-3.5" /> {t('nav.logout')}
                        </button>
                    </div>
                </div>
            </aside>

            <div className="flex-1 flex flex-col min-w-0">
                {impersonation?.active && (
                    <div className="bg-zinc-950 text-amber-200 px-6 py-2 text-xs flex items-center justify-between gap-3">
                        <span>
                            <strong className="font-medium">{t('layout.super_admin')}</strong> {t('layout.viewing_as')} <strong className="font-medium text-white">{impersonation.tenant_name}</strong>
                            <span className="ml-2 px-1.5 py-0.5 rounded-full bg-amber-400/15 text-amber-200 text-[12px]">{t('layout.read_only')}</span>
                        </span>
                        <button
                            type="button"
                            onClick={() => router.post('/admin/stop-impersonating')}
                            className="px-3 py-1 rounded-lg bg-white text-zinc-950 font-medium hover:bg-zinc-100"
                        >
                            {t('layout.exit_impersonation')}
                        </button>
                    </div>
                )}

                <header className="h-16 bg-canvas/90 backdrop-blur-sm border-b border-line px-4 sm:px-8 flex items-center justify-between gap-4 sticky top-0 z-20">
                    <div className="flex items-center gap-3 min-w-0">
                        <button
                            type="button"
                            onClick={() => setMobileNavOpen(true)}
                            aria-label={t('layout.open_menu')}
                            className="lg:hidden inline-flex items-center justify-center w-9 h-9 rounded-lg border border-line-strong bg-white text-zinc-700 hover:bg-surface-hover"
                        >
                            <Menu aria-hidden="true" className="w-4 h-4" />
                        </button>
                        <h1 className="text-lg font-semibold tracking-tight text-zinc-950 truncate">{title}</h1>
                    </div>
                    <div className="flex items-center gap-2.5 shrink-0">
                        {activeProperty && (
                            <div className="hidden sm:flex items-center gap-2 text-xs">
                                {properties.length > 1 && (
                                    <select
                                        aria-label={t('layout.switch_property')}
                                        value={activeProperty.id}
                                        onChange={(e) => router.post('/properties/switch', { property_id: Number(e.target.value) }, { preserveScroll: true })}
                                        className="rounded-lg border border-line-strong bg-white px-2.5 py-1.5 text-xs font-medium text-zinc-800 focus:outline-none focus:border-zinc-900"
                                    >
                                        {properties.map((p) => (
                                            <option key={p.id} value={p.id}>{p.name} ({p.code})</option>
                                        ))}
                                    </select>
                                )}
                                <span
                                    className="inline-flex items-center gap-1.5 rounded-full border border-line bg-white px-3 py-1 text-[12px] text-zinc-700 tabular-nums"
                                    title={t('layout.business_date')}
                                >
                                    <span className="w-1.5 h-1.5 rounded-full bg-emerald-500" aria-hidden="true" />
                                    <span className="text-zinc-500">{t('layout.business_date')}</span>
                                    <span className="font-medium text-zinc-900">{formatBusinessDate(activeProperty.current_business_date, locale)}</span>
                                </span>
                            </div>
                        )}
                        <LanguageSwitcher />
                    </div>
                </header>

                <main aria-busy={visit.busy} className="px-4 py-6 sm:px-8 flex-1 overflow-x-auto max-w-[1600px] w-full mx-auto">
                    <FlashBanner flash={bannerFlash} />
                    {visit.page ? <PageSkeleton label={t('layout.loading')} /> : children}
                </main>
            </div>
        </div>
    );
}
