import React, { useEffect } from 'react';
import CloseButton from './CloseButton';

/**
 * A panel that slides in from the right over the page, for a long form next to the list it adds
 * to (a new booking beside the reservations). Escape or a click outside closes it.
 */
export default function Drawer({ open, onClose, title, subtitle, width = 'max-w-xl', children }) {
    useEffect(() => {
        if (!open) return undefined;
        const onKeyDown = (e) => {
            if (e.key === 'Escape') onClose();
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [open, onClose]);

    if (!open) return null;

    return (
        <div
            className="fixed inset-0 z-50 flex justify-end bg-zinc-950/40"
            onClick={(e) => {
                if (e.target === e.currentTarget) onClose();
            }}
        >
            <div role="dialog" aria-modal="true" aria-label={title} className={`h-full w-full ${width} flex flex-col bg-white border-l border-line shadow-xl`}>
                <div className="shrink-0 h-14 px-5 border-b border-line-soft flex items-center justify-between gap-3">
                    <div className="min-w-0">
                        {title && <h2 className="text-sm font-medium text-zinc-900 truncate">{title}</h2>}
                        {subtitle && <p className="text-[11px] text-zinc-500 truncate">{subtitle}</p>}
                    </div>
                    <CloseButton onClick={onClose} />
                </div>
                <div className="flex-1 overflow-y-auto overscroll-contain p-5">{children}</div>
            </div>
        </div>
    );
}
