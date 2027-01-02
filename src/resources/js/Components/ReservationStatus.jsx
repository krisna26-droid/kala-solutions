import React from 'react';
import { statusLabel, useI18n } from '../i18n';

// Same shape as the v2 Pill: soft fill, no border, a dot for the colour-blind-safe cue.
const STYLES = {
    checked_in: ['bg-emerald-50 text-emerald-800', 'bg-emerald-500'],
    confirmed: ['bg-sky-50 text-sky-800', 'bg-sky-500'],
    checked_out: ['bg-zinc-100 text-zinc-700', 'bg-zinc-400'],
    cancelled: ['bg-rose-50 text-rose-700', 'bg-rose-500'],
    no_show: ['bg-amber-50 text-amber-800', 'bg-amber-500'],
};

export default function ReservationStatus({ status }) {
    const { locale } = useI18n();
    const s = String(status || '').toLowerCase();
    const [cls, dot] = STYLES[s] || ['bg-zinc-100 text-zinc-700', 'bg-zinc-400'];

    return (
        <span className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[12px] font-medium leading-5 whitespace-nowrap ${cls}`}>
            <span className={`w-1.5 h-1.5 rounded-full ${dot}`} />
            {statusLabel('reservation', s, locale)}
        </span>
    );
}
