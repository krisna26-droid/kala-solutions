import React, { useState } from 'react';

/**
 * Vertical bars for a short series (two weeks of nights, a fortnight of revenue). Each bar is a
 * button: hover or keyboard focus shows its detail line, and the whole chart has a text summary
 * for screen readers. Gridlines sit at quarter steps of the maximum.
 *
 * items: [{ key, label, sublabel?, value, highlight?, muted?, detail }]
 */
export default function ColumnChart({ items, max, height = 168, summary, formatAxis = (v) => v, tone = 'sky' }) {
    const [active, setActive] = useState(null);
    const top = Math.max(1, max ?? Math.max(...items.map((i) => i.value), 0));
    const bar = {
        sky: ['bg-sky-300 group-hover:bg-sky-400', 'bg-zinc-800'],
        terracotta: ['bg-terracotta-300 group-hover:bg-terracotta-400', 'bg-terracotta-600'],
    }[tone];
    const shown = active !== null ? items[active] : null;

    return (
        <figure className="m-0">
            <figcaption className="sr-only">{summary}</figcaption>
            <div className="h-6 text-[12px] text-zinc-600 tabular-nums" aria-live="polite">
                {shown ? shown.detail : '\u00a0'}
            </div>
            <div className="relative" style={{ height }}>
                {[1, 0.5].map((f) => (
                    <div key={f} aria-hidden="true" className="absolute inset-x-0 border-t border-dashed border-line" style={{ bottom: `${f * 100}%` }}>
                        <span className="absolute -top-2.5 right-0 bg-white pl-1 text-[11px] text-zinc-400 tabular-nums">{formatAxis(top * f)}</span>
                    </div>
                ))}
                <div aria-hidden="true" className="absolute inset-x-0 bottom-0 border-t border-line-strong" />
                <div className="absolute inset-0 pr-10 flex items-end gap-1.5">
                    {items.map((item, i) => {
                        const h = item.value > 0 ? Math.max(3, (item.value / top) * 100) : 0;
                        return (
                            <button
                                key={item.key}
                                type="button"
                                onMouseEnter={() => setActive(i)}
                                onMouseLeave={() => setActive(null)}
                                onFocus={() => setActive(i)}
                                onBlur={() => setActive(null)}
                                aria-label={item.detail}
                                className="group relative flex-1 h-full flex items-end rounded-t-md focus-visible:outline-offset-0"
                            >
                                <span
                                    className={`block w-full rounded-t-md motion-safe:transition-[height] motion-safe:duration-500 ${item.highlight ? bar[1] : bar[0]} ${item.muted ? 'opacity-60' : ''} ${active === i ? 'ring-2 ring-sky-500/40' : ''}`}
                                    style={{ height: `${h}%` }}
                                />
                            </button>
                        );
                    })}
                </div>
            </div>
            <div aria-hidden="true" className="pr-10 mt-1.5 flex gap-1.5">
                {items.map((item) => (
                    <div key={item.key} className="flex-1 min-w-0 text-center leading-tight">
                        <div className={`text-[11px] truncate ${item.highlight ? 'text-zinc-950 font-semibold' : 'text-zinc-500'}`}>{item.label}</div>
                        {item.sublabel && <div className="text-[11px] text-zinc-400 tabular-nums">{item.sublabel}</div>}
                    </div>
                ))}
            </div>
        </figure>
    );
}
