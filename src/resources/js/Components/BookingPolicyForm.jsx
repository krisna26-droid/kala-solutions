import React from 'react';
import { useForm } from '@inertiajs/react';
import FormErrors from './FormErrors';
import { useI18n } from '../i18n';

const PENALTY_TYPES = ['none', 'first_night', 'percent', 'full_stay'];

const inputCls =
    'w-full rounded-md border border-[#DCD9D0] bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[11px] font-medium text-zinc-500 mb-1';

function PenaltyFields({ form, prefix, t, deposit = false, idPrefix = '' }) {
    const typeKey = deposit ? 'deposit_type' : `${prefix}_penalty_type`;
    const percentKey = deposit ? 'deposit_percent' : `${prefix}_penalty_percent`;
    const labelKey = deposit ? 'policy.deposit' : `policy.${prefix}_penalty`;
    const optionKey = deposit ? 'policy.deposit_types' : 'policy.penalty_types';

    return (
        <div className="grid grid-cols-3 gap-2.5">
            <div className="col-span-2">
                <label htmlFor={`${idPrefix}${typeKey}`} className={labelCls}>{t(labelKey)}</label>
                <select id={`${idPrefix}${typeKey}`} value={form.data[typeKey]} onChange={(e) => form.setData(typeKey, e.target.value)} className={inputCls}>
                    {PENALTY_TYPES.map((type) => (
                        <option key={type} value={type}>{t(`${optionKey}.${type}`)}</option>
                    ))}
                </select>
            </div>
            <div>
                <label htmlFor={`${idPrefix}${percentKey}`} className={labelCls}>%</label>
                <input
                    id={`${idPrefix}${percentKey}`}
                    type="number"
                    min={1}
                    max={100}
                    disabled={form.data[typeKey] !== 'percent'}
                    value={form.data[percentKey] ?? ''}
                    onChange={(e) => form.setData(percentKey, e.target.value)}
                    className={`${inputCls} font-mono disabled:bg-zinc-50`}
                />
            </div>
        </div>
    );
}

/**
 * Cancellation, no-show and deposit terms of one booking policy. Without an action it edits the
 * property's default policy (the original single-policy form).
 */
export default function BookingPolicyForm({ policy, action = '/settings/booking-policy', title = null, idPrefix = '', onCancel = null, onSaved = null }) {
    const { t } = useI18n();
    const nonRefundableInitial = policy ? policy.free_cancellation_days === null : false;

    const form = useForm({
        name: policy?.name ?? '',
        description: policy?.description ?? '',
        non_refundable: nonRefundableInitial,
        free_cancellation_days: policy?.free_cancellation_days ?? 3,
        cancellation_penalty_type: policy?.cancellation_penalty_type ?? 'first_night',
        cancellation_penalty_percent: policy?.cancellation_penalty_percent ?? '',
        no_show_penalty_type: policy?.no_show_penalty_type ?? 'first_night',
        no_show_penalty_percent: policy?.no_show_penalty_percent ?? '',
        deposit_type: policy?.deposit_type ?? 'full_stay',
        deposit_percent: policy?.deposit_percent ?? '',
    });

    const submit = (e) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            free_cancellation_days: data.non_refundable ? null : data.free_cancellation_days,
            cancellation_penalty_percent: data.cancellation_penalty_type === 'percent' ? data.cancellation_penalty_percent : null,
            no_show_penalty_percent: data.no_show_penalty_type === 'percent' ? data.no_show_penalty_percent : null,
            deposit_percent: data.deposit_type === 'percent' ? data.deposit_percent : null,
        }));
        form.post(action, { preserveScroll: true, onSuccess: () => onSaved && onSaved() });
    };

    return (
        <form onSubmit={submit} className="bg-white rounded-lg border border-[#E7E5E0] p-5 space-y-4 text-xs">
            <div>
                <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{title ?? t('policy.title')}</h2>
                <p className="text-[11px] text-zinc-500 mt-1">{policy ? t('policy.applies_to_new') : t('policy.none_yet')}</p>
            </div>
            <FormErrors errors={form.errors} />

            <div>
                <label htmlFor={`${idPrefix}policy_name`} className={labelCls}>{t('policy.name')}</label>
                <input id={`${idPrefix}policy_name`} required maxLength={120} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} className={inputCls} />
            </div>
            <div>
                <label htmlFor={`${idPrefix}policy_description`} className={labelCls}>{t('policy.description')}</label>
                <textarea id={`${idPrefix}policy_description`} rows={2} maxLength={2000} value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} className={inputCls} />
            </div>

            <div className="grid grid-cols-3 gap-2.5 items-end">
                <div className="col-span-2">
                    <label className="flex items-center gap-2 text-[11px] text-zinc-700">
                        <input type="checkbox" checked={form.data.non_refundable} onChange={(e) => form.setData('non_refundable', e.target.checked)} />
                        {t('policy.non_refundable')}
                    </label>
                </div>
                <div>
                    <label htmlFor={`${idPrefix}free_days`} className={labelCls}>{t('policy.free_days')}</label>
                    <input
                        id={`${idPrefix}free_days`}
                        type="number"
                        min={0}
                        max={365}
                        disabled={form.data.non_refundable}
                        value={form.data.free_cancellation_days ?? ''}
                        onChange={(e) => form.setData('free_cancellation_days', e.target.value)}
                        className={`${inputCls} font-mono disabled:bg-zinc-50`}
                    />
                </div>
            </div>

            <PenaltyFields form={form} prefix="cancellation" t={t} idPrefix={idPrefix} />
            <PenaltyFields form={form} prefix="no_show" t={t} idPrefix={idPrefix} />
            <PenaltyFields form={form} prefix="deposit" t={t} deposit idPrefix={idPrefix} />

            <p className="text-[11px] text-zinc-500">{t('policy.fee_note')}</p>

            <div className="flex items-center gap-2">
                <button type="submit" disabled={form.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                    {t('policy.save')}
                </button>
                {onCancel && (
                    <button type="button" onClick={onCancel} className="px-4 py-1.5 rounded-md border border-[#DCD9D0] bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                        {t('policy.cancel')}
                    </button>
                )}
            </div>
        </form>
    );
}
