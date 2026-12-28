import React, { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, useI18n } from '../../i18n';

const inputCls =
    'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const btnPrimary = 'px-3.5 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 disabled:opacity-50';
const btnGhost = 'px-2 py-1 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-zinc-700 text-[12px] font-medium disabled:opacity-50';

function FieldError({ message }) {
    return message ? <p className="mt-1 text-[12px] text-rose-700">{message}</p> : null;
}

function CategorySelect({ value, onChange, categories, t }) {
    return (
        <select value={value} onChange={(e) => onChange(e.target.value)} className={inputCls}>
            {categories.map((c) => <option key={c} value={c}>{t(`items.categories.${c}`)}</option>)}
        </select>
    );
}

/** The hotel's own group (with the groups already used as suggestions) and the item's SKU. */
function GroupAndSkuFields({ form, idPrefix, t }) {
    return (
        <>
            <div>
                <input id={`${idPrefix}-group`} type="text" maxLength={60} list="item-groups" placeholder={t('items.group_ph')} value={form.data.group_name}
                    onChange={(e) => form.setData('group_name', e.target.value)} className={inputCls} aria-label={t('items.group')} />
                <FieldError message={form.errors.group_name} />
            </div>
            <div>
                <input id={`${idPrefix}-sku`} type="text" maxLength={40} placeholder={t('items.sku_ph')} value={form.data.sku}
                    onChange={(e) => form.setData('sku', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} aria-label={t('items.sku')} />
                <FieldError message={form.errors.sku} />
            </div>
        </>
    );
}

/** C8.2c: whether the booking engine offers the item, how it is counted there, and what the guest reads. */
function OnlineFields({ form, pricings, idPrefix, t }) {
    return (
        <div className="space-y-2">
            <label className="inline-flex items-center gap-1.5 text-[12px] text-zinc-700">
                <input type="checkbox" checked={form.data.sold_online} onChange={(e) => form.setData('sold_online', e.target.checked)} />
                {t('items.sold_online')}
            </label>
            {form.data.sold_online && (
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5 items-start">
                    <div>
                        <label htmlFor={`${idPrefix}-pricing`} className="block mb-1 text-[12px] text-zinc-500">{t('items.online_pricing')}</label>
                        <select id={`${idPrefix}-pricing`} value={form.data.online_pricing} onChange={(e) => form.setData('online_pricing', e.target.value)} className={inputCls}>
                            {pricings.map((p) => <option key={p} value={p}>{t(`items.pricing.${p}`)}</option>)}
                        </select>
                        <FieldError message={form.errors.online_pricing} />
                    </div>
                    <div className="sm:col-span-2">
                        <label htmlFor={`${idPrefix}-description`} className="block mb-1 text-[12px] text-zinc-500">{t('items.description')}</label>
                        <textarea id={`${idPrefix}-description`} rows={2} maxLength={300} placeholder={t('items.description_ph')} value={form.data.description}
                            onChange={(e) => form.setData('description', e.target.value)} className={inputCls} />
                        <FieldError message={form.errors.description} />
                    </div>
                </div>
            )}
        </div>
    );
}

function ItemRow({ item, categories, pricings, money, t }) {
    const [editing, setEditing] = useState(false);
    const form = useForm({
        name: item.name,
        category: item.category,
        group_name: item.group_name ?? '',
        sku: item.sku ?? '',
        price_minor: item.price_minor,
        apply_taxes: item.apply_taxes,
        sold_online: item.sold_online,
        online_pricing: item.online_pricing,
        description: item.description ?? '',
    });

    const submit = (e) => {
        e.preventDefault();
        form.post(`/items/${item.id}`, { preserveScroll: true, onSuccess: () => setEditing(false) });
    };
    const toggle = () => {
        if (item.is_active && !window.confirm(t('items.deactivate_confirm'))) return;
        router.post(`/items/${item.id}/toggle`, {}, { preserveScroll: true });
    };

    return (
        <>
            <tr className={`hover:bg-surface-muted ${item.is_active ? '' : 'opacity-60'}`}>
                <td className="px-4 py-2.5 font-mono font-semibold text-zinc-900">
                    {item.code}
                    {item.sku && item.sku !== item.code && <div className="text-[11px] font-normal text-zinc-500">{t('items.sku')} {item.sku}</div>}
                </td>
                <td className="px-4 py-2.5 text-zinc-800">
                    {item.name}
                    {item.sold_online && (
                        <span className="ml-1.5 px-1.5 py-0.5 rounded border border-sky-200 bg-sky-50 text-sky-800 text-[11px] font-medium whitespace-nowrap">
                            {t('items.online_badge').replace(':pricing', t(`items.pricing.${item.online_pricing}`))}
                        </span>
                    )}
                </td>
                <td className="px-4 py-2.5 text-zinc-600">
                    {item.group_name && <div className="text-zinc-800">{item.group_name}</div>}
                    <div className={item.group_name ? 'text-[12px] text-zinc-500' : ''}>{t(`items.categories.${item.category}`)}</div>
                </td>
                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-900">{money(item.price_minor)}</td>
                <td className="px-4 py-2.5 text-zinc-600">{item.apply_taxes ? t('items.taxed') : t('items.untaxed')}</td>
                <td className="px-4 py-2.5">
                    <span className={`px-2 py-0.5 rounded-md border text-[12px] font-medium ${item.is_active ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-zinc-100 text-zinc-600 border-zinc-200'}`}>
                        {item.is_active ? t('rates.active') : t('rates.inactive')}
                    </span>
                </td>
                <td className="px-4 py-2.5 text-right whitespace-nowrap space-x-1.5">
                    <button type="button" onClick={() => setEditing((v) => !v)} className={btnGhost}>{editing ? t('rates.cancel') : t('rates.edit')}</button>
                    <button type="button" onClick={toggle} className={btnGhost}>{item.is_active ? t('rates.deactivate') : t('rates.activate')}</button>
                </td>
            </tr>
            {editing && (
                <tr className="bg-surface-muted">
                    <td colSpan="7" className="px-4 py-3">
                        <form onSubmit={submit} className="grid grid-cols-1 sm:grid-cols-5 gap-2.5 text-xs items-end">
                            <div className="sm:col-span-2">
                                <input type="text" required maxLength={100} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} className={inputCls} aria-label={t('items.name')} />
                                <FieldError message={form.errors.name} />
                            </div>
                            <CategorySelect value={form.data.category} onChange={(v) => form.setData('category', v)} categories={categories} t={t} />
                            <div>
                                <input type="number" required min={1} value={form.data.price_minor} onChange={(e) => form.setData('price_minor', e.target.value)} className={`${inputCls} font-mono`} aria-label={t('items.price')} />
                                <FieldError message={form.errors.price_minor} />
                            </div>
                            <label className="flex items-center gap-1.5 text-[12px] text-zinc-700">
                                <input type="checkbox" checked={form.data.apply_taxes} onChange={(e) => form.setData('apply_taxes', e.target.checked)} />
                                {t('items.apply_taxes')}
                            </label>
                            <GroupAndSkuFields form={form} idPrefix={`item-${item.id}`} t={t} />
                            <div className="sm:col-span-5">
                                <OnlineFields form={form} pricings={pricings} idPrefix={`item-${item.id}`} t={t} />
                            </div>
                            <div className="sm:col-span-5 flex items-center gap-2">
                                <button type="submit" disabled={form.processing} className={btnPrimary}>{t('rates.save')}</button>
                                <span className="text-[12px] text-zinc-500">{t('items.edit_hint')}</span>
                            </div>
                        </form>
                    </td>
                </tr>
            )}
        </>
    );
}

