import React, { useMemo } from 'react';
import { Link, usePage } from '@inertiajs/react';
import {
    ArrowRight, BedDouble, CalendarRange, CircleCheck, LogIn, LogOut, Plus, SprayCan, UserRoundX, Users, Wallet, Wrench,
} from 'lucide-react';
import AppLayout from '../../Layouts/AppLayout';
import Avatar from '../../Components/ui/Avatar';
import EmptyState from '../../Components/ui/EmptyState';
import ReservationStatus from '../../Components/ReservationStatus';
import ColumnChart from '../../Components/charts/ColumnChart';
import SegmentBar from '../../Components/charts/SegmentBar';
import { formatDate } from '../../lib/dates';
import { formatMoney, useI18n } from '../../i18n';

function useCan() {
    const { props } = usePage();
    const perms = Array.isArray(props.auth?.user?.permissions) ? props.auth.user.permissions : [];
    return (...wanted) => wanted.some((p) => perms.includes(p));
}

function Card({ title, action, children, className = '' }) {
    return (
        <section className={`bg-white rounded-card border border-line ${className}`}>
            {(title || action) && (
                <div className="px-5 pt-4 pb-2 flex items-center justify-between gap-3">
                    {title && <h2 className="text-sm font-semibold text-zinc-900">{title}</h2>}
                    {action}
                </div>
            )}
            <div className="px-5 pb-5">{children}</div>
        </section>
    );
}

function CardLink({ href, children }) {
    return (
        <Link href={href} className="inline-flex items-center gap-1 text-[13px] font-medium text-zinc-600 hover:text-zinc-950">
            {children} <ArrowRight aria-hidden="true" className="w-3.5 h-3.5" />
        </Link>
    );
}

function Stat({ icon: Icon, label, value, hint, href }) {
    const body = (
        <>
            <div className="flex items-center justify-between">
                <span className="text-[13px] font-medium text-zinc-600">{label}</span>
                <Icon aria-hidden="true" className="w-4 h-4 text-zinc-400" strokeWidth={1.75} />
            </div>
            <div className="mt-1 text-2xl font-semibold tracking-tight text-zinc-950 tabular-nums">{value}</div>
            <div className="text-[12px] text-zinc-500 min-h-[1.25rem]">{hint}</div>
        </>
    );

    return href ? (
        <Link href={href} className="block bg-white rounded-card border border-line px-4 py-3.5 hover:border-line-strong transition-colors">{body}</Link>
    ) : (
        <div className="bg-white rounded-card border border-line px-4 py-3.5">{body}</div>
    );
}

function MovementList({ items, empty, t }) {
    if (items.length === 0) return <EmptyState icon={CircleCheck} title={empty} />;

    return (
        <ul className="-mx-5 divide-y divide-line-soft">
            {items.map((item) => (
                <li key={item.id}>
                    <Link href={`/reservations/${item.id}`} className="px-5 py-2.5 flex items-center gap-3 hover:bg-surface-muted/60">
                        <Avatar name={item.guest_name} size="sm" />
                        <div className="min-w-0 flex-1">
                            <div className="text-[13px] font-medium text-zinc-900 truncate">{item.guest_name}</div>
                            <div className="text-[12px] text-zinc-500 tabular-nums">
                                {item.room_number ? `${t('dashboard_page.room')} ${item.room_number}` : t('reservations.unassigned')} · {item.code}
                            </div>
                        </div>
                        <ReservationStatus status={item.status} />
                    </Link>
                </li>
            ))}
        </ul>
    );
}

