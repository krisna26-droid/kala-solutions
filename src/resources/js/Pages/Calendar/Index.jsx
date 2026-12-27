import React from 'react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';

const HK_DOT = {
    inspected: 'bg-emerald-500',
    clean: 'bg-sky-500',
    dirty: 'bg-amber-400',
    out_of_order: 'bg-rose-500',
    ooo: 'bg-rose-500',
};

export default function CalendarIndex({ days, rooms, nights }) {
    const { t } = useI18n();
    const nightMap = {};
    nights.forEach((n) => {
        nightMap[`${n.room_id}_${n.stay_date}`] = n;
    });

    const cellClass = (n) => {
        if (!n) return 'bg-white';
        if (n.block_type === 'ooo') return 'bg-rose-50 text-rose-800';
        if (n.status === 'checked_in') return 'bg-emerald-600 text-white';
        return 'bg-sky-50 text-sky-900';
    };

    return (
        <AppLayout title={t('calendar.title')}>
            <div className="space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="text-xs text-zinc-500">
                        {t('calendar_page.matrix_a')} <span className="font-mono font-medium text-zinc-800">{days.length}</span> {t('calendar_page.matrix_b')}{' '}
                        <span className="font-mono font-medium text-zinc-800">{rooms.length}</span> {t('calendar_page.matrix_c')}
                    </p>
                    <div className="flex flex-wrap items-center gap-3 text-[11px] text-zinc-600">
                        <span className="inline-flex items-center gap-1.5">
                            <span className="w-2.5 h-2.5 rounded-sm bg-emerald-600" /> {t('calendar_page.in_house')}
                        </span>
                        <span className="inline-flex items-center gap-1.5">
                            <span className="w-2.5 h-2.5 rounded-sm bg-sky-100 border border-sky-300" /> {t('calendar_page.confirmed')}
                        </span>
                        <span className="inline-flex items-center gap-1.5">
                            <span className="w-2.5 h-2.5 rounded-sm bg-rose-100 border border-rose-300" /> {t('calendar_page.out_of_order')}
                        </span>
                    </div>
                </div>

                <div className="bg-white rounded-lg border border-line overflow-x-auto">
                    <table className="w-full text-xs border-collapse">
                        <thead>
                            <tr className="bg-surface-muted border-b border-line-soft">
                                <th className="px-3.5 py-2.5 text-left text-[11px] font-medium text-zinc-500 min-w-[170px] sticky left-0 z-10 bg-surface-muted border-r border-line-soft">
                                    {t('calendar.room')}
                                </th>
                                {days.map((d) => (
                                    <th
                                        key={d}
                                        className="px-2 py-2.5 text-center font-mono text-[11px] font-medium text-zinc-600 min-w-[84px] border-l border-line-soft tabular-nums"
                                    >
                                        {d.slice(5)}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line-soft">
                            {rooms.map((room) => (
                                <tr key={room.id} className="hover:bg-surface-muted/60">
                                    <td className="px-3.5 py-2 sticky left-0 z-10 bg-white border-r border-line-soft">
                                        <div className="flex items-center gap-2">
                                            <span className={`w-1.5 h-1.5 rounded-full ${HK_DOT[room.housekeeping_status] || 'bg-zinc-400'}`} />
                                            <span className="font-mono font-semibold text-zinc-900">{room.room_number}</span>
                                        </div>
                                        <div className="text-[11px] text-zinc-500 mt-0.5 truncate">
                                            {room.room_type} &middot; {String(room.housekeeping_status || '').replace('_', ' ')}
                                        </div>
                                    </td>
                                    {days.map((d) => {
                                        const n = nightMap[`${room.id}_${d}`];
                                        return (
                                            <td key={d} className={`px-1.5 py-1.5 text-center border-l border-line-soft ${cellClass(n)}`}>
                                                {n ? (
                                                    <span className="block truncate text-[11px] font-medium px-1">{n.label}</span>
                                                ) : null}
                                            </td>
                                        );
                                    })}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}
