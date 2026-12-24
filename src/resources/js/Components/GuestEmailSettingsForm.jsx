import React from 'react';
import { useForm } from '@inertiajs/react';
import FormErrors from './FormErrors';
import { useI18n } from '../i18n';

const inputCls =
    'w-full rounded-md border border-[#DCD9D0] bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[11px] font-medium text-zinc-500 mb-1';

/** C9.2: the notes the property sends on its own before arrival and after the stay. */
export default function GuestEmailSettingsForm({ settings }) {
    const { t } = useI18n();
    const current = settings || {};
    const form = useForm({
        pre_arrival_email_enabled: current.pre_arrival_email_enabled ?? false,
        pre_arrival_days: current.pre_arrival_days ?? 2,
        pre_arrival_message: current.pre_arrival_message || '',
        post_stay_email_enabled: current.post_stay_email_enabled ?? false,
        post_stay_message: current.post_stay_message || '',
    });

    const submit = (e) => {
        e.preventDefault();
        form.transform((data) => ({ ...data, pre_arrival_days: Number(data.pre_arrival_days) }));
        form.post('/settings/guest-emails', { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="bg-white rounded-lg border border-[#E7E5E0] p-5 space-y-4 text-xs">
            <div>
                <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('guest_email_settings.title')}</h2>
                <p className="text-zinc-500 mt-1">{t('guest_email_settings.hint')}</p>
            </div>
            <FormErrors errors={form.errors} />

            <div className="space-y-2 rounded-md border border-[#ECEAE4] p-3">
                <label className="flex items-center gap-2 font-medium text-zinc-800">
                    <input type="checkbox" checked={Boolean(form.data.pre_arrival_email_enabled)}
                        onChange={(e) => form.setData('pre_arrival_email_enabled', e.target.checked)} />
                    {t('guest_email_settings.pre_arrival')}
                </label>
                <div className="flex items-center gap-2 text-zinc-600">
                    <label htmlFor="ges_days">{t('guest_email_settings.days_before')}</label>
                    <input id="ges_days" type="number" min={1} max={14} required value={form.data.pre_arrival_days}
                        onChange={(e) => form.setData('pre_arrival_days', e.target.value)} className={`${inputCls} w-20 font-mono`} />
                </div>
                <div>
                    <label htmlFor="ges_pre_msg" className={labelCls}>{t('guest_email_settings.message')}</label>
                    <textarea id="ges_pre_msg" rows={3} maxLength={2000} value={form.data.pre_arrival_message}
                        placeholder={t('guest_email_settings.pre_arrival_placeholder')}
                        onChange={(e) => form.setData('pre_arrival_message', e.target.value)} className={inputCls} />
                </div>
            </div>

            <div className="space-y-2 rounded-md border border-[#ECEAE4] p-3">
                <label className="flex items-center gap-2 font-medium text-zinc-800">
                    <input type="checkbox" checked={Boolean(form.data.post_stay_email_enabled)}
                        onChange={(e) => form.setData('post_stay_email_enabled', e.target.checked)} />
                    {t('guest_email_settings.post_stay')}
                </label>
                <div>
                    <label htmlFor="ges_post_msg" className={labelCls}>{t('guest_email_settings.message')}</label>
                    <textarea id="ges_post_msg" rows={3} maxLength={2000} value={form.data.post_stay_message}
                        placeholder={t('guest_email_settings.post_stay_placeholder')}
                        onChange={(e) => form.setData('post_stay_message', e.target.value)} className={inputCls} />
                </div>
            </div>

            <button type="submit" disabled={form.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                {t('guest_email_settings.save')}
            </button>
        </form>
    );
}
