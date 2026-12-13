import React, { useEffect, useState } from 'react';
import { useForm } from '@inertiajs/react';
import FormErrors from './FormErrors';
import { useI18n } from '../i18n';

const inputCls =
    'w-full rounded-md border border-[#DCD9D0] bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[11px] font-medium text-zinc-500 mb-1';

/**
 * C4.3: what invoices and receipts print about the property. Every field is optional; without
 * them the document shows the property name only. The logo stays private and is embedded in the
 * printed document, never served as a public file.
 */
export default function BillingIdentityForm({ identity, propertyName }) {
    const { t } = useI18n();
    const current = identity || {};
    const form = useForm({
        legal_name: current.legal_name || '',
        address: current.address || '',
        phone: current.phone || '',
        billing_email: current.billing_email || '',
        tax_id: current.tax_id || '',
        invoice_footer: current.invoice_footer || '',
        logo: null,
        remove_logo: false,
    });
    const [preview, setPreview] = useState(null);

    useEffect(() => () => preview && URL.revokeObjectURL(preview), [preview]);

    const pickLogo = (file) => {
        form.setData((data) => ({ ...data, logo: file || null, remove_logo: false }));
        setPreview(file ? URL.createObjectURL(file) : null);
    };

    const submit = (e) => {
        e.preventDefault();
        form.post('/settings/billing-identity', {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.setData((data) => ({ ...data, logo: null, remove_logo: false }));
                setPreview(null);
            },
        });
    };

    return (
        <form onSubmit={submit} className="bg-white rounded-lg border border-[#E7E5E0] p-5 space-y-4 text-xs">
            <div>
                <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('billing_identity.title')}</h2>
                <p className="text-zinc-500 mt-1">{t('billing_identity.hint').replace(':name', propertyName)}</p>
            </div>
            <FormErrors errors={form.errors} />

            <div className="space-y-3">
                <div>
                    <label htmlFor="bi_legal_name" className={labelCls}>{t('billing_identity.legal_name')}</label>
                    <input id="bi_legal_name" maxLength={150} placeholder={propertyName} value={form.data.legal_name}
                        onChange={(e) => form.setData('legal_name', e.target.value)} className={inputCls} />
                </div>
                <div>
                    <label htmlFor="bi_address" className={labelCls}>{t('billing_identity.address')}</label>
                    <textarea id="bi_address" rows={3} maxLength={500} value={form.data.address}
                        onChange={(e) => form.setData('address', e.target.value)} className={inputCls} />
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                    <div>
                        <label htmlFor="bi_phone" className={labelCls}>{t('billing_identity.phone')}</label>
                        <input id="bi_phone" type="tel" maxLength={40} value={form.data.phone}
                            onChange={(e) => form.setData('phone', e.target.value)} className={`${inputCls} font-mono`} />
                    </div>
                    <div>
                        <label htmlFor="bi_email" className={labelCls}>{t('billing_identity.email')}</label>
                        <input id="bi_email" type="email" maxLength={150} value={form.data.billing_email}
                            onChange={(e) => form.setData('billing_email', e.target.value)} className={inputCls} />
                    </div>
                </div>
                <div>
                    <label htmlFor="bi_tax_id" className={labelCls}>{t('billing_identity.tax_id')}</label>
                    <input id="bi_tax_id" maxLength={30} placeholder="01.234.567.8-901.000" value={form.data.tax_id}
                        onChange={(e) => form.setData('tax_id', e.target.value)} className={`${inputCls} font-mono`} />
                </div>
                <div>
                    <label htmlFor="bi_footer" className={labelCls}>{t('billing_identity.footer')}</label>
                    <textarea id="bi_footer" rows={3} maxLength={1000} placeholder={t('billing_identity.footer_ph')} value={form.data.invoice_footer}
                        onChange={(e) => form.setData('invoice_footer', e.target.value)} className={inputCls} />
                </div>
                <div>
                    <span className={labelCls}>{t('billing_identity.logo')}</span>
                    <div className="flex flex-wrap items-center gap-3">
                        {preview && <img src={preview} alt="" className="h-10 max-w-[140px] object-contain rounded border border-[#E7E5E0]" />}
                        {!preview && current.has_logo && !form.data.remove_logo && (
                            <span className="text-[11px] text-emerald-700">{t('billing_identity.logo_set')}</span>
                        )}
                        <input type="file" accept="image/png,image/jpeg,image/webp" aria-label={t('billing_identity.logo')}
                            onChange={(e) => pickLogo(e.target.files?.[0])} className="text-[11px]" />
                        {current.has_logo && !preview && (
                            <label className="flex items-center gap-1.5 text-[11px] text-zinc-700">
                                <input type="checkbox" checked={form.data.remove_logo} onChange={(e) => form.setData('remove_logo', e.target.checked)} />
                                {t('billing_identity.remove_logo')}
                            </label>
                        )}
                    </div>
                    <p className="mt-1 text-[11px] text-zinc-500">{t('billing_identity.logo_hint')}</p>
                </div>
            </div>

            <button type="submit" disabled={form.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                {t('billing_identity.save')}
            </button>
        </form>
    );
}
