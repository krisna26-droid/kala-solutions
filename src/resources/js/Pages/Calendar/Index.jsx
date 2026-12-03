import React from 'react';
import AppLayout from '../../Layouts/AppLayout';
import { t } from '../../i18n';

export default function CalendarIndex({ days, rooms, nights }) {
    const nightMap = {};
    nights.forEach((n) => {
        nightMap[`${n.room_id}_${n.stay_date}`] = n;
    });

    const cellClass = (n) => {
        if (!n) return 'bg-white';
        if (n.block_type === 'ooo') return 'bg-slate-700 text-white';
        if (n.status === 'checked_in') return 'bg-teal-600 text-white';
        return 'bg-sky-100 text-sky-900 border-sky-300';
    };

    return (
        <AppLayout title={t('calendar.title')}>
            <div className="bg-white rounded-lg border border-slate-200 overflow-x-auto">
                <table className="w-full text-xs border-collapse">
                    <thead>
                        <tr className="bg-slate-100 border-b border-slate-200">
                            <th className="p-2.5 text-left font-semibold text-slate-700 min-w-[150px] sticky left-0 bg-slate-100">
                                {t('calendar.room')}
                            </th>
                            {days.map((d) => (
                                <th key={d} className="p-2 text-center font-semibold text-slate-600 min-w-[84px] border-l border-slate-200">
                                    {d.slice(5)}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {rooms.map((room) => (
                            <tr key={room.id} className="border-b border-slate-200">
                                <td className="p-2.5 font-medium text-slate-800 sticky left-0 bg-white">
                                    <div className="font-semibold">{room.room_number}</div>
                                    <div className="text-[11px] text-slate-500">{room.room_type} ({room.housekeeping_status})</div>
                                </td>
                                {days.map((d) => {
                                    const n = nightMap[`${room.id}_${d}`];
                                    return (
                                        <td key={d} className={`p-1.5 text-center border-l border-slate-200 ${cellClass(n)}`}>
                                            {n ? <span className="block truncate font-medium">{n.label}</span> : ''}
                                        </td>
                                    );
                                })}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </AppLayout>
    );
}
