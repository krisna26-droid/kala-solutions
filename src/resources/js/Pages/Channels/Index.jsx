import React, { useState } from 'react';
import { router } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';

export default function Index({ property, connections = [], logs = [] }) {
    const { t } = useI18n();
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
        <AppLayout title={t('channels.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h2 className="text-sm font-semibold text-zinc-900">{t('channels.connected')}</h2>
                        <p className="text-xs text-zinc-500 mt-0.5">
                            Availability, Rates, and Restrictions (ARI) distribution starting{' '}
                            <span className="font-mono font-medium text-zinc-800">{property.current_business_date}</span>.
                        </p>
                    </div>
                    <div className="flex items-center gap-2 text-xs">
                        <label className="text-zinc-500">Sync Horizon:</label>
                        <select
                            value={days}
                            onChange={(e) => setDays(Number(e.target.value))}
                            className="rounded-md border border-[#DCD9D0] bg-white px-2.5 py-1.5 text-xs font-medium text-zinc-800 focus:outline-none focus:border-zinc-900"
                        >
                            <option value={14}>14 Days</option>
                            <option value={30}>30 Days</option>
                            <option value={60}>60 Days</option>
                        </select>
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-3.5 md:grid-cols-2 lg:grid-cols-4">
                    {connections.length === 0 && (
                        <div className="col-span-full rounded-lg border border-dashed border-[#DCD9D0] bg-white p-8 text-center text-xs text-zinc-500">
                            No OTA channels connected for this property yet.
                        </div>
                    )}
                    {connections.map((c) => (
                        <div key={c.id} className="rounded-lg border border-[#E7E5E0] bg-white p-4 flex flex-col justify-between gap-4">
                            <div>
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <div className="text-sm font-semibold text-zinc-900">{c.name}</div>
                                        <div className="mt-0.5 font-mono text-[11px] uppercase text-zinc-400">{c.channel_code}</div>
                                    </div>
                                    <span className={`inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 text-[10px] font-medium uppercase ${
                                        c.is_active
                                            ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                            : 'bg-zinc-100 text-zinc-500 border-zinc-200'
                                    }`}>
                                        <span className={`w-1.5 h-1.5 rounded-full ${c.is_active ? 'bg-emerald-500' : 'bg-zinc-400'}`} />
                                        {c.is_active ? 'Active' : 'Paused'}
                                    </span>
                                </div>
                                <div className="mt-3 pt-3 border-t border-[#F1EFEA] space-y-1 text-xs">
                                    <div className="flex items-center justify-between text-zinc-600">
                                        <span>Mapped Units/Plans</span>
                                        <span className="font-mono font-semibold text-zinc-900 tabular-nums">{c.room_mappings_count}</span>
                                    </div>
                                    <div className="flex items-center justify-between text-zinc-500 text-[11px]">
                                        <span>Last Synced</span>
                                        <span className="font-mono tabular-nums">{c.last_synced_at || 'Never'}</span>
                                    </div>
                                </div>
                            </div>
                            <button
                                type="button"
                                disabled={!c.is_active || syncingId === c.id}
                                onClick={() => pushAri(c.id)}
                                className="w-full rounded-md bg-zinc-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-zinc-800 transition-colors disabled:opacity-50"
                            >
                                {syncingId === c.id ? 'Syncing ARI...' : `Push ${days}-Day ARI`}
                            </button>
                        </div>
                    ))}
                </div>

                <div className="rounded-lg border border-[#E7E5E0] bg-white overflow-hidden">
                    <div className="border-b border-[#ECEAE4] px-4 py-3 flex items-center justify-between">
                        <span className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('channels.logs')}</span>
                        <span className="font-mono text-[11px] text-zinc-400 tabular-nums">{logs.length} events</span>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead className="bg-[#FAFAF8] text-[11px] font-medium text-zinc-500 border-b border-[#ECEAE4]">
                                <tr>
                                    <th className="px-4 py-2.5">Processed At</th>
                                    <th className="px-4 py-2.5">Direction</th>
                                    <th className="px-4 py-2.5">Batch / Event ID</th>
                                    <th className="px-4 py-2.5 text-right">Status</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[#F1EFEA]">
                                {logs.length === 0 && (
                                    <tr>
                                        <td colSpan="4" className="px-4 py-8 text-center text-zinc-400">No synchronization logs recorded yet.</td>
                                    </tr>
                                )}
                                {logs.map((l) => {
                                    const isFailed = String(l.status || '').toLowerCase() === 'failed';
                                    return (
                                        <tr key={l.id} className="hover:bg-[#FAFAF8]">
                                            <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-600 tabular-nums">{l.processed_at || '-'}</td>
                                            <td className="px-4 py-2.5">
                                                <span className="px-2 py-0.5 rounded-md border border-[#E7E5E0] bg-[#FAFAF8] font-mono text-[10px] uppercase text-zinc-700">
                                                    {l.direction}
                                                </span>
                                            </td>
                                            <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-800">{l.external_event_id}</td>
                                            <td className="px-4 py-2.5 text-right">
                                                <span className={`inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 text-[10px] font-medium uppercase ${
                                                    isFailed
                                                        ? 'bg-rose-50 text-rose-700 border-rose-200'
                                                        : 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                }`}>
                                                    <span className={`w-1.5 h-1.5 rounded-full ${isFailed ? 'bg-rose-500' : 'bg-emerald-500'}`} />
                                                    {l.status}
                                                </span>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
