import React from 'react';
import { Link } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';

function KpiTile({ label, value, meta, tone = 'default' }) {
    const toneMap = {
        default: 'text-zinc-900',
        positive: 'text-emerald-700',
        warning: 'text-amber-700',
        danger: 'text-rose-700',
    };

    return (
        <div className="bg-white rounded-lg border border-[#E7E5E0] px-4 py-3.5">
            <div className="text-[11px] font-medium uppercase tracking-wider text-zinc-500">{label}</div>
            <div className={`mt-1.5 text-2xl font-semibold tracking-tight tabular-nums ${toneMap[tone] || toneMap.default}`}>
                {value}
            </div>
            {meta && <div className="mt-1 text-xs text-zinc-500 tabular-nums">{meta}</div>}
        </div>
    );
}

function StatusPill({ status }) {
    const s = String(status || '').toLowerCase();
    const styles = {
        checked_in: 'bg-emerald-50 text-emerald-800 border-emerald-200',
        confirmed: 'bg-sky-50 text-sky-800 border-sky-200',
        checked_out: 'bg-zinc-100 text-zinc-700 border-zinc-200',
        cancelled: 'bg-rose-50 text-rose-700 border-rose-200',
    };
    const dot = {
        checked_in: 'bg-emerald-500',
        confirmed: 'bg-sky-500',
        checked_out: 'bg-zinc-400',
        cancelled: 'bg-rose-500',
    };

    return (
        <span className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md border text-[11px] font-medium capitalize ${styles[s] || 'bg-zinc-100 text-zinc-700 border-zinc-200'}`}>
            <span className={`w-1.5 h-1.5 rounded-full ${dot[s] || 'bg-zinc-400'}`} />
            {s.replace('_', ' ')}
        </span>
    );
}

export default function DashboardIndex({ businessDate, kpis, housekeeping, arrivals, departures }) {
    const { t } = useI18n();
    const totalHk =
        Number(housekeeping.inspected || 0) +
        Number(housekeeping.clean || 0) +
        Number(housekeeping.dirty || 0) +
        Number(housekeeping.out_of_order || 0);

    const pct = (n) => (totalHk > 0 ? Math.round((Number(n || 0) / totalHk) * 100) : 0);

    return (
        <AppLayout title={t('dashboard.title')}>
            <div className="space-y-5">
                {/* Action strip */}
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <p className="text-xs text-zinc-500">
                            {t('dashboard.snapshot')}{' '}
                            <span className="font-mono font-medium text-zinc-800">{businessDate}</span>
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Link
                            href="/tape-chart"
                            className="px-3 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 transition-colors"
                        >
                            {t('dashboard.open_tape_chart')}
                        </Link>
                        <Link
                            href="/reservations"
                            className="px-3 py-1.5 rounded-md bg-white border border-[#DCD9D0] text-zinc-800 text-xs font-medium hover:bg-zinc-50 transition-colors"
                        >
                            {t('dashboard.new_reservation')}
                        </Link>
                        <Link
                            href="/cash-audit"
                            className="px-3 py-1.5 rounded-md bg-white border border-[#DCD9D0] text-zinc-800 text-xs font-medium hover:bg-zinc-50 transition-colors"
                        >
                            {t('dashboard.cash_audit')}
                        </Link>
                    </div>
                </div>

                {/* KPI Strip */}
                <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
                    <KpiTile
                        label={t('dashboard.occupancy')}
                        value={`${kpis.occupancy_rate}%`}
                        meta={`${kpis.in_house} of ${kpis.total_rooms} ${t('dashboard.active_rooms')}`}
                    />
                    <KpiTile
                        label={t('dashboard.in_house')}
                        value={kpis.in_house}
                        meta={t('dashboard.checked_in_guests')}
                        tone="positive"
                    />
                    <KpiTile
                        label={t('dashboard.arrivals_today')}
                        value={kpis.arrivals_today}
                        meta={businessDate}
                    />
                    <KpiTile
                        label={t('dashboard.departures_today')}
                        value={kpis.departures_today}
                        meta={t('dashboard.expected_checkouts')}
                        tone={kpis.departures_today > 0 ? 'warning' : 'default'}
                    />
                    <KpiTile
                        label={t('dashboard.out_of_order')}
                        value={kpis.ooo_rooms}
                        meta={t('dashboard.maintenance_hold')}
                        tone={kpis.ooo_rooms > 0 ? 'danger' : 'default'}
                    />
                </div>

                {/* {t('dashboard.hk_readiness')} Bar */}
                <div className="bg-white rounded-lg border border-[#E7E5E0] p-4">
                    <div className="flex items-center justify-between mb-3">
                        <div className="flex items-center gap-2">
                            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">
                                {t('dashboard.hk_readiness')}
                            </h2>
                            <span className="text-xs text-zinc-400 tabular-nums">({totalHk} {t('dashboard_page.rooms_close')})</span>
                        </div>
                        <Link href="/housekeeping" className="text-xs font-medium text-zinc-700 hover:text-zinc-950">
                            {t('dashboard.open_board')} &rarr;
                        </Link>
                    </div>

                    {totalHk > 0 && (
                        <div className="h-2 w-full rounded-full bg-zinc-100 overflow-hidden flex mb-3.5">
                            <div style={{ width: `${pct(housekeeping.inspected)}%` }} className="bg-emerald-600" />
                            <div style={{ width: `${pct(housekeeping.clean)}%` }} className="bg-sky-500" />
                            <div style={{ width: `${pct(housekeeping.dirty)}%` }} className="bg-amber-400" />
                            <div style={{ width: `${pct(housekeeping.out_of_order)}%` }} className="bg-rose-500" />
                        </div>
                    )}

                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
                        <div className="flex items-center justify-between px-3 py-2 rounded-md bg-[#FAFAF8] border border-[#ECEAE4]">
                            <span className="flex items-center gap-2 text-zinc-600">
                                <span className="w-2 h-2 rounded-full bg-emerald-600" /> {t('dashboard_page.inspected')}
                            </span>
                            <span className="font-mono font-semibold text-zinc-900 tabular-nums">{housekeeping.inspected}</span>
                        </div>
                        <div className="flex items-center justify-between px-3 py-2 rounded-md bg-[#FAFAF8] border border-[#ECEAE4]">
                            <span className="flex items-center gap-2 text-zinc-600">
                                <span className="w-2 h-2 rounded-full bg-sky-500" /> {t('dashboard_page.clean')}
                            </span>
                            <span className="font-mono font-semibold text-zinc-900 tabular-nums">{housekeeping.clean}</span>
                        </div>
                        <div className="flex items-center justify-between px-3 py-2 rounded-md bg-[#FAFAF8] border border-[#ECEAE4]">
                            <span className="flex items-center gap-2 text-zinc-600">
                                <span className="w-2 h-2 rounded-full bg-amber-400" /> {t('dashboard_page.dirty')}
                            </span>
                            <span className="font-mono font-semibold text-zinc-900 tabular-nums">{housekeeping.dirty}</span>
                        </div>
                        <div className="flex items-center justify-between px-3 py-2 rounded-md bg-[#FAFAF8] border border-[#ECEAE4]">
                            <span className="flex items-center gap-2 text-zinc-600">
                                <span className="w-2 h-2 rounded-full bg-rose-500" /> {t('dashboard_page.out_of_order')}
                            </span>
                            <span className="font-mono font-semibold text-zinc-900 tabular-nums">{housekeeping.out_of_order}</span>
                        </div>
                    </div>
                </div>

                {/* Arrivals & Departures */}
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-hidden">
                        <div className="px-4 py-3 border-b border-[#ECEAE4] flex items-center justify-between">
                            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('dashboard.todays_arrivals')}</h2>
                            <span className="font-mono text-[11px] text-zinc-500 tabular-nums">{arrivals.length} {t('dashboard_page.guests')}</span>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                    <tr>
                                        <th className="px-4 py-2">{t('dashboard_page.code')}</th>
                                        <th className="px-4 py-2">{t('dashboard_page.guest')}</th>
                                        <th className="px-4 py-2">{t('dashboard_page.room')}</th>
                                        <th className="px-4 py-2 text-right">{t('dashboard_page.status')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#F1EFEA]">
                                    {arrivals.length === 0 ? (
                                        <tr>
                                            <td colSpan="4" className="px-4 py-8 text-center text-zinc-400">
                                                {t('dashboard.no_arrivals')} {businessDate}.
                                            </td>
                                        </tr>
                                    ) : (
                                        arrivals.map((item) => (
                                            <tr key={item.id} className="hover:bg-[#FAFAF8]">
                                                <td className="px-4 py-2.5 font-mono text-[11px] font-medium text-zinc-700">{item.code}</td>
                                                <td className="px-4 py-2.5 font-medium text-zinc-900">{item.guest_name}</td>
                                                <td className="px-4 py-2.5 font-mono text-zinc-600">{item.room_number}</td>
                                                <td className="px-4 py-2.5 text-right"><StatusPill status={item.status} /></td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-hidden">
                        <div className="px-4 py-3 border-b border-[#ECEAE4] flex items-center justify-between">
                            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('dashboard.todays_departures')}</h2>
                            <span className="font-mono text-[11px] text-zinc-500 tabular-nums">{departures.length} {t('dashboard_page.guests')}</span>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                    <tr>
                                        <th className="px-4 py-2">{t('dashboard_page.code')}</th>
                                        <th className="px-4 py-2">{t('dashboard_page.guest')}</th>
                                        <th className="px-4 py-2">{t('dashboard_page.room')}</th>
                                        <th className="px-4 py-2 text-right">{t('dashboard_page.status')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#F1EFEA]">
                                    {departures.length === 0 ? (
                                        <tr>
                                            <td colSpan="4" className="px-4 py-8 text-center text-zinc-400">
                                                {t('dashboard.no_departures')} {businessDate}.
                                            </td>
                                        </tr>
                                    ) : (
                                        departures.map((item) => (
                                            <tr key={item.id} className="hover:bg-[#FAFAF8]">
                                                <td className="px-4 py-2.5 font-mono text-[11px] font-medium text-zinc-700">{item.code}</td>
                                                <td className="px-4 py-2.5 font-medium text-zinc-900">{item.guest_name}</td>
                                                <td className="px-4 py-2.5 font-mono text-zinc-600">{item.room_number}</td>
                                                <td className="px-4 py-2.5 text-right"><StatusPill status={item.status} /></td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
