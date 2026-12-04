import React from 'react';

export default function CloseButton({ onClick, label = 'Close', className = '' }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-label={label}
            title={label}
            className={`inline-flex items-center justify-center w-7 h-7 rounded-md text-zinc-400 hover:text-zinc-900 hover:bg-zinc-100 transition-colors shrink-0 ${className}`}
        >
            <svg className="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                <path d="M18 6L6 18M6 6l12 12" />
            </svg>
        </button>
    );
}
