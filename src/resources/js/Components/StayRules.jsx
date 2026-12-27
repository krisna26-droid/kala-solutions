import React from 'react';

function money(minor, currency) {
    return `${currency} ${Number(minor || 0).toLocaleString('en-US')}`;
}

/** Guest-facing stay rules of a property: times, late check-out, children, pets and house rules. */
export default function StayRules({ rules, currency = 'IDR', className = '' }) {
    if (!rules) return null;

    let late = null;
    if (rules.late_check_out_until) {
        const fee =
            rules.late_check_out_fee_minor === null || rules.late_check_out_fee_minor === undefined
                ? 'on request'
                : rules.late_check_out_fee_minor === 0
                  ? 'free of charge'
                  : money(rules.late_check_out_fee_minor, currency);
        late = `Late check-out until ${rules.late_check_out_until}: ${fee}`;
    }

    return (
        <div className={`rounded-lg border border-line-soft bg-surface-muted p-3 text-[11px] text-zinc-600 space-y-1 ${className}`}>
            <div className="text-xs font-semibold text-zinc-900">Stay rules</div>
            <p>
                Check-in from <span className="font-mono">{rules.check_in_time}</span>, check-out by{' '}
                <span className="font-mono">{rules.check_out_time}</span> (local time).
            </p>
            {late && <p>{late}</p>}
            <p>
                Children: {rules.children_allowed ? 'welcome' : 'not allowed'} &middot; Pets: {rules.pets_allowed ? 'allowed' : 'not allowed'}
            </p>
            {rules.house_rules && <p className="whitespace-pre-line">{rules.house_rules}</p>}
        </div>
    );
}
