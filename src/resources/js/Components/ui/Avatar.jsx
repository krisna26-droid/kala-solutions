import React from 'react';

// Soft brand tints; a name always gets the same one.
const TINTS = ['bg-sky-100 text-sky-900', 'bg-terracotta-100 text-terracotta-700', 'bg-beige text-zinc-800', 'bg-emerald-50 text-emerald-800', 'bg-zinc-100 text-zinc-700'];

export function initialsOf(name) {
    const words = String(name || '').trim().split(/\s+/).filter(Boolean);
    if (words.length === 0) return '?';
    return (words[0][0] + (words.length > 1 ? words[words.length - 1][0] : '')).toUpperCase();
}

export default function Avatar({ name, size = 'md' }) {
    const sum = [...String(name || '')].reduce((acc, ch) => acc + ch.charCodeAt(0), 0);
    const box = size === 'sm' ? 'w-7 h-7 text-[11px]' : 'w-9 h-9 text-[12px]';

    return (
        <span aria-hidden="true" className={`${box} ${TINTS[sum % TINTS.length]} rounded-full font-semibold flex items-center justify-center shrink-0`}>
            {initialsOf(name)}
        </span>
    );
}
