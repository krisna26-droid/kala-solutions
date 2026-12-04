import React, { useState } from 'react';
import { router } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';

export default function Index({ property, connections = [], logs = [] }) {
    const [days, setDays] = useState(14);
    const [syncingId, setSyncingId] = useState(null);

    const pushAri = (connectionId) => {
        setSyncingId(connectionId);
        router.post(`/channels/${connectionId}/push-ari`, { days }, {
            preserveScroll: true,
            onFinish: () => setSyncingId(null),
        });
    };

    return (
        <AppLayout title="Channel Manager (OTA ARI Sync)">
            <div className="space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h2 className="text-lg font-bold text-slate-900">Connected OTA Channels</h2>
                        <p className="text-sm text-slate-500">
                            Sinkronisasi Availability, Rates, dan Restrictions (ARI) mulai {property.current_business_date}.
                        </p>
                    </div>
                    <div className="flex items-center gap-2 text-sm">
                        <label className="text-slate-600">Horizon:</label>
                        <select
                            value={days}
                            onChange={(e) => setDays(Number(e.target.value))}
                            className="rounded border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                        >
                            <option value={14}>14 Days</option>
                            <option value={30}>30 Days</option>
                            <option value={60}>60 Days</option>
                        </select>
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                    {connections.length === 0 && (
                        <div className="col-span-full rounded-lg border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-500">
                            Belum ada koneksi OTA (Booking.com / Agoda / Expedia) untuk properti ini.
                        </div>
                    )}
                    {connections.map((c) => (
                        <div key={c.id} className="rounded-lg border border-slate-200 bg-white p-5 flex flex-col justify-between gap-4">
                            <div>
                                <div className="flex items-center justify-between">
                                    <span className="font-bold text-slate-900">{c.name}</span>
                                    <span className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${
                                        c.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500'
                                    }`}>
                                        {c.is_active ? 'ACTIVE' : 'INACTIVE'}
                                    </span>
                                </div>
                                <div className="mt-1 text-xs text-slate-500 uppercase">Code: {c.channel_code}</div>
                                <div className="mt-3 text-xs text-slate-600">
                                    Mapped Room/Rate Plans: <strong>{c.room_mappings_count}</strong>
                                </div>
                                <div className="mt-1 text-xs text-slate-500">
                                    Last Synced: {c.last_synced_at || 'Never'}
                                </div>
                            </div>
                            <button
                                type="button"
                                disabled={!c.is_active || syncingId === c.id}
                                onClick={() => pushAri(c.id)}
                                className="w-full rounded bg-slate-900 px-3 py-2 text-sm font-medium text-white hover:bg-slate-800 disabled:opacity-50"
                            >
                                {syncingId === c.id ? 'Syncing ARI...' : `Push ${days}-Day ARI`}
                            </button>
                        </div>
                    ))}
                </div>

                <div className="rounded-lg border border-slate-200 bg-white overflow-x-auto">
                    <div className="border-b border-slate-200 px-4 py-3 font-semibold text-sm text-slate-800">
                        Recent Sync Logs
                    </div>
                    <table className="w-full text-left text-sm">
                        <thead className="bg-slate-50 text-xs uppercase text-slate-500 border-b border-slate-200">
                            <tr>
                                <th className="px-4 py-2.5">Processed At</th>
                                <th className="px-4 py-2.5">Direction</th>
                                <th className="px-4 py-2.5">Batch / Event ID</th>
                                <th className="px-4 py-2.5">Status</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {logs.length === 0 && (
                                <tr>
                                    <td colSpan="4" className="px-4 py-6 text-center text-slate-400">Belum ada log sinkronisasi.</td>
                                </tr>
                            )}
                            {logs.map((l) => (
                                <tr key={l.id}>
                                    <td className="px-4 py-2 text-xs text-slate-600">{l.processed_at || '-'}</td>
                                    <td className="px-4 py-2 font-mono text-xs">{l.direction}</td>
                                    <td className="px-4 py-2 font-mono text-xs text-slate-700">{l.external_event_id}</td>
                                    <td className="px-4 py-2">
                                        <span className="rounded bg-emerald-50 px-2 py-0.5 text-xs font-semibold uppercase text-emerald-700">
                                            {l.status}
                                        </span>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}