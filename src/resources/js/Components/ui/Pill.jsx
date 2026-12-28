import React from 'react';

const TONES = {
    neutral: 'bg-zinc-100 text-zinc-700',
    info: 'bg-sky-100 text-sky-900',
    success: 'bg-emerald-50 text-emerald-800',
    warning: 'bg-amber-50 text-amber-800',
    danger: 'bg-rose-50 text-rose-700',
    brand: 'bg-cream text-terracotta-700',
};

/** A small rounded status label. Colour carries meaning: info, done, needs attention, problem. */
export default function Pill({ tone = 'neutral', icon: Icon, children, className = '', title }) {
    return (
        <span title={title} className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[12px] font-medium leading-5 whitespace-nowrap ${TONES[tone] ?? TONES.neutral} ${className}`}>
            {Icon && <Icon aria-hidden="true" className="w-3.5 h-3.5 shrink-0" strokeWidth={2} />}
            {children}
        </span>
    );
}
