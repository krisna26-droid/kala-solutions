import React from 'react';
import { useForm } from '@inertiajs/react';
import FormErrors from './FormErrors';
import { useI18n } from '../i18n';

const inputCls =
    'w-full rounded-md border border-[#DCD9D0] bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[11px] font-medium text-zinc-500 mb-1';

/**
 * C10.2: the stay rules guests see on the booking engine, their confirmation and the confirmation
 * email. The late check-out fee is the amount the desk gets filled in at check-out.
 */
export default function StayRulesForm({ rules, currency = 'IDR' }) {
    const { t } = useI18n();
    const current = rules || {};
    const form = useForm({
        check_in_time: current.check_in_time || '14:00',
        check_out_time: current.check_out_time || '12:00',
        late_check_out_until: current.late_check_out_until || '',
        late_check_out_fee_minor: current.late_check_out_fee_minor ?? '',
        children_allowed: current.children_allowed ?? true,
        pets_allowed: current.pets_allowed ?? false,
        house_rules: current.house_rules || '',
    });

    const submit = (e) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            late_check_out_until: data.late_check_out_until || null,
            late_check_out_fee_minor: data.late_check_out_fee_minor === '' ? null : Number(data.late_check_out_fee_minor),
        }));
        form.post('/settings/stay-rules', { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="bg-white rounded-lg border border-[#E7E5E0] p-5 space-y-4 text-xs">
            <div>
                <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('stay_rules.title')}</h2>
                <p className="text-zinc-500 mt-1">{t('stay_rules.hint')}</p>
            </div>
            <FormErrors errors={form.errors} />

            <div className="grid grid-cols-2 gap-3">
                <div>
                    <label htmlFor="sr_check_in" className={labelCls}>{t('stay_rules.check_in_time')} *</label>
                    <input id="sr_check_in" type="time" required value={form.data.check_in_time}
                        onChange={(e) => form.setData('check_in_time', e.target.value)} className={`${inputCls} font-mono`} />
                </div>
                <div>
                    <label htmlFor="sr_check_out" className={labelCls}>{t('stay_rules.check_out_time')} *</label>
                    <input id="sr_check_out" type="time" required value={form.data.check_out_time}
                        onChange={(e) => form.setData('check_out_time', e.target.value)} className={`${inputCls} font-mono`} />
                </div>
                <div>
                    <label htmlFor="sr_late_until" className={labelCls}>{t('stay_rules.late_until')}</label>
                    <input id="sr_late_until" type="time" value={form.data.late_check_out_until}
                        onChange={(e) => form.setData('late_check_out_until', e.target.value)} className={`${inputCls} font-mono`} />
                </div>
                <div>
                    <label htmlFor="sr_late_fee" className={labelCls}>{t('stay_rules.late_fee')} ({currency})</label>
                    <input id="sr_late_fee" type="number" min={0} value={form.data.late_check_out_fee_minor}
                        onChange={(e) => form.setData('late_check_out_fee_minor', e.target.value)} className={`${inputCls} font-mono`} />
                </div>
            </div>
            <p className="text-[11px] text-zinc-500">{t('stay_rules.late_hint')}</p>

            <div className="flex flex-wrap gap-5">
                <label className="flex items-center gap-2 text-zinc-700">
                    <input type="checkbox" checked={Boolean(form.data.children_allowed)} onChange={(e) => form.setData('children_allowed', e.target.checked)} />
                    {t('stay_rules.children_allowed')}
                </label>
                <label className="flex items-center gap-2 text-zinc-700">
                    <input type="checkbox" checked={Boolean(form.data.pets_allowed)} onChange={(e) => form.setData('pets_allowed', e.target.checked)} />
                    {t('stay_rules.pets_allowed')}
                </label>
            </div>

            <div>
                <label htmlFor="sr_house_rules" className={labelCls}>{t('stay_rules.house_rules')}</label>
                <textarea id="sr_house_rules" rows={3} maxLength={2000} value={form.data.house_rules}
                    placeholder={t('stay_rules.house_rules_placeholder')}
                    onChange={(e) => form.setData('house_rules', e.target.value)} className={inputCls} />
            </div>

            <button type="submit" disabled={form.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                {t('stay_rules.save')}
            </button>
        </form>
    );
}
