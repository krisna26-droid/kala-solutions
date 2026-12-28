import React from 'react';

/** What a list says when there is nothing in it: an icon, one line, and an optional hint or action. */
export default function EmptyState({ icon: Icon, title, hint, children }) {
    return (
        <div className="py-12 px-6 flex flex-col items-center text-center">
            {Icon && (
                <span className="w-11 h-11 rounded-full bg-surface-muted text-zinc-400 flex items-center justify-center mb-3">
                    <Icon aria-hidden="true" className="w-5 h-5" strokeWidth={1.75} />
                </span>
            )}
            <p className="text-sm font-medium text-zinc-800">{title}</p>
            {hint && <p className="mt-1 text-xs text-zinc-500 max-w-sm">{hint}</p>}
            {children && <div className="mt-4">{children}</div>}
        </div>
    );
}