export default function ItemsIndex({ currencyCode, categories, groups = [], onlinePricings = [], items }) {
    const { t } = useI18n();
    const money = (minor) => formatMoney(minor, currencyCode);
    const form = useForm({
        code: '',
        name: '',
        category: categories[0],
        group_name: '',
        sku: '',
        price_minor: '',
        apply_taxes: true,
        sold_online: false,
        online_pricing: onlinePricings[0] ?? 'per_stay',
        description: '',
    });

    const submit = (e) => {
        e.preventDefault();
        form.post('/items', { preserveScroll: true, onSuccess: () => form.reset('code', 'sku', 'name', 'price_minor', 'sold_online', 'online_pricing', 'description') });
    };

    return (
        <AppLayout title={t('items.title')}>
            <div className="space-y-5">
                <form onSubmit={submit} className="bg-white rounded-lg border border-line p-4 space-y-3 text-xs">
                    <div className="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('items.add')}</h2>
                            <p className="mt-0.5 text-[12px] text-zinc-500">{t('items.hint')}</p>
                        </div>
                        <Link href="/items/import" className={btnGhost}>{t('items.import_link')}</Link>
                    </div>
                    <datalist id="item-groups">
                        {groups.map((g) => <option key={g} value={g} />)}
                    </datalist>
                    <div className="grid grid-cols-1 sm:grid-cols-6 gap-2.5 items-start">
                        <div>
                            <input type="text" required maxLength={30} placeholder={t('items.code_ph')} value={form.data.code}
                                onChange={(e) => form.setData('code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                            <FieldError message={form.errors.code} />
                        </div>
                        <div className="sm:col-span-2">
                            <input type="text" required maxLength={100} placeholder={t('items.name_ph')} value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)} className={inputCls} />
                            <FieldError message={form.errors.name} />
                        </div>
                        <div>
                            <CategorySelect value={form.data.category} onChange={(v) => form.setData('category', v)} categories={categories} t={t} />
                            <FieldError message={form.errors.category} />
                        </div>
                        <div>
                            <input type="number" required min={1} placeholder={`${t('items.price')} (${currencyCode})`} value={form.data.price_minor}
                                onChange={(e) => form.setData('price_minor', e.target.value)} className={`${inputCls} font-mono`} />
                            <FieldError message={form.errors.price_minor} />
                        </div>
                        <label className="flex items-center gap-1.5 pt-1.5 text-[12px] text-zinc-700">
                            <input type="checkbox" checked={form.data.apply_taxes} onChange={(e) => form.setData('apply_taxes', e.target.checked)} />
                            {t('items.apply_taxes')}
                        </label>
                        <GroupAndSkuFields form={form} idPrefix="new-item" t={t} />
                    </div>
                    <OnlineFields form={form} pricings={onlinePricings} idPrefix="new-item" t={t} />
                    <button type="submit" disabled={form.processing} className={btnPrimary}>{t('items.create')}</button>
                </form>

                <div className="bg-white rounded-lg border border-line overflow-x-auto">
                    <table className="w-full text-xs text-left">
                        <thead className="bg-surface-muted border-b border-line-soft text-[12px] font-medium text-zinc-500">
                            <tr>
                                <th className="px-4 py-2.5">{t('rates.code')}</th>
                                <th className="px-4 py-2.5">{t('items.name')}</th>
                                <th className="px-4 py-2.5">{t('items.category')}</th>
                                <th className="px-4 py-2.5 text-right">{t('items.price')}</th>
                                <th className="px-4 py-2.5">{t('items.tax')}</th>
                                <th className="px-4 py-2.5">{t('rates.col_status')}</th>
                                <th className="px-4 py-2.5 text-right">{t('rates.col_action')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line-soft">
                            {items.length === 0 ? (
                                <tr><td colSpan="7" className="px-4 py-8 text-center text-zinc-400">{t('items.empty')}</td></tr>
                            ) : (
                                items.map((item) => <ItemRow key={item.id} item={item} categories={categories} pricings={onlinePricings} money={money} t={t} />)
                            )}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}
