import React from 'react';
import { Link, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, statusLabel, useI18n } from '../../i18n';
import PaymentMethodOptions, { needsReference, referencePlaceholder } from '../../Components/PaymentMethodOptions';
import { groupCatalogItems } from '../../Components/catalogGroups';

const card = 'bg-white rounded-lg border border-line p-5';
const title = 'text-xs font-semibold uppercase tracking-wider text-zinc-700 mb-3';
const inputCls = 'w-full px-2.5 py-1.5 rounded-md border border-line-strong bg-white text-xs focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[12px] text-zinc-500 mb-1';

function SellItemForm({ account, catalogItems, currency, t }) {
    const form = useForm({ catalog_item_id: catalogItems[0]?.id ?? '', quantity: 1 });
    const submit = (e) => {
        e.preventDefault();
        form.post(`/house-accounts/${account.id}/items`, { preserveScroll: true, onSuccess: () => form.reset('quantity') });
    };

    if (catalogItems.length === 0) {
        return <p className="text-xs text-zinc-500">{t('house_accounts.no_items')}</p>;
    }

    return (
        <form onSubmit={submit} className="grid grid-cols-1 sm:grid-cols-4 gap-2 items-end">
            <div className="sm:col-span-2">
                <label htmlFor="ha_item" className={labelCls}>{t('house_accounts.item')}</label>
                <select id="ha_item" value={form.data.catalog_item_id} onChange={(e) => form.setData('catalog_item_id', e.target.value)} className={inputCls}>
                    {groupCatalogItems(catalogItems, t).map((group) => (
                        <optgroup key={group.label} label={group.label}>
                            {group.items.map((item) => (
                                <option key={item.id} value={item.id}>{item.name} · {formatMoney(item.price_minor, currency)}</option>
                            ))}
                        </optgroup>
                    ))}
                </select>
            </div>
            <div>
                <label htmlFor="ha_qty" className={labelCls}>{t('folios.quantity')}</label>
                <input id="ha_qty" type="number" min="1" max="999" value={form.data.quantity}
                    onChange={(e) => form.setData('quantity', e.target.value)} className={`${inputCls} font-mono`} required />
            </div>
            <button type="submit" disabled={form.processing} className="px-3 py-1.5 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-[12px] font-medium disabled:opacity-50">
                {t('house_accounts.sell')}
            </button>
            {(form.errors.catalog_item_id || form.errors.quantity) && (
                <p className="sm:col-span-4 text-[12px] text-rose-600" role="alert">{form.errors.catalog_item_id || form.errors.quantity}</p>
            )}
        </form>
    );
}

function PaymentForm({ account, hasOpenShift, currency, t }) {
    const form = useForm({ method: hasOpenShift ? 'cash' : 'edc', amount_minor: account.balance_minor > 0 ? account.balance_minor : '', note: '' });
    const submit = (e) => {
        e.preventDefault();
        form.post(`/house-accounts/${account.id}/payments`, { preserveScroll: true, onSuccess: () => form.reset('note') });
    };

    return (
        <form onSubmit={submit} className="grid grid-cols-1 sm:grid-cols-4 gap-2 items-end">
            <div>
                <label htmlFor="ha_method" className={labelCls}>{t('payments.method')}</label>
                <select id="ha_method" value={form.data.method} onChange={(e) => form.setData('method', e.target.value)} className={inputCls}>
                    <PaymentMethodOptions cashOpen={hasOpenShift} t={t} />
                </select>
            </div>
            <div>
                <label htmlFor="ha_amount" className={labelCls}>{t('check_out.amount')} ({currency})</label>
                <input id="ha_amount" type="number" min="1" max={account.balance_minor > 0 ? account.balance_minor : undefined} value={form.data.amount_minor}
                    onChange={(e) => form.setData('amount_minor', e.target.value)} className={`${inputCls} font-mono`} required />
            </div>
            <div>
                <label htmlFor="ha_note" className={labelCls}>{needsReference(form.data.method) ? t('payments.reference') : t('check_out.note')}</label>
                <input id="ha_note" value={form.data.note} maxLength={180} onChange={(e) => form.setData('note', e.target.value)} className={inputCls}
                    placeholder={referencePlaceholder(form.data.method, t)} required={needsReference(form.data.method)}
                    minLength={needsReference(form.data.method) ? 3 : undefined} />
            </div>
            <button type="submit" disabled={form.processing || account.balance_minor <= 0} className="px-3 py-1.5 rounded-md bg-emerald-700 hover:bg-emerald-800 text-white text-[12px] font-medium disabled:opacity-50">
                {t('check_out.take_payment')}
            </button>
            {(form.errors.payment || form.errors.amount_minor || form.errors.note) && (
                <p className="sm:col-span-4 text-[12px] text-rose-600" role="alert">{form.errors.payment || form.errors.amount_minor || form.errors.note}</p>
            )}
        </form>
    );
}

