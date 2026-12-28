import React from 'react';

/**
 * Placeholders shown while a page or a block of data loads, shaped like what will appear so the
 * layout does not jump. They pulse gently, and stay still for people who ask for less motion.
 */
export function Skeleton({ className = '' }) {
    return <span aria-hidden="true" className={`block rounded-md bg-zinc-200/70 animate-skeleton ${className}`} />;
}

export function SkeletonText({ lines = 2, className = '' }) {
    return (
        <span aria-hidden="true" className={`block space-y-2 ${className}`}>
            {Array.from({ length: lines }, (_, i) => (
                <Skeleton key={i} className={`h-3 ${i === lines - 1 && lines > 1 ? 'w-3/5' : 'w-full'}`} />
            ))}
        </span>
    );
}

export function SkeletonCards({ count = 3 }) {
    return (
        <div aria-hidden="true" className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            {Array.from({ length: count }, (_, i) => (
                <div key={i} className="bg-white rounded-card border border-line px-4 py-3.5 space-y-2.5">
                    <Skeleton className="h-3 w-24" />
                    <Skeleton className="h-7 w-14" />
                </div>
            ))}
        </div>
    );
}

export function SkeletonTable({ rows = 6, columns = 5 }) {
    return (
        <div aria-hidden="true" className="bg-white rounded-card border border-line overflow-hidden">
            <div className="px-4 py-3 border-b border-line-soft flex gap-6">
                {Array.from({ length: columns }, (_, i) => <Skeleton key={i} className="h-3 w-16" />)}
            </div>
            {Array.from({ length: rows }, (_, r) => (
                <div key={r} className="px-4 py-3.5 border-b border-line-soft last:border-0 flex items-center gap-6">
                    <Skeleton className="h-8 w-8 rounded-full shrink-0" />
                    <div className="flex-1 space-y-2">
                        <Skeleton className="h-3 w-1/3" />
                        <Skeleton className="h-3 w-1/5" />
                    </div>
                    {Array.from({ length: Math.max(0, columns - 2) }, (_, c) => <Skeleton key={c} className="h-3 w-16 hidden sm:block" />)}
                </div>
            ))}
        </div>
    );
}

/** The generic page while the next page loads: a heading, summary cards and a table. */
export function PageSkeleton({ label }) {
    return (
        <div role="status" aria-live="polite" className="space-y-4">
            <span className="sr-only">{label}</span>
            <div className="space-y-2">
                <Skeleton className="h-6 w-48" />
                <Skeleton className="h-3 w-32" />
            </div>
            <SkeletonCards />
            <SkeletonTable />
        </div>
    );
}

export default Skeleton;
