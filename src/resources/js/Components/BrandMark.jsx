import React from 'react';

/**
 * The product's mark: a "K" on the brand's cream with terracotta. The hotel's own logo, when it
 * has one, is shown next to it in the staff sidebar (see AppLayout).
 */
export default function BrandMark({ size = 'md', className = '' }) {
    const box = size === 'sm' ? 'w-7 h-7 text-xs' : 'w-8 h-8 text-sm';

    return (
        <span aria-hidden="true" className={`${box} shrink-0 rounded-md bg-cream border border-terracotta-200 text-terracotta-700 font-semibold tracking-tight flex items-center justify-center ${className}`}>
            K
        </span>
    );
}
