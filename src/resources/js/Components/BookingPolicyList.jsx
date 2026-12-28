import React, { useState } from 'react';
import { router } from '@inertiajs/react';
import BookingPolicyForm from './BookingPolicyForm';
import { useI18n } from '../i18n';

/** One line telling staff what a policy does: free cancellation window and what is paid at booking. */
function summary(policy, t) {
    const cancellation = policy.free_cancellation_days === null
        ? t('policy.non_refundable_short')
        : t('policy.free_until').replace(':days', policy.free_cancellation_days);
    const deposit = policy.deposit_type === 'percent'
        ? t('policy.summary_deposit').replace(':deposit', `${policy.deposit_percent}%`)
        : t('policy.summary_deposit').replace(':deposit', t(`policy.deposit_types.${policy.deposit_type ?? 'full_stay'}`));
    return `${cancellation} · ${deposit}`;
}

/**
 * The property's named booking policies (for example Flexible and Non-refundable). The owner adds
 * and edits them and picks which one new bookings use by default.
 */
export default function BookingPolicyList({ policies = [] }) {
    const { t } = useI18n();
    const [editing, setEditing] = useState(policies.length === 0 ? 'new' : null);

    const makeDefault = (policy) => {
        router.post(`/settings/booking-policies/${policy.id}/default`, {}, { preserveScroll: true });
    };

    return (
        <section className="bg-white rounded-lg border border-line p-5 space-y-4 text-xs">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('policy.list_title')}</h2>
                    <p className="text-[12px] text-zinc-500 mt-1">{policies.length ? t('policy.applies_to_new') : t('policy.none_yet')}</p>
                </div>
                {editing !== 'new' && (
                    <button type="button" onClick={() => setEditing('new')}
                        className="px-3 py-1.5 rounded-md border border-line-strong bg-white font-medium text-zinc-700 hover:bg-zinc-50">
                        {t('policy.add')}
                    </button>
                )}
            </div>

            {policies.length > 0 && (
                <ul className="divide-y divide-line-soft rounded-md border border-line-soft">
                    {policies.map((policy) => (
                        <li key={policy.id} className="p-3 space-y-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <div className="flex items-center gap-2">
                                        <span className="font-semibold text-zinc-900">{policy.name}</span>
                                        {policy.is_default && (
                                            <span className="rounded bg-emerald-50 px-1.5 py-0.5 text-[11px] font-medium text-emerald-700 ring-1 ring-emerald-200">
                                                {t('policy.default_badge')}
                                            </span>
                                        )}
                                    </div>
                                    <div className="mt-0.5 text-[12px] text-zinc-500">{summary(policy, t)}</div>
                                </div>
                                <div className="flex items-center gap-2">
                                    {!policy.is_default && (
                                        <button type="button" onClick={() => makeDefault(policy)}
                                            className="px-3 py-1 rounded-md border border-line-strong bg-white text-[12px] font-medium text-zinc-700 hover:bg-zinc-50">
                                            {t('policy.make_default')}
                                        </button>
                                    )}
                                    <button type="button" onClick={() => setEditing(editing === policy.id ? null : policy.id)}
                                        className="px-3 py-1 rounded-md border border-line-strong bg-white text-[12px] font-medium text-zinc-700 hover:bg-zinc-50">
                                        {editing === policy.id ? t('policy.cancel') : t('policy.edit')}
                                    </button>
                                </div>
                            </div>
                            {editing === policy.id && (
                                <BookingPolicyForm
                                    key={`edit-${policy.id}`}
                                    policy={policy}
                                    action={`/settings/booking-policies/${policy.id}`}
                                    title={t('policy.edit_title').replace(':name', policy.name)}
                                    idPrefix={`p${policy.id}_`}
                                    onCancel={() => setEditing(null)}
                                    onSaved={() => setEditing(null)}
                                />
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {editing === 'new' && (
                <BookingPolicyForm
                    key="new"
                    policy={null}
                    action="/settings/booking-policies"
                    title={t('policy.new_title')}
                    idPrefix="new_"
                    onCancel={policies.length ? () => setEditing(null) : null}
                    onSaved={() => setEditing(null)}
                />
            )}
        </section>
    );
}
