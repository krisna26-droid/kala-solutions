import React from 'react';
import { router } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { t } from '../../i18n';

export default function HousekeepingIndex({ rooms, tasks }) {
    const badge = (s) => {
        if (s === 'dirty') return 'bg-rose-100 text-rose-800';
        if (s === 'inspected') return 'bg-emerald-100 text-emerald-800';
        return 'bg-sky-100 text-sky-800';
    };

    return (
        <AppLayout title={t('housekeeping.title')}>
            <div className="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
                {rooms.map((r) => (
                    <div key={r.id} className="bg-white rounded-lg border border-slate-200 p-4">
                        <div className="flex items-center justify-between">
                            <div>
                                <div className="text-sm font-bold text-slate-900">Kamar {r.room_number}</div>
                                <div className="text-xs text-slate-500">{r.room_type}</div>
                            </div>
                            <span className={`px-2 py-0.5 rounded text-xs font-semibold uppercase ${badge(r.housekeeping_status)}`}>
                                {r.housekeeping_status}
                            </span>
                        </div>
                        <div className="mt-4 flex gap-2 text-xs">
                            {['dirty', 'clean', 'inspected'].map((st) => (
                                <button
                                    key={st}
                                    type="button"
                                    onClick={() => router.post(`/housekeeping/rooms/${r.id}/status`, { status: st })}
                                    className="px-2.5 py-1 rounded border border-slate-300 hover:bg-slate-100 font-medium capitalize"
                                >
                                    {st}
                                </button>
                            ))}
                        </div>
                    </div>
                ))}
            </div>

            <div className="bg-white rounded-lg border border-slate-200 p-4">
                <h2 className="text-xs font-bold uppercase text-slate-500 mb-3">{t('housekeeping.tasks')}</h2>
                <table className="w-full text-xs">
                    <thead><tr className="border-b"><th className="py-1.5 text-left">Kamar</th><th className="py-1.5 text-left">Tanggal</th><th className="py-1.5 text-left">Status</th><th className="py-1.5 text-left">Catatan</th></tr></thead>
                    <tbody>
                        {tasks.map((task) => (
                            <tr key={task.id} className="border-b border-slate-100">
                                <td className="py-2 font-semibold">{task.room_number}</td>
                                <td className="py-2">{task.business_date}</td>
                                <td className="py-2 uppercase font-semibold">{task.status}</td>
                                <td className="py-2 text-slate-600">{task.notes}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </AppLayout>
    );
}
