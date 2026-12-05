import React from 'react';

export default function FormErrors({ errors }) {
    const messages = Object.values(errors || {}).filter(Boolean);
    if (messages.length === 0) return null;

    return (
        <div className="rounded-md bg-rose-50 border border-rose-200 px-3 py-2 text-[11px] text-rose-800 space-y-0.5">
            {messages.map((msg, idx) => (
                <div key={idx}>{msg}</div>
            ))}
        </div>
    );
}
