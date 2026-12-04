import React, { useEffect } from 'react';
import CloseButton from './CloseButton';

export default function Modal({ open, onClose, title, subtitle, maxWidth = 'max-w-md', children }) {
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
            className="fixed inset-0 z-50 flex items-center justify-center bg-zinc-950/45 backdrop-blur-[1px] p-4"
            onClick={(e) => {
                if (e.target === e.currentTarget) onClose();
            }}
        >
            <div className={`w-full ${maxWidth} bg-white rounded-lg border border-[#E7E5E0] shadow-xl overflow-hidden`}>
                <div className="px-5 py-3.5 border-b border-[#ECEAE4] flex items-start justify-between gap-3">
                    <div className="min-w-0">
                        {title && <h3 className="text-sm font-semibold text-zinc-900 leading-snug">{title}</h3>}
                        {subtitle && <p className="text-xs text-zinc-500 mt-0.5">{subtitle}</p>}
                    </div>
                    <CloseButton onClick={onClose} />
                </div>
                <div className="p-5">{children}</div>
            </div>
        </div>
    );
}