/** Finance writes off what the account owes (complimentary, staff meals), with a reason. */
function WriteOffForm({ account, currency, t }) {
    const form = useForm({ amount_minor: account.balance_minor, reason: '' });
    const submit = (e) => {
        e.preventDefault();
        const question = t('house_accounts.write_off_confirm').replace(':amount', formatMoney(Number(form.data.amount_minor || 0), currency));
        if (!window.confirm(question)) return;
        form.post(`/house-accounts/${account.id}/write-off`, { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="grid grid-cols-1 sm:grid-cols-4 gap-2 items-end">
            <div>
                <label htmlFor="ha_wo_amount" className={labelCls}>{t('check_out.amount')} ({currency})</label>
                <input id="ha_wo_amount" type="number" min="1" max={account.balance_minor} value={form.data.amount_minor}
                    onChange={(e) => form.setData('amount_minor', e.target.value)} className={`${inputCls} font-mono`} required />
            </div>
            <div className="sm:col-span-2">
                <label htmlFor="ha_wo_reason" className={labelCls}>{t('house_accounts.write_off_reason')}</label>
                <input id="ha_wo_reason" value={form.data.reason} minLength={3} maxLength={200} onChange={(e) => form.setData('reason', e.target.value)}
                    placeholder={t('house_accounts.write_off_reason_ph')} className={inputCls} required />
            </div>
            <button type="submit" disabled={form.processing} className="px-3 py-1.5 rounded-md border border-rose-300 bg-white hover:bg-rose-50 text-rose-700 text-[12px] font-medium disabled:opacity-50">
                {t('house_accounts.write_off')}
            </button>
            {(form.errors.amount_minor || form.errors.reason) && (
                <p className="sm:col-span-4 text-[12px] text-rose-600" role="alert">{form.errors.amount_minor || form.errors.reason}</p>
            )}
        </form>
    );
}

export default function HouseAccountShow({ account, entries = [], catalogItems = [], hasOpenShift = false, can_manage: canManage = false, currencyCode = 'IDR' }) {
    const { t } = useI18n();
    const closeForm = useForm({});
    const entryLabel = (type) => {
        const key = `folio_page.entry_types.${type}`;
        const label = t(key);
        return label === key ? type : label;
    };
    const close = () => {
        if (!window.confirm(t('house_accounts.close_confirm').replace(':name', account.name))) return;
        closeForm.post(`/house-accounts/${account.id}/close`, { preserveScroll: true });
    };

    return (
        <AppLayout title={`${t('house_accounts.title')} · ${account.name}`}>
            <div className="space-y-5">
                <div className={`${card} flex flex-wrap items-start justify-between gap-3`}>
                    <div>
                        <div className="flex items-center gap-2">
                            <h1 className="text-base font-semibold text-zinc-900">{account.name}</h1>
                            <span className={`inline-flex items-center px-2 py-0.5 rounded-md border text-[12px] font-medium ${
                                account.status === 'open' ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-zinc-100 text-zinc-600 border-zinc-200'
                            }`}>
                                {statusLabel('house_account', account.status)}
                            </span>
                        </div>
                        <p className="mt-1 text-xs text-zinc-500">
                            <span className="font-mono">{account.folio_number}</span>
                            {account.notes ? ` · ${account.notes}` : ''}
                        </p>
                        <p className="mt-2 text-sm">
                            {t('house_accounts.balance')}{' '}
                            <strong className={`font-mono ${account.balance_minor > 0 ? 'text-rose-700' : 'text-emerald-700'}`}>{formatMoney(account.balance_minor, currencyCode)}</strong>
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Link href="/house-accounts" className="rounded-md border border-line-strong bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 hover:bg-zinc-50">
                            &larr; {t('house_accounts.back')}
                        </Link>
                        {canManage && (
                            <Link href={`/folios/${account.folio_id}`} className="rounded-md border border-line-strong bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 hover:bg-zinc-50">
                                {t('house_accounts.open_folio')}
                            </Link>
                        )}
                        {canManage && account.status === 'open' && (
                            <button type="button" onClick={close} disabled={closeForm.processing || account.balance_minor !== 0}
                                title={account.balance_minor !== 0 ? t('house_accounts.close_needs_zero') : undefined}
                                className="rounded-md bg-zinc-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-zinc-800 disabled:opacity-40">
                                {t('house_accounts.close')}
                            </button>
                        )}
                    </div>
                    {closeForm.errors.account && <p className="w-full text-[12px] text-rose-600" role="alert">{closeForm.errors.account}</p>}
                </div>

                {account.can_post ? (
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                        <section className={card}>
                            <h2 className={title}>{t('house_accounts.sell_title')}</h2>
                            <SellItemForm account={account} catalogItems={catalogItems} currency={currencyCode} t={t} />
                        </section>
                        <section className={card}>
                            <h2 className={title}>{t('house_accounts.payment_title')}</h2>
                            <PaymentForm key={account.balance_minor} account={account} hasOpenShift={hasOpenShift} currency={currencyCode} t={t} />
                        </section>
                    </div>
                ) : (
                    <p className="text-xs text-zinc-500">{t('house_accounts.closed_note')}</p>
                )}

                {canManage && account.can_post && account.balance_minor > 0 && (
                    <section className={card}>
                        <h2 className={title}>{t('house_accounts.write_off_title')}</h2>
                        <p className="mb-3 text-[12px] text-zinc-500">{t('house_accounts.write_off_hint')}</p>
                        <WriteOffForm key={account.balance_minor} account={account} currency={currencyCode} t={t} />
                    </section>
                )}

                <section className="bg-white rounded-lg border border-line overflow-x-auto">
                    <table className="w-full text-xs">
                        <thead className="bg-surface-muted text-zinc-500">
                            <tr>
                                <th className="px-4 py-2 text-left font-medium">{t('house_accounts.date')}</th>
                                <th className="px-4 py-2 text-left font-medium">{t('house_accounts.kind')}</th>
                                <th className="px-4 py-2 text-left font-medium">{t('house_accounts.description')}</th>
                                <th className="px-4 py-2 text-right font-medium">{t('house_accounts.amount')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {entries.length === 0 && (
                                <tr><td colSpan={4} className="px-4 py-6 text-center text-zinc-500">{t('house_accounts.no_entries')}</td></tr>
                            )}
                            {entries.map((e) => (
                                <tr key={e.id} className="border-t border-line-soft">
                                    <td className="px-4 py-2 font-mono text-zinc-600">{e.business_date}</td>
                                    <td className="px-4 py-2 text-zinc-700">{entryLabel(e.entry_type)}</td>
                                    <td className="px-4 py-2 text-zinc-700">{e.description}</td>
                                    <td className={`px-4 py-2 text-right font-mono ${e.amount_minor < 0 ? 'text-emerald-700' : 'text-zinc-800'}`}>{formatMoney(e.amount_minor, currencyCode)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </section>
            </div>
        </AppLayout>
    );
}
