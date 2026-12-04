import React from 'react';
import { Link } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';

function StatCard({ label, value, subtext, accent = 'text-slate-900' }) {
    return (
        <div className="bg-white rounded-xl border border-slate-200 p-4 shadow-sm">
            <div className="text-xs font-medium uppercase tracking-wide text-slate-500">{label}</div>
            <div className={`mt-1.5 text-2xl font-bold ${accent}`}>{value}</div>
            {subtext && <div className="mt-1 text-xs text-slate-500">{subtext}</div>}
        </div>
    );
}

export default function DashboardIndex({ businessDate, kpis, housekeeping, arrivals, departures }) {
    return (
        <AppLayout title="Dashboard">
            <div className="space-y-6">
                {/* Top KPI Grid */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
                    <StatCard
                        label="Occupancy"
                        value={`${kpis.occupancy_rate}%`}
                        subtext={`${kpis.in_house} / ${kpis.total_rooms} active rooms`}
                        accent="text-[#0f2942]"
                    />
                    <StatCard
                        label="In-House"
                        value={kpis.in_house}
                        subtext="Checked-in reservations"
                        accent="text-teal-700"
                    />
                    <StatCard
                        label="Arrivals Today"
                        value={kpis.arrivals_today}
                        subtext={businessDate}
                        accent="text-emerald-700"
                    />
                    <StatCard
                        label="Departures Today"
                        value={kpis.departures_today}
                        subtext={businessDate}
                        accent="text-amber-700"
                    />
                    <StatCard
                        label="Out of Order"
                        value={kpis.ooo_rooms}
                        subtext="Maintenance blocked"
                        accent={kpis.ooo_rooms > 0 ? 'text-rose-600' : 'text-slate-700'}
                    />
                </div>

                {/* Quick Actions + Housekeeping Summary */}
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                    <div className="bg-white rounded-xl border border-slate-200 p-5 shadow-sm lg:col-span-2">
                        <div className="flex items-center justify-between mb-3">
                            <h2 className="text-sm font-semibold text-slate-800">Housekeeping Status</h2>
                            <Link href="/housekeeping" className="text-xs font-medium text-teal-700 hover:underline">
                                Open Board ?
                            </Link>
                        </div>
                        <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                            <div className="rounded-lg bg-emerald-50 border border-emerald-200 p-3">
                                <div className="text-xs text-emerald-700 font-medium">Inspected</div>
                                <div className="text-xl font-bold text-emerald-900 mt-1">{housekeeping.inspected}</div>
                            </div>
                            <div className="rounded-lg bg-sky-50 border border-sky-200 p-3">
                                <div className="text-xs text-sky-700 font-medium">Clean</div>
                                <div className="text-xl font-bold text-sky-900 mt-1">{housekeeping.clean}</div>
                            </div>
                            <div className="rounded-lg bg-amber-50 border border-amber-200 p-3">
                                <div className="text-xs text-amber-700 font-medium">Dirty</div>
                                <div className="text-xl font-bold text-amber-900 mt-1">{housekeeping.dirty}</div>
                            </div>
                            <div className="rounded-lg bg-rose-50 border border-rose-200 p-3">
                                <div className="text-xs text-rose-700 font-medium">Out of Order</div>
                                <div className="text-xl font-bold text-rose-900 mt-1">{housekeeping.out_of_order}</div>
                            </div>
                        </div>
                    </div>

                    <div className="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">
                        <h2 className="text-sm font-semibold text-slate-800 mb-3">Quick Actions</h2>
                        <div className="space-y-2">
                            <Link
                                href="/tape-chart"
                                className="block w-full text-center px-3 py-2 rounded-lg bg-[#0f2942] text-white text-xs font-semibold hover:bg-slate-800"
                            >
                                Open Live Tape Chart
                            </Link>
                            <Link
                                href="/reservations"
                                className="block w-full text-center px-3 py-2 rounded-lg bg-teal-600 text-white text-xs font-semibold hover:bg-teal-700"
                            >
                                Manage Reservations
                            </Link>
                            <Link
                                href="/cash-audit"
                                className="block w-full text-center px-3 py-2 rounded-lg border border-slate-300 text-slate-700 text-xs font-semibold hover:bg-slate-50"
                            >
                                Cash Shift & Night Audit
                            </Link>
                        </div>
                    </div>
                </div>

                {/* Arrivals & Departures Tables */}
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                        <div className="px-5 py-3.5 border-b border-slate-200 flex items-center justify-between">
                            <h2 className="text-sm font-semibold text-slate-800">Today&apos;s Arrivals</h2>
                            <span className="text-xs text-slate-500">{arrivals.length} guest(s)</span>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-slate-50 text-slate-500 uppercase">
                                    <tr>
                                        <th className="px-4 py-2.5">Code</th>
                                        <th className="px-4 py-2.5">Guest</th>
                                        <th className="px-4 py-2.5">Room</th>
                                        <th className="px-4 py-2.5">Status</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {arrivals.length === 0 ? (
                                        <tr>
                                            <td colSpan="4" className="px-4 py-6 text-center text-slate-400">
                                                No arrivals scheduled for {businessDate}.
                                            </td>
                                        </tr>
                                    ) : (
                                        arrivals.map((item) => (
                                            <tr key={item.id} className="hover:bg-slate-50">
                                                <td className="px-4 py-2.5 font-mono font-semibold text-slate-700">{item.code}</td>
                                                <td className="px-4 py-2.5 text-slate-800">{item.guest_name}</td>
                                                <td className="px-4 py-2.5 text-slate-600">{item.room_number}</td>
                                                <td className="px-4 py-2.5">
                                                    <span className="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 font-medium capitalize">
                                                        {item.status.replace('_', ' ')}
                                                    </span>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                        <div className="px-5 py-3.5 border-b border-slate-200 flex items-center justify-between">
                            <h2 className="text-sm font-semibold text-slate-800">Today&apos;s Departures</h2>
                            <span className="text-xs text-slate-500">{departures.length} guest(s)</span>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-slate-50 text-slate-500 uppercase">
                                    <tr>
                                        <th className="px-4 py-2.5">Code</th>
                                        <th className="px-4 py-2.5">Guest</th>
                                        <th className="px-4 py-2.5">Room</th>
                                        <th className="px-4 py-2.5">Status</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {departures.length === 0 ? (
                                        <tr>
                                            <td colSpan="4" className="px-4 py-6 text-center text-slate-400">
                                                No departures scheduled for {businessDate}.
                                            </td>
                                        </tr>
                                    ) : (
                                        departures.map((item) => (
                                            <tr key={item.id} className="hover:bg-slate-50">
                                                <td className="px-4 py-2.5 font-mono font-semibold text-slate-700">{item.code}</td>
                                                <td className="px-4 py-2.5 text-slate-800">{item.guest_name}</td>
                                                <td className="px-4 py-2.5 text-slate-600">{item.room_number}</td>
                                                <td className="px-4 py-2.5">
                                                    <span className="px-2 py-0.5 rounded-full bg-amber-50 text-amber-700 font-medium capitalize">
                                                        {item.status.replace('_', ' ')}
                                                    </span>
                                                </td>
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