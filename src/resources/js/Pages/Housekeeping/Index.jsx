import React, { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';

const STATUS_META = {
    inspected: { pill: 'bg-emerald-50 text-emerald-800 border-emerald-200', dot: 'bg-emerald-500', label: 'Inspected' },
    clean: { pill: 'bg-sky-50 text-sky-800 border-sky-200', dot: 'bg-sky-500', label: 'Clean' },
    dirty: { pill: 'bg-amber-50 text-amber-800 border-amber-200', dot: 'bg-amber-500', label: 'Dirty' },
    out_of_order: { pill: 'bg-rose-50 text-rose-700 border-rose-200', dot: 'bg-rose-500', label: 'Out of Order' },
};

export default function HousekeepingIndex({ rooms, tasks }) {
    const { t } = useI18n();
    const [filter, setFilter] = useState('all');

    const counts = useMemo(() => {
        const c = { all: rooms.length, dirty: 0, clean: 0, inspected: 0, out_of_order: 0 };
        rooms.forEach((r) => {
            if (c[r.housekeeping_status] !== undefined) c[r.housekeeping_status] += 1;
        });
        return c;
    }, [rooms]);

    const visibleRooms = useMemo(
        () => (filter === 'all' ? rooms : rooms.filter((r) => r.housekeeping_status === filter)),
        [rooms, filter]
    );

    return (
        <AppLayout title={t('housekeeping.title')}>
            <div className="space-y-5">
                {/* Filter Strip */}
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex flex-wrap items-center gap-1.5">
                        {[
                            ['all', t('housekeeping.all_rooms')],
                            ['dirty', 'Dirty'],
                            ['clean', 'Clean'],
                            ['inspected', 'Inspected'],
                            ['out_of_order', 'Out of Order'],
                        ].map(([key, label]) => (
                            <button
                                key={key}
                                type="button"
                                onClick={() => setFilter(key)}
                                className={`px-3 py-1.5 rounded-md text-xs font-medium transition-colors ${
                                    filter === key
                                        ? 'bg-zinc-900 text-white'
                                        : 'bg-white border border-[#E7E5E0] text-zinc-600 hover:bg-zinc-50'
                                }`}
                            >
                                {label}{' '}
                                <span className={`ml-1 font-mono text-[11px] tabular-nums ${filter === key ? 'text-zinc-300' : 'text-zinc-400'}`}>
                                    {counts[key]}
                                </span>
                            </button>
                        ))}
                    </div>
                </div>

                {/* Room Grid */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-3.5">
                    {visibleRooms.map((r) => {
                        const meta = STATUS_META[r.housekeeping_status] || STATUS_META.clean;
                        return (
                            <div key={r.id} className="bg-white rounded-lg border border-[#E7E5E0] p-4 flex flex-col justify-between gap-4">
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <div className="text-sm font-semibold font-mono text-zinc-900">
                                            Room {r.room_number}
                                        </div>
                                        <div className="text-xs text-zinc-500 mt-0.5">{r.room_type}</div>
                                    </div>
                                    <span className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md border text-[11px] font-medium ${meta.pill}`}>
                                        <span className={`w-1.5 h-1.5 rounded-full ${meta.dot}`} />
                                        {meta.label}
                                    </span>
                                </div>

                                <div className="grid grid-cols-3 gap-1.5">
                                    {['dirty', 'clean', 'inspected'].map((st) => {
                                        const isCurrent = r.housekeeping_status === st;
                                        return (
                                            <button
                                                key={st}
                                                type="button"
                                                onClick={() => router.post(`/housekeeping/rooms/${r.id}/status`, { status: st }, { preserveScroll: true })}
                                                className={`py-1.5 rounded-md text-[11px] font-medium capitalize transition-colors border ${
                                                    isCurrent
                                                        ? 'bg-zinc-900 text-white border-zinc-900'
                                                        : 'bg-[#FAFAF8] text-zinc-700 border-[#E7E5E0] hover:bg-zinc-100'
                                                }`}
                                            >
                                                {st}
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>
                        );
                    })}
                </div>

                {/* Task Ledger */}
                <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-hidden">
                    <div className="px-4 py-3 border-b border-[#ECEAE4] flex items-center justify-between">
                        <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">
                            {t('housekeeping.tasks')}
                        </h2>
                        <span className="font-mono text-[11px] text-zinc-400 tabular-nums">{tasks.length} tasks</span>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-xs text-left">
                            <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                <tr>
                                    <th className="px-4 py-2.5">Room</th>
                                    <th className="px-4 py-2.5">Business Date</th>
                                    <th className="px-4 py-2.5">Status</th>
                                    <th className="px-4 py-2.5">Notes</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[#F1EFEA]">
                                {tasks.length === 0 ? (
                                    <tr>
                                        <td colSpan="4" className="px-4 py-8 text-center text-zinc-400">
                                            No housekeeping tasks logged.
                                        </td>
                                    </tr>
                                ) : (
                                    tasks.map((task) => (
                                        <tr key={task.id} className="hover:bg-[#FAFAF8]">
                                            <td className="px-4 py-2.5 font-mono font-medium text-zinc-900">{task.room_number}</td>
                                            <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-600 tabular-nums">{task.business_date}</td>
                                            <td className="px-4 py-2.5">
                                                <span className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md border text-[11px] font-medium uppercase ${
                                                    task.status === 'completed'
                                                        ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                        : task.status === 'in_progress'
                                                            ? 'bg-sky-50 text-sky-800 border-sky-200'
                                                            : 'bg-amber-50 text-amber-800 border-amber-200'
                                                }`}>
                                                    {task.status.replace('_', ' ')}
                                                </span>
                                            </td>
                                            <td className="px-4 py-2.5 text-zinc-600">{task.notes || '-'}</td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
