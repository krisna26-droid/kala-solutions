import React from 'react';

/**
 * One horizontal bar split into parts (rooms by housekeeping status, nights sold against free),
 * with a legend that carries the numbers so nothing depends on colour alone.
 *
 * segments: [{ key, label, value, className }]
 */
export default function SegmentBar({ segments, label }) {
    const total = segments.reduce((sum, s) => sum + Number(s.value || 0), 0);

    return (
        <div>
            <div role="img" aria-label={`${label}: ${segments.map((s) => `${s.label} ${s.value}`).join(', ')}`} className="h-2.5 w-full rounded-full bg-zinc-100 overflow-hidden flex gap-0.5">
                {total > 0 && segments.filter((s) => s.value > 0).map((s) => (
                    <span key={s.key} className={`${s.className} h-full first:rounded-l-full last:rounded-r-full motion-safe:transition-[width] motion-safe:duration-500`} style={{ width: `${(s.value / total) * 100}%` }} />
                ))}
            </div>
            <ul className="mt-3 grid grid-cols-2 sm:grid-cols-4 gap-x-4 gap-y-1.5">
                {segments.map((s) => (
                    <li key={s.key} className="flex items-center gap-2 text-[13px] text-zinc-600">
                        <span aria-hidden="true" className={`w-2 h-2 rounded-full ${s.className}`} />
                        <span className="truncate">{s.label}</span>
                        <span className="ml-auto font-semibold text-zinc-900 tabular-nums">{s.value}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}
