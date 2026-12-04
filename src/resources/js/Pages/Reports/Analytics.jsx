import React, { useState } from 'react';
import { router } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';

export default function Analytics({ report }) {
    const { t } = useI18n();
    const [startDate, setStartDate] = useState(report.start_date);
    const [endDate, setEndDate] = useState(report.end_date);
    const { summary, daily, currency_code } = report;

    const fmt = (val) => `${currency_code} ${Number(val || 0).toLocaleString('id-ID')}`;

    const applyFilter = (e) => {
        e.preventDefault();
        router.get('/reports/analytics', { start_date: startDate, end_date: endDate }, { preserveState: true });
    };

    const exportUrl = `/reports/analytics/export?start_date=${encodeURIComponent(startDate)}&end_date=${encodeURIComponent(endDate)}`;

    return (
        <AppLayout title={t('analytics.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h2 className="text-sm font-semibold text-zinc-900">{report.property_name}</h2>
                        <p className="text-xs text-zinc-500 mt-0.5 font-mono tabular-nums">
                            {report.start_date} &rarr; {report.end_date}
                        </p>
                    </div>
                    <form onSubmit={applyFilter} className="flex flex-wrap items-center gap-2 text-xs">
                        <input type="date" value={startDate} onChange={(e) => setStartDate(e.target.value)} className="rounded-md border border-[#DCD9D0] bg-white px-2.5 py-1.5 font-mono text-xs text-zinc-800" />
                        <span className="text-zinc-400">&rarr;</span>
                        <input type="date" value={endDate} onChange={(e) => setEndDate(e.target.value)} className="rounded-md border border-[#DCD9D0] bg-white px-2.5 py-1.5 font-mono text-xs text-zinc-800" />
                        <button type="submit" className="rounded-md bg-zinc-900 px-3.5 py-1.5 font-medium text-white hover:bg-zinc-800">
                            Filter
                        </button>
                        <a href={exportUrl} className="rounded-md border border-[#DCD9D0] bg-white px-3.5 py-1.5 font-medium text-zinc-700 hover:bg-zinc-50">
                            Export CSV
                        </a>
                    </form>
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="rounded-lg border border-[#E7E5E0] bg-white px-4 py-3.5">
                        <div className="text-[11px] font-medium uppercase tracking-wider text-zinc-500">{t('analytics.occupancy_rate')}</div>
                        <div className="mt-1.5 text-2xl font-semibold tracking-tight text-zinc-900 tabular-nums">{summary.occupancy_pct}%</div>
                        <div className="mt-1 text-xs text-zinc-500 font-mono tabular-nums">{summary.occupied_room_nights} / {summary.available_room_nights} room nights</div>
                    </div>
                    <div className="rounded-lg border border-[#E7E5E0] bg-white px-4 py-3.5">
                        <div className="text-[11px] font-medium uppercase tracking-wider text-zinc-500">ADR</div>
                        <div className="mt-1.5 text-2xl font-semibold tracking-tight font-mono text-zinc-900 tabular-nums">{fmt(summary.adr_minor)}</div>
                        <div className="mt-1 text-xs text-zinc-500">Average Daily Rate</div>
                    </div>
                    <div className="rounded-lg border border-[#E7E5E0] bg-white px-4 py-3.5">
                        <div className="text-[11px] font-medium uppercase tracking-wider text-zinc-500">RevPAR</div>
                        <div className="mt-1.5 text-2xl font-semibold tracking-tight font-mono text-zinc-900 tabular-nums">{fmt(summary.revpar_minor)}</div>
                        <div className="mt-1 text-xs text-zinc-500">Revenue Per Available Room</div>
                    </div>
                    <div className="rounded-lg border border-[#E7E5E0] bg-white px-4 py-3.5">
                        <div className="text-[11px] font-medium uppercase tracking-wider text-zinc-500">{t('analytics.total_revenue')}</div>
                        <div className="mt-1.5 text-2xl font-semibold tracking-tight font-mono text-emerald-700 tabular-nums">{fmt(summary.total_revenue_minor)}</div>
                        <div className="mt-1 text-xs text-zinc-500">Room + Add-ons + Tax</div>
                    </div>
                </div>

                <div className="overflow-x-auto rounded-lg border border-[#E7E5E0] bg-white">
                    <div className="px-4 py-3 border-b border-[#ECEAE4] flex items-center justify-between">
                        <span className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('analytics.daily_breakdown')}</span>
                        <span className="font-mono text-[11px] text-zinc-400 tabular-nums">{daily.length} days</span>
                    </div>
                    <table className="w-full text-left text-xs">
                        <thead className="border-b border-[#ECEAE4] bg-[#FAFAF8] text-[11px] font-medium text-zinc-500">
                            <tr>
                                <th className="px-4 py-2.5">Date</th>
                                <th className="px-4 py-2.5 text-right">Occupied / Avail</th>
                                <th className="px-4 py-2.5 text-right">Occupancy</th>
                                <th className="px-4 py-2.5 text-right">Room Rev</th>
                                <th className="px-4 py-2.5 text-right">Add-ons</th>
                                <th className="px-4 py-2.5 text-right">ADR</th>
                                <th className="px-4 py-2.5 text-right">RevPAR</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-[#F1EFEA]">
                            {daily.map((row) => (
                                <tr key={row.date} className="hover:bg-[#FAFAF8]">
                                    <td className="px-4 py-2.5 font-mono text-[11px] font-medium text-zinc-800 tabular-nums">{row.date}</td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-600">{row.occupied_rooms} / {row.available_rooms}</td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-800">{row.occupancy_pct}%</td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-700">{fmt(row.room_revenue_minor)}</td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-700">{fmt(row.addon_revenue_minor)}</td>
                                    <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-700">{fmt(row.adr_minor)}</td>
                                    <td className="px-4 py-2.5 text-right font-mono font-semibold tabular-nums text-zinc-900">{fmt(row.revpar_minor)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}
