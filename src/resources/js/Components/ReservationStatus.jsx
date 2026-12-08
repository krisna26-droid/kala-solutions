import React from 'react';

const STYLES = {
    checked_in: ['bg-emerald-50 text-emerald-800 border-emerald-200', 'bg-emerald-500'],
    confirmed: ['bg-sky-50 text-sky-800 border-sky-200', 'bg-sky-500'],
    checked_out: ['bg-zinc-100 text-zinc-700 border-zinc-200', 'bg-zinc-400'],
    cancelled: ['bg-rose-50 text-rose-700 border-rose-200', 'bg-rose-500'],
    no_show: ['bg-amber-50 text-amber-800 border-amber-200', 'bg-amber-500'],
};

export default function ReservationStatus({ status }) {
    const s = String(status || '').toLowerCase();
    const [cls, dot] = STYLES[s] || ['bg-zinc-100 text-zinc-700 border-zinc-200', 'bg-zinc-400'];

    return (
        <span className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md border text-[11px] font-medium capitalize ${cls}`}>
            <span className={`w-1.5 h-1.5 rounded-full ${dot}`} />
            {s.replace(/_/g, ' ')}
        </span>
    );
}
