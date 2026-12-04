import React, { useState } from 'react';
import { router } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';

export default function Analytics({ report }) {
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
        <AppLayout title="Analytics & Revenue Report">
            <div className="space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h2 className="text-lg font-bold text-slate-900">{report.property_name}</h2>
                        <p className="text-sm text-slate-500">Periode: {report.start_date} s/d {report.end_date}</p>
                    </div>
                    <form onSubmit={applyFilter} className="flex flex-wrap items-center gap-2">
                        <input type="date" value={startDate} onChange={(e) => setStartDate(e.target.value)} className="rounded border border-slate-300 bg-white px-3 py-1.5 text-sm" />
                        <span className="text-slate-400">&rarr;</span>
                        <input type="date" value={endDate} onChange={(e) => setEndDate(e.target.value)} className="rounded border border-slate-300 bg-white px-3 py-1.5 text-sm" />
                        <button type="submit" className="rounded bg-slate-900 px-4 py-1.5 text-sm font-medium text-white hover:bg-slate-800">Filter</button>
                        <a href={exportUrl} className="rounded border border-slate-300 bg-white px-4 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-100">Export CSV</a>
                    </form>
                </div>

                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="rounded-lg border border-slate-200 bg-white p-4">
                        <div className="text-xs font-medium uppercase text-slate-500">Occupancy Rate</div>
                        <div className="mt-1 text-2xl font-bold text-slate-900">{summary.occupancy_pct}%</div>
                        <div className="text-xs text-slate-500">{summary.occupied_room_nights} / {summary.available_room_nights} room nights</div>
                    </div>
                    <div className="rounded-lg border border-slate-200 bg-white p-4">
                        <div className="text-xs font-medium uppercase text-slate-500">ADR</div>
                        <div className="mt-1 text-2xl font-bold text-slate-900">{fmt(summary.adr_minor)}</div>
                        <div className="text-xs text-slate-500">Average Daily Rate</div>
                    </div>
                    <div className="rounded-lg border border-slate-200 bg-white p-4">
                        <div className="text-xs font-medium uppercase text-slate-500">RevPAR</div>
                        <div className="mt-1 text-2xl font-bold text-slate-900">{fmt(summary.revpar_minor)}</div>
                        <div className="text-xs text-slate-500">Revenue Per Available Room</div>
                    </div>
                    <div className="rounded-lg border border-slate-200 bg-white p-4">
                        <div className="text-xs font-medium uppercase text-slate-500">Total Revenue</div>
                        <div className="mt-1 text-2xl font-bold text-emerald-700">{fmt(summary.total_revenue_minor)}</div>
                        <div className="text-xs text-slate-500">Room + Add-ons + Tax</div>
                    </div>
                </div>

                <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-500">
                            <tr>
                                <th className="px-4 py-3">Date</th>
                                <th className="px-4 py-3 text-right">Occupied / Avail</th>
                                <th className="px-4 py-3 text-right">Occupancy</th>
                                <th className="px-4 py-3 text-right">Room Rev</th>
                                <th className="px-4 py-3 text-right">Add-ons</th>
                                <th className="px-4 py-3 text-right">ADR</th>
                                <th className="px-4 py-3 text-right">RevPAR</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {daily.map((row) => (
                                <tr key={row.date} className="hover:bg-slate-50">
                                    <td className="px-4 py-2.5 font-medium">{row.date}</td>
                                    <td className="px-4 py-2.5 text-right">{row.occupied_rooms} / {row.available_rooms}</td>
                                    <td className="px-4 py-2.5 text-right">{row.occupancy_pct}%</td>
                                    <td className="px-4 py-2.5 text-right">{fmt(row.room_revenue_minor)}</td>
                                    <td className="px-4 py-2.5 text-right">{fmt(row.addon_revenue_minor)}</td>
                                    <td className="px-4 py-2.5 text-right">{fmt(row.adr_minor)}</td>
                                    <td className="px-4 py-2.5 text-right font-semibold">{fmt(row.revpar_minor)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}