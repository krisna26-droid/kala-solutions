import React from 'react';

function describe(type, percent) {
    switch (type) {
        case 'first_night':
            return 'first night';
        case 'percent':
            return `${Number(percent || 0)}% of the stay`;
        case 'full_stay':
            return 'full stay';
        default:
            return 'no charge';
    }
}

/** Guest-facing summary of a property's cancellation, no-show and deposit terms. */
export default function PublicPolicySummary({ policy, className = '' }) {
    if (!policy) return null;

    const deposit =
        policy.deposit_type === 'none'
            ? 'Nothing to pay now. Pay at the property.'
            : `Due when booking: ${describe(policy.deposit_type ?? 'full_stay', policy.deposit_percent)}.`;

    return (
        <div className={`rounded-lg border border-line-soft bg-surface-muted p-3 text-[11px] text-zinc-600 space-y-1 ${className}`}>
            <div className="text-xs font-semibold text-zinc-900">Cancellation policy: {policy.name}</div>
            {policy.description && <p>{policy.description}</p>}
            <p>
                {policy.free_cancellation_days === null
                    ? 'Non-refundable.'
                    : `Free cancellation until ${policy.free_cancellation_days} day(s) before arrival.`}
            </p>
            <p>Late cancellation: {describe(policy.cancellation_penalty_type, policy.cancellation_penalty_percent)}.</p>
            <p>No-show: {describe(policy.no_show_penalty_type, policy.no_show_penalty_percent)}.</p>
            <p>{deposit}</p>
        </div>
    );
}
