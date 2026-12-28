import React, { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, useI18n } from '../../i18n';

const inputCls =
    'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[12px] font-medium text-zinc-500 mb-1';
const btnPrimary = 'px-3.5 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 disabled:opacity-50';
const btnGhost = 'px-2 py-1 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-zinc-700 text-[12px] font-medium disabled:opacity-50';
const STATUS_STYLE = {
    active: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    scheduled: 'bg-sky-50 text-sky-800 border-sky-200',
    expired: 'bg-zinc-100 text-zinc-600 border-zinc-200',
    used_up: 'bg-amber-50 text-amber-800 border-amber-200',
    inactive: 'bg-zinc-100 text-zinc-600 border-zinc-200',
};

function Field({ label, error, children, className = '' }) {
    return (
        <div className={className}>
            <label className={labelCls}>{label}</label>
            {children}
            {error && <p className="mt-1 text-[12px] text-rose-700">{error}</p>}
        </div>
    );
}

function blank() {
    return {
        code: '', name: '', discount_type: 'percent', discount_value: 10,
        bookable_from: '', bookable_until: '', stay_from: '', stay_until: '',
        min_nights: '', max_uses: '', rate_plan_ids: [],
    };
}

/** Create or edit form; the code is only typed when creating. */
function PromoForm({ promo = null, ratePlans, currencyCode, t, onDone }) {
    const form = useForm(promo ? {
        name: promo.name, discount_type: promo.discount_type, discount_value: promo.discount_value,
        bookable_from: promo.bookable_from ?? '', bookable_until: promo.bookable_until ?? '',
        stay_from: promo.stay_from ?? '', stay_until: promo.stay_until ?? '',
        min_nights: promo.min_nights ?? '', max_uses: promo.max_uses ?? '', rate_plan_ids: promo.rate_plan_ids ?? [],
    } : blank());

    const togglePlan = (id) => {
        const ids = form.data.rate_plan_ids.includes(id)
            ? form.data.rate_plan_ids.filter((x) => x !== id)
            : [...form.data.rate_plan_ids, id];
        form.setData('rate_plan_ids', ids);
    };

    const submit = (e) => {
        e.preventDefault();
        form.post(promo ? `/promotions/${promo.id}` : '/promotions', {
            preserveScroll: true,
            onSuccess: () => { if (!promo) form.setData(blank()); if (onDone) onDone(); },
        });
    };

    return (
        <form onSubmit={submit} className="grid grid-cols-1 sm:grid-cols-4 gap-2.5 text-xs">
            {promo ? (
                <Field label={t('promotions.code')}>
                    <input type="text" value={promo.code} disabled className={`${inputCls} font-mono bg-zinc-50 text-zinc-500`} title={t('promotions.code_locked')} />
                </Field>
            ) : (
                <Field label={t('promotions.code')} error={form.errors.code}>
                    <input type="text" required maxLength={30} placeholder="EARLYBIRD" value={form.data.code}
                        onChange={(e) => form.setData('code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                </Field>
            )}
            <Field label={t('promotions.name')} error={form.errors.name} className="sm:col-span-3">
                <input type="text" required maxLength={100} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} className={inputCls} />
            </Field>
            <Field label={t('promotions.discount_type')} error={form.errors.discount_type}>
                <select value={form.data.discount_type} onChange={(e) => form.setData('discount_type', e.target.value)} className={inputCls}>
                    <option value="percent">{t('promotions.type_percent')}</option>
                    <option value="amount">{t('promotions.type_amount').replace(':currency', currencyCode)}</option>
                </select>
            </Field>
            <Field label={form.data.discount_type === 'percent' ? t('promotions.value_percent') : t('promotions.value_amount')} error={form.errors.discount_value}>
                <input type="number" required min={1} max={form.data.discount_type === 'percent' ? 100 : undefined} value={form.data.discount_value}
                    onChange={(e) => form.setData('discount_value', e.target.value)} className={`${inputCls} font-mono`} />
            </Field>
            <Field label={t('promotions.min_nights')} error={form.errors.min_nights}>
                <input type="number" min={1} max={365} value={form.data.min_nights} onChange={(e) => form.setData('min_nights', e.target.value)} className={`${inputCls} font-mono`} />
            </Field>
            <Field label={t('promotions.max_uses')} error={form.errors.max_uses}>
                <input type="number" min={1} value={form.data.max_uses} onChange={(e) => form.setData('max_uses', e.target.value)} className={`${inputCls} font-mono`} />
            </Field>
            <Field label={t('promotions.bookable_from')} error={form.errors.bookable_from}>
                <input type="date" value={form.data.bookable_from} onChange={(e) => form.setData('bookable_from', e.target.value)} className={`${inputCls} font-mono`} />
            </Field>
            <Field label={t('promotions.bookable_until')} error={form.errors.bookable_until}>
                <input type="date" value={form.data.bookable_until} min={form.data.bookable_from || undefined} onChange={(e) => form.setData('bookable_until', e.target.value)} className={`${inputCls} font-mono`} />
            </Field>
            <Field label={t('promotions.stay_from')} error={form.errors.stay_from}>
                <input type="date" value={form.data.stay_from} onChange={(e) => form.setData('stay_from', e.target.value)} className={`${inputCls} font-mono`} />
            </Field>
            <Field label={t('promotions.stay_until')} error={form.errors.stay_until}>
                <input type="date" value={form.data.stay_until} min={form.data.stay_from || undefined} onChange={(e) => form.setData('stay_until', e.target.value)} className={`${inputCls} font-mono`} />
            </Field>
            <div className="sm:col-span-4">
                <span className={labelCls}>{t('promotions.rate_plans')}</span>
                <div className="flex flex-wrap gap-1.5">
                    {ratePlans.map((plan) => (
                        <label key={plan.id} className={`flex items-center gap-1.5 rounded-md border px-2 py-1 ${form.data.rate_plan_ids.includes(plan.id) ? 'border-zinc-900 bg-zinc-50' : 'border-line-strong'}`}>
                            <input type="checkbox" checked={form.data.rate_plan_ids.includes(plan.id)} onChange={() => togglePlan(plan.id)} />
                            <span className="font-mono">{plan.code}</span>
                            <span className="text-zinc-500">{plan.name}</span>
                        </label>
                    ))}
                </div>
                <p className="mt-1 text-[12px] text-zinc-500">{t('promotions.rate_plans_hint')}</p>
                {Object.keys(form.errors).filter((k) => k.startsWith('rate_plan_ids')).map((k) => (
                    <p key={k} className="mt-1 text-[12px] text-rose-700">{form.errors[k]}</p>
                ))}
            </div>
            <div className="sm:col-span-4 flex items-center gap-2">
                <button type="submit" disabled={form.processing} className={btnPrimary}>{promo ? t('promotions.save') : t('promotions.create')}</button>
                {onDone && promo && <button type="button" onClick={onDone} className={btnGhost}>{t('promotions.cancel')}</button>}
            </div>
        </form>
    );
}

function describe(promo, money, t) {
    const parts = [];
    if (promo.bookable_from || promo.bookable_until) {
        parts.push(t('promotions.book_window').replace(':from', promo.bookable_from ?? '…').replace(':until', promo.bookable_until ?? '…'));
    }
    if (promo.stay_from || promo.stay_until) {
        parts.push(t('promotions.stay_window').replace(':from', promo.stay_from ?? '…').replace(':until', promo.stay_until ?? '…'));
    }
    if (promo.min_nights) parts.push(t('promotions.min_nights_line').replace(':count', promo.min_nights));
    return parts.join(' · ');
}

function PromoRow({ promo, ratePlans, currencyCode, money, t }) {
    const [editing, setEditing] = useState(false);
    const plans = ratePlans.filter((p) => promo.rate_plan_ids.includes(p.id)).map((p) => p.code);
    const toggle = () => {
        if (promo.is_active && !window.confirm(t('promotions.deactivate_confirm'))) return;
        router.post(`/promotions/${promo.id}/toggle`, {}, { preserveScroll: true });
    };

    return (
        <>
            <tr className={`hover:bg-surface-muted ${promo.is_active ? '' : 'opacity-60'}`}>
                <td className="px-4 py-2.5 font-mono font-semibold text-zinc-900">{promo.code}</td>
                <td className="px-4 py-2.5 text-zinc-800">
                    {promo.name}
                    {describe(promo, money, t) && <div className="text-[11px] text-zinc-500">{describe(promo, money, t)}</div>}
                </td>
                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-900">
                    {promo.discount_type === 'percent' ? `${promo.discount_value}%` : money(promo.discount_value)}
                </td>
                <td className="px-4 py-2.5 text-zinc-600">{plans.length ? plans.join(', ') : t('promotions.all_plans')}</td>
                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-700">
                    {promo.times_used}{promo.max_uses ? ` / ${promo.max_uses}` : ''}
                </td>
                <td className="px-4 py-2.5">
                    <span className={`px-2 py-0.5 rounded-md border text-[12px] font-medium ${STATUS_STYLE[promo.status]}`}>{t(`promotions.status_${promo.status}`)}</span>
                </td>
                <td className="px-4 py-2.5 text-right whitespace-nowrap space-x-1.5">
                    <button type="button" onClick={() => setEditing((v) => !v)} className={btnGhost}>{editing ? t('promotions.cancel') : t('promotions.edit')}</button>
                    <button type="button" onClick={toggle} className={btnGhost}>{promo.is_active ? t('promotions.deactivate') : t('promotions.activate')}</button>
                </td>
            </tr>
            {editing && (
                <tr className="bg-surface-muted">
                    <td colSpan="7" className="px-4 py-3">
                        <PromoForm promo={promo} ratePlans={ratePlans} currencyCode={currencyCode} t={t} onDone={() => setEditing(false)} />
                    </td>
                </tr>
            )}
        </>
    );
}

export default function PromotionsIndex({ promotions = [], ratePlans = [], currencyCode = 'IDR' }) {
    const { t } = useI18n();
    const money = (v) => formatMoney(v, currencyCode);

    return (
        <AppLayout title={t('promotions.title')}>
            <div className="space-y-5">
                <div>
                    <h1 className="text-base font-semibold text-zinc-900">{t('promotions.title')}</h1>
                    <p className="text-[12px] text-zinc-500">{t('promotions.subtitle')}</p>
                </div>

                <section className="bg-white rounded-lg border border-line p-4 space-y-3">
                    <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('promotions.new')}</h2>
                    <PromoForm ratePlans={ratePlans} currencyCode={currencyCode} t={t} />
                </section>

                <section className="bg-white rounded-lg border border-line overflow-x-auto">
                    {promotions.length === 0 ? (
                        <p className="px-4 py-6 text-center text-xs text-zinc-500">{t('promotions.empty')}</p>
                    ) : (
                        <table className="w-full text-xs text-left">
                            <thead className="bg-surface-muted border-b border-line-soft text-[12px] font-medium text-zinc-500">
                                <tr>
                                    <th className="px-4 py-2.5">{t('promotions.code')}</th>
                                    <th className="px-4 py-2.5">{t('promotions.name')}</th>
                                    <th className="px-4 py-2.5 text-right">{t('promotions.discount')}</th>
                                    <th className="px-4 py-2.5">{t('promotions.rate_plans')}</th>
                                    <th className="px-4 py-2.5 text-right">{t('promotions.uses')}</th>
                                    <th className="px-4 py-2.5">{t('promotions.status')}</th>
                                    <th className="px-4 py-2.5" />
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-line-soft">
                                {promotions.map((promo) => (
                                    <PromoRow key={promo.id} promo={promo} ratePlans={ratePlans} currencyCode={currencyCode} money={money} t={t} />
                                ))}
                            </tbody>
                        </table>
                    )}
                </section>
                <p className="text-[12px] text-zinc-500">{t('promotions.notes')}</p>
            </div>
        </AppLayout>
    );
}
