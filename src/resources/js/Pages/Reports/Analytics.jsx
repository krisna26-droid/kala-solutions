import React, { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, useI18n } from '../../i18n';

const card = 'rounded-lg border border-line bg-white px-4 py-3.5';
const label = 'text-[11px] font-medium uppercase tracking-wider text-zinc-500';
const num = 'px-4 py-2.5 text-right font-mono tabular-nums';

export default function Analytics({ report, business_date: businessDate }) {
    const { t } = useI18n();
    const { errors = {} } = usePage().props;
    const [startDate, setStartDate] = useState(report.start_date);
    const [endDate, setEndDate] = useState(report.end_date);
    const { summary, daily, currency_code: currency } = report;
    const money = (value) => formatMoney(value || 0, currency);

    const applyFilter = (e) => {
        e.preventDefault();
        router.get('/reports/analytics', { start_date: startDate, end_date: endDate }, { preserveScroll: true });
    };

    const exportUrl = `/reports/analytics/export?${new URLSearchParams({ start_date: report.start_date, end_date: report.end_date })}`;

    return (
        <AppLayout title={t('analytics.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h2 className="text-sm font-semibold text-zinc-900">{report.property_name}</h2>
                        <p className="text-xs text-zinc-500 mt-0.5">
                            {t('analytics.subtitle').replace(':from', report.start_date).replace(':to', report.end_date)}
                        </p>
                    </div>
                    <form onSubmit={applyFilter} className="flex flex-wrap items-center gap-2 text-xs">
                        <label className="flex items-center gap-1 text-zinc-600">
                            {t('analytics.from')}
                            <input type="date" value={startDate} max={endDate || businessDate} onChange={(e) => setStartDate(e.target.value)}
                                className="rounded-md border border-line-strong bg-white px-2.5 py-1.5 font-mono text-xs text-zinc-800" />
                        </label>
                        <label className="flex items-center gap-1 text-zinc-600">
                            {t('analytics.to')}
                            <input type="date" value={endDate} min={startDate} max={businessDate} onChange={(e) => setEndDate(e.target.value)}
                                className="rounded-md border border-line-strong bg-white px-2.5 py-1.5 font-mono text-xs text-zinc-800" />
                        </label>
                        <button type="submit" className="rounded-md bg-zinc-900 px-3.5 py-1.5 font-medium text-white hover:bg-zinc-800">
                            {t('analytics.filter')}
                        </button>
                        <a href={exportUrl} className="rounded-md border border-line-strong bg-white px-3.5 py-1.5 font-medium text-zinc-700 hover:bg-zinc-50">
                            {t('analytics.export_csv')}
                        </a>
                    </form>
                </div>
                {(errors.start_date || errors.end_date) && (
                    <p className="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{t('analytics.invalid_range')}</p>
                )}

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div className={card}>
                        <div className={label}>{t('analytics.occupancy_rate')}</div>
                        <div className="mt-1.5 text-2xl font-semibold tracking-tight text-zinc-900 tabular-nums">{summary.occupancy_pct}%</div>
                        <div className="mt-1 text-xs text-zinc-500 tabular-nums">
                            {t('analytics.room_nights').replace(':occupied', summary.occupied_room_nights).replace(':available', summary.available_room_nights)}
                        </div>
                    </div>
                    <div className={card}>
                        <div className={label}>ADR</div>
                        <div className="mt-1.5 text-2xl font-semibold tracking-tight text-zinc-900 tabular-nums">{money(summary.adr_minor)}</div>
                        <div className="mt-1 text-xs text-zinc-500">{t('analytics.adr_hint')}</div>
                    </div>
                    <div className={card}>
                        <div className={label}>RevPAR</div>
                        <div className="mt-1.5 text-2xl font-semibold tracking-tight text-zinc-900 tabular-nums">{money(summary.revpar_minor)}</div>
                        <div className="mt-1 text-xs text-zinc-500">{t('analytics.revpar_hint')}</div>
                    </div>
                    <div className={card}>
                        <div className={label}>{t('analytics.total_revenue')}</div>
                        <div className="mt-1.5 text-2xl font-semibold tracking-tight text-emerald-700 tabular-nums">{money(summary.total_revenue_minor)}</div>
                        <div className="mt-1 text-xs text-zinc-500">{t('analytics.total_hint')}</div>
                    </div>
                </div>

                <div className="overflow-x-auto rounded-lg border border-line bg-white">
                    <div className="px-4 py-3 border-b border-line-soft flex items-center justify-between">
                        <span className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('analytics.daily_breakdown')}</span>
                        <span className="text-[11px] text-zinc-400 tabular-nums">{t('analytics.days').replace(':count', daily.length)}</span>
                    </div>
                    <table className="w-full text-left text-xs">
                        <thead className="border-b border-line-soft bg-surface-muted text-[11px] font-medium text-zinc-500">
                            <tr>
                                <th className="px-4 py-2.5">{t('analytics.col_date')}</th>
                                <th className="px-4 py-2.5 text-right">{t('analytics.col_rooms')}</th>
                                <th className="px-4 py-2.5 text-right">{t('analytics.col_occupancy')}</th>
                                <th className="px-4 py-2.5 text-right">{t('analytics.col_room_revenue')}</th>
                                <th className="px-4 py-2.5 text-right">{t('analytics.col_addons')}</th>
                                <th className="px-4 py-2.5 text-right">ADR</th>
                                <th className="px-4 py-2.5 text-right">RevPAR</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line-soft">
                            {daily.map((row) => (
                                <tr key={row.date} className="hover:bg-surface-muted">
                                    <td className="px-4 py-2.5 font-mono text-[11px] font-medium text-zinc-800 tabular-nums">{row.date}</td>
                                    <td className={`${num} text-zinc-600`}>{row.occupied_rooms} / {row.available_rooms}</td>
                                    <td className={`${num} text-zinc-800`}>{row.occupancy_pct}%</td>
                                    <td className={`${num} text-zinc-700`}>{money(row.room_revenue_minor)}</td>
                                    <td className={`${num} text-zinc-700`}>{money(row.addon_revenue_minor)}</td>
                                    <td className={`${num} text-zinc-700`}>{money(row.adr_minor)}</td>
                                    <td className={`${num} font-semibold text-zinc-900`}>{money(row.revpar_minor)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <p className="text-[11px] text-zinc-500">{t('analytics.notes')}</p>
            </div>
        </AppLayout>
    );
}