export default function DashboardIndex({ businessDate, kpis, tonight, outlook = [], attention, performance, currency_code: currency = 'IDR', housekeeping, arrivals, departures }) {
    const { t, locale } = useI18n();
    const can = useCan();
    const compact = useMemo(() => new Intl.NumberFormat(locale === 'en' ? 'en-GB' : 'id-ID', { notation: 'compact', maximumFractionDigits: 1 }), [locale]);
    const weekday = (d) => formatDate(d, locale, { weekday: 'short' }).replace('.', '');
    const dayMonth = (d) => formatDate(d, locale, { day: 'numeric', month: 'short' });

    const nights = outlook.map((n, i) => ({
        key: n.date,
        // Every column carries its weekday; tonight is told apart by its dark bar and the legend,
        // since a longer word does not fit a fortnight of narrow columns.
        label: weekday(n.date),
        sublabel: n.date.slice(8, 10),
        value: n.occupancy_pct,
        highlight: i === 0,
        detail: t('dashboard_v2.night_detail')
            .replace(':date', formatDate(n.date, locale, { weekday: 'long', day: 'numeric', month: 'short' }))
            .replace(':sold', n.sold_rooms).replace(':available', n.available_rooms)
            .replace(':pct', Math.round(n.occupancy_pct))
            .replace(':in', n.arrivals).replace(':out', n.departures),
    }));
    const avgOutlook = outlook.length ? Math.round(outlook.reduce((s, n) => s + n.occupancy_pct, 0) / outlook.length) : 0;

    const issues = [
        { key: 'unassigned', count: attention?.unassigned ?? 0, icon: BedDouble, href: '/tape-chart', perm: ['manage_operations'] },
        { key: 'overdue_departures', count: attention?.overdue_departures ?? 0, icon: UserRoundX, href: '/front-desk?tab=departures', perm: ['manage_operations'] },
        { key: 'dirty_rooms', count: attention?.dirty_rooms ?? 0, icon: SprayCan, href: '/housekeeping', perm: ['manage_housekeeping'] },
        { key: 'open_tickets', count: attention?.open_tickets ?? 0, icon: Wrench, href: '/maintenance', perm: ['manage_housekeeping'] },
    ].filter((i) => i.count > 0);

    const hkSegments = [
        { key: 'inspected', label: t('dashboard_page.inspected'), value: Number(housekeeping.inspected || 0), className: 'bg-emerald-500' },
        { key: 'clean', label: t('dashboard_page.clean'), value: Number(housekeeping.clean || 0), className: 'bg-sky-400' },
        { key: 'dirty', label: t('dashboard_page.dirty'), value: Number(housekeeping.dirty || 0), className: 'bg-amber-400' },
        { key: 'out_of_order', label: t('dashboard_page.out_of_order'), value: Number(housekeeping.out_of_order || 0), className: 'bg-rose-500' },
    ];

    const trend = (performance?.trend ?? []).map((d, i, all) => {
        const total = d.room_net_minor + d.addon_net_minor;
        return {
            key: d.date,
            label: weekday(d.date),
            sublabel: d.date.slice(8, 10),
            value: Math.max(0, total),
            highlight: i === all.length - 1,
            detail: t('dashboard_v2.revenue_detail')
                .replace(':date', formatDate(d.date, locale, { weekday: 'long', day: 'numeric', month: 'short' }))
                .replace(':total', formatMoney(total, currency))
                .replace(':rooms', formatMoney(d.room_net_minor, currency)),
        };
    });

    const btn = 'inline-flex items-center gap-1.5 rounded-lg px-3 py-2 text-[13px] font-medium transition-colors';

    return (
        <AppLayout title={t('dashboard.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="text-[13px] text-zinc-500">
                        {t('dashboard_v2.subtitle').replace(':date', formatDate(businessDate, locale, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }))}
                    </p>
                    <div className="flex flex-wrap items-center gap-2">
                        {can('manage_operations') && (
                            <>
                                <Link href="/reservations?new=1" className={`${btn} bg-zinc-900 text-white hover:bg-zinc-800`}>
                                    <Plus aria-hidden="true" className="w-4 h-4" /> {t('dashboard.new_reservation')}
                                </Link>
                                <Link href="/tape-chart" className={`${btn} border border-line-strong bg-white text-zinc-800 hover:bg-surface-hover`}>
                                    <CalendarRange aria-hidden="true" className="w-4 h-4" /> {t('dashboard.open_tape_chart')}
                                </Link>
                            </>
                        )}
                        {can('manage_operations', 'manage_finance') && (
                            <Link href="/cash-audit" className={`${btn} border border-line-strong bg-white text-zinc-800 hover:bg-surface-hover`}>
                                <Wallet aria-hidden="true" className="w-4 h-4" /> {t('dashboard.cash_audit')}
                            </Link>
                        )}
                    </div>
                </div>

                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                    <Stat
                        icon={BedDouble}
                        label={t('dashboard_v2.occupancy_tonight')}
                        value={`${Math.round(tonight?.occupancy_pct ?? kpis.occupancy_rate)}%`}
                        hint={t('dashboard_v2.sold_of').replace(':sold', tonight?.sold_rooms ?? 0).replace(':available', tonight?.available_rooms ?? kpis.total_rooms).replace(':left', tonight?.left_to_sell ?? 0)}
                    />
                    <Stat
                        icon={LogIn}
                        label={t('dashboard.arrivals_today')}
                        value={kpis.arrivals_today}
                        hint={t('dashboard_v2.arrivals_hint')}
                        href={can('manage_operations') ? '/front-desk' : undefined}
                    />
                    <Stat
                        icon={LogOut}
                        label={t('dashboard.departures_today')}
                        value={kpis.departures_today}
                        hint={attention?.overdue_departures > 0 ? t('front_desk.overdue_count').replace(':count', attention.overdue_departures) : t('dashboard.expected_checkouts')}
                        href={can('manage_operations') ? '/front-desk?tab=departures' : undefined}
                    />
                    <Stat
                        icon={Users}
                        label={t('dashboard.in_house')}
                        value={kpis.in_house}
                        hint={t('dashboard.checked_in_guests')}
                        href={can('manage_operations') ? '/front-desk?tab=in_house' : undefined}
                    />
                </div>

                <div className="grid grid-cols-1 xl:grid-cols-3 gap-5">
                    <Card
                        className="xl:col-span-2"
                        title={t('dashboard_v2.outlook_title')}
                        action={(
                            <span className="flex items-center gap-3 text-[12px] text-zinc-500">
                                <span className="inline-flex items-center gap-1.5">
                                    <span aria-hidden="true" className="w-2.5 h-2.5 rounded-sm bg-zinc-800" />
                                    {t('dashboard_v2.tonight_legend')}
                                </span>
                                <span>{t('dashboard_v2.outlook_avg').replace(':pct', avgOutlook)}</span>
                            </span>
                        )}
                    >
                        {nights.length > 0 ? (
                            <ColumnChart
                                items={nights}
                                max={100}
                                formatAxis={(v) => `${Math.round(v)}%`}
                                summary={t('dashboard_v2.outlook_summary').replace(':pct', avgOutlook)}
                            />
                        ) : (
                            <EmptyState icon={CalendarRange} title={t('dashboard_v2.no_outlook')} />
                        )}
                    </Card>

                    <Card title={t('dashboard_v2.attention_title')}>
                        {issues.length === 0 ? (
                            <EmptyState icon={CircleCheck} title={t('dashboard_v2.all_clear')} hint={t('dashboard_v2.all_clear_hint')} />
                        ) : (
                            <ul className="-mx-2 space-y-1">
                                {issues.map((issue) => {
                                    const Icon = issue.icon;
                                    const inner = (
                                        <>
                                            <span className="w-8 h-8 rounded-lg bg-amber-50 text-amber-700 flex items-center justify-center shrink-0">
                                                <Icon aria-hidden="true" className="w-4 h-4" strokeWidth={1.75} />
                                            </span>
                                            <span className="flex-1 text-[13px] text-zinc-700">{t(`dashboard_v2.attention.${issue.key}`)}</span>
                                            <span className="text-sm font-semibold text-zinc-950 tabular-nums">{issue.count}</span>
                                        </>
                                    );
                                    return (
                                        <li key={issue.key}>
                                            {can(...issue.perm) ? (
                                                <Link href={issue.href} className="flex items-center gap-3 rounded-lg px-2 py-2 hover:bg-surface-hover">{inner}</Link>
                                            ) : (
                                                <div className="flex items-center gap-3 px-2 py-2">{inner}</div>
                                            )}
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </Card>
                </div>

                {performance && (
                    <div className="grid grid-cols-1 xl:grid-cols-3 gap-5">
                        <Card
                            title={t('dashboard_v2.performance_title')}
                            action={can('manage_finance') && <CardLink href="/reports/manager">{t('dashboard_v2.full_report')}</CardLink>}
                        >
                            <dl className="grid grid-cols-2 gap-x-4 gap-y-4">
                                {[
                                    ['room_net_minor', t('dashboard_v2.room_revenue'), (v) => formatMoney(v, currency)],
                                    ['occupancy_pct', t('dashboard.occupancy'), (v) => `${Math.round(v)}%`],
                                    ['adr_minor', 'ADR', (v) => formatMoney(v, currency)],
                                    ['revpar_minor', 'RevPAR', (v) => formatMoney(v, currency)],
                                ].map(([key, label, fmt]) => (
                                    <div key={key}>
                                        <dt className="text-[12px] text-zinc-500">{label}</dt>
                                        <dd className="mt-0.5 text-base font-semibold text-zinc-950 tabular-nums">{fmt(performance.last_day[key])}</dd>
                                        <dd className="text-[12px] text-zinc-500 tabular-nums">{t('dashboard_v2.mtd')}: {fmt(performance.mtd[key])}</dd>
                                    </div>
                                ))}
                            </dl>
                            <p className="mt-4 text-[12px] text-zinc-500">{t('dashboard_v2.performance_note').replace(':date', formatDate(performance.date, locale))}</p>
                        </Card>
                        <Card className="xl:col-span-2" title={t('dashboard_v2.trend_title')}>
                            {trend.some((d) => d.value > 0) ? (
                                <ColumnChart
                                    items={trend}
                                    tone="terracotta"
                                    formatAxis={(v) => compact.format(v)}
                                    summary={t('dashboard_v2.trend_summary').replace(':total', formatMoney(trend.reduce((s, d) => s + d.value, 0), currency))}
                                />
                            ) : (
                                <EmptyState icon={Wallet} title={t('dashboard_v2.no_revenue')} />
                            )}
                        </Card>
                    </div>
                )}

                <Card
                    title={t('dashboard.hk_readiness')}
                    action={can('manage_housekeeping') && <CardLink href="/housekeeping">{t('dashboard.open_board')}</CardLink>}
                >
                    <SegmentBar segments={hkSegments} label={t('dashboard.hk_readiness')} />
                </Card>

                <div className="grid grid-cols-1 lg:grid-cols-2 gap-5">
                    <Card
                        title={<>{t('dashboard.todays_arrivals')} <span className="ml-1 font-normal text-zinc-400 tabular-nums">{kpis.arrivals_today}</span></>}
                        action={can('manage_operations') && <CardLink href="/front-desk">{t('nav.front_desk')}</CardLink>}
                    >
                        <MovementList items={arrivals} empty={`${t('dashboard.no_arrivals')} ${dayMonth(businessDate)}.`} t={t} />
                    </Card>
                    <Card
                        title={<>{t('dashboard.todays_departures')} <span className="ml-1 font-normal text-zinc-400 tabular-nums">{kpis.departures_today}</span></>}
                        action={can('manage_operations') && <CardLink href="/front-desk?tab=departures">{t('nav.front_desk')}</CardLink>}
                    >
                        <MovementList items={departures} empty={`${t('dashboard.no_departures')} ${dayMonth(businessDate)}.`} t={t} />
                    </Card>
                </div>
            </div>
        </AppLayout>
    );
}
