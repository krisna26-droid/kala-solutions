import React, { useEffect, useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { folioStatusLabel, formatMoney, statusLabel, useI18n } from '../../i18n';
import PaymentMethodOptions, { needsReference, referencePlaceholder } from '../../Components/PaymentMethodOptions';
import { groupCatalogItems } from '../../Components/catalogGroups';

/** Kinds of charge typed by hand; the taxes that apply follow the kind (C4.4c). */
const CHARGE_CATEGORIES = ['food_beverage', 'minibar', 'laundry', 'transport', 'spa', 'activity', 'other'];

/** Capture, release and refund for one online payment (finance). Each step needs a second click or a reason. */
function OnlinePaymentActions({ tx, folioId, t }) {
    const [mode, setMode] = useState(null);
    const [amount, setAmount] = useState('');
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const send = (path, data) => {
        setBusy(true);
        router.post(`/folios/${folioId}/${path}`, data, {
            preserveScroll: true,
            onFinish: () => { setBusy(false); setMode(null); },
        });
    };
    const open = (next, defaultAmount) => { setMode(next); setAmount(defaultAmount ? String(defaultAmount) : ''); setReason(''); };
    const inputCls = 'w-28 rounded border border-line-strong bg-white px-1.5 py-0.5 text-right font-mono text-[11px]';

    if (mode === 'capture') {
        return (
            <span className="inline-flex flex-wrap items-center justify-end gap-1.5">
                <input type="number" min="1" max={tx.authorized_amount_minor} value={amount} onChange={(e) => setAmount(e.target.value)} className={inputCls} />
                <button type="button" onClick={() => setMode(null)} className="px-2 py-0.5 rounded border border-line-strong text-[11px] text-zinc-700">{t('folios.hold_back')}</button>
                <button type="button" disabled={busy} onClick={() => send(`card-holds/${tx.id}/capture`, { amount_minor: amount })} className="px-2 py-0.5 rounded bg-zinc-900 text-[11px] font-medium text-white disabled:opacity-50">{t('folios.hold_capture')}</button>
            </span>
        );
    }
    if (mode === 'release') {
        return (
            <span className="inline-flex flex-col items-end gap-1">
                <span className="text-[11px] text-zinc-600">{t('folios.hold_release_confirm')}</span>
                <span className="inline-flex gap-1.5">
                    <button type="button" onClick={() => setMode(null)} className="px-2 py-0.5 rounded border border-line-strong text-[11px] text-zinc-700">{t('folios.hold_back')}</button>
                    <button type="button" disabled={busy} onClick={() => send(`card-holds/${tx.id}/release`, {})} className="px-2 py-0.5 rounded bg-rose-700 text-[11px] font-medium text-white disabled:opacity-50">{t('folios.hold_release')}</button>
                </span>
            </span>
        );
    }
    if (mode === 'refund') {
        return (
            <span className="inline-flex flex-wrap items-center justify-end gap-1.5">
                <input type="number" min="1" max={tx.refundable_minor} value={amount} onChange={(e) => setAmount(e.target.value)} className={inputCls} />
                <input type="text" placeholder={t('folios.refund_reason')} value={reason} onChange={(e) => setReason(e.target.value)} className="w-40 rounded border border-line-strong bg-white px-1.5 py-0.5 text-[11px]" />
                <button type="button" onClick={() => setMode(null)} className="px-2 py-0.5 rounded border border-line-strong text-[11px] text-zinc-700">{t('folios.hold_back')}</button>
                <button type="button" disabled={busy || reason.trim().length < 3} onClick={() => send(`online-payments/${tx.id}/refund`, { amount_minor: amount, reason })} className="px-2 py-0.5 rounded bg-zinc-900 text-[11px] font-medium text-white disabled:opacity-50">{t('folios.online_refund')}</button>
            </span>
        );
    }

    return (
        <span className="inline-flex items-center gap-3">
            {tx.can_capture && (
                <button type="button" onClick={() => open('capture', tx.authorized_amount_minor)} className="text-[11px] font-medium text-zinc-800 hover:text-zinc-950">{t('folios.hold_capture')}</button>
            )}
            {tx.can_release && (
                <button type="button" onClick={() => open('release')} className="text-[11px] font-medium text-rose-700 hover:text-rose-900">{t('folios.hold_release')}</button>
            )}
            {tx.refundable_minor > 0 && (
                <button type="button" onClick={() => open('refund', tx.refundable_minor)} className="text-[11px] font-medium text-zinc-700 hover:text-zinc-950">{t('folios.online_refund')}</button>
            )}
        </span>
    );
}

/** C4.2: discount one charge line by % or amount, with a reason; its service charge and tax follow. */
function DiscountRow({ entry, currency, onDone, t }) {
    const form = useForm({ type: 'percent', value: '', reason: '' });
    const raw = Number(form.data.value);
    const amount = !Number.isFinite(raw) || raw <= 0
        ? 0
        : form.data.type === 'percent' ? Math.round(entry.amount_minor * raw / 100) : Math.round(raw);
    const tooMuch = amount > entry.discountable_minor;
    const money = (minor) => formatMoney(minor, currency);

    const submit = (e) => {
        e.preventDefault();
        form.post(`/folio-entries/${entry.id}/discount`, { preserveScroll: true, onSuccess: onDone });
    };
    const error = form.errors.value || form.errors.reason || form.errors.type || form.errors.entry;

    return (
        <tr className="bg-surface-muted">
            <td colSpan="5" className="px-4 py-3">
                <form onSubmit={submit} className="flex flex-wrap items-end gap-2 text-xs">
                    <select value={form.data.type} onChange={(e) => form.setData('type', e.target.value)}
                        className="rounded-md border border-line-strong bg-white px-2 py-1.5 text-xs" aria-label={t('folios.discount_type')}>
                        <option value="percent">%</option>
                        <option value="amount">{currency}</option>
                    </select>
                    <input type="number" required min={form.data.type === 'percent' ? '0.01' : '1'} max={form.data.type === 'percent' ? '100' : entry.discountable_minor}
                        step={form.data.type === 'percent' ? '0.01' : '1'} value={form.data.value} onChange={(e) => form.setData('value', e.target.value)}
                        placeholder={form.data.type === 'percent' ? '10' : '100000'} aria-label={t('folios.discount_value')}
                        className="w-28 rounded-md border border-line-strong bg-white px-2 py-1.5 text-xs font-mono" />
                    <input type="text" required minLength={3} maxLength={200} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)}
                        placeholder={t('folios.discount_reason')} aria-label={t('folios.discount_reason')}
                        className="min-w-[14rem] flex-1 rounded-md border border-line-strong bg-white px-2 py-1.5 text-xs" />
                    <span className={`font-mono ${tooMuch ? 'text-rose-700' : 'text-zinc-700'}`}>−{money(amount)}</span>
                    <button type="submit" disabled={form.processing || amount < 1 || tooMuch || form.data.reason.trim().length < 3}
                        className="rounded-md bg-zinc-900 px-3 py-1.5 text-[11px] font-medium text-white hover:bg-zinc-800 disabled:opacity-50">
                        {t('folios.discount_apply')}
                    </button>
                    <p className="w-full text-[11px] text-zinc-500">
                        {t('folios.discount_hint').replace(':left', money(entry.discountable_minor))}
                    </p>
                    {error && <p className="w-full text-[11px] text-rose-600" role="alert">{error}</p>}
                </form>
            </td>
        </tr>
    );
}

/** C4.4: issued invoices of this folio, and issuing one to the guest or a company. */
function InvoicesPanel({ folio, invoices, canIssue, t }) {
    const form = useForm({ bill_to: 'guest', company_name: '', company_address: '', company_tax_id: '', company_email: '' });
    const voidForm = useForm({ reason: '' });
    const [voiding, setVoiding] = useState(null);
    const money = (minor) => formatMoney(minor, folio.currency_code);
    const input = 'w-full rounded-md border border-line-strong bg-white px-2 py-1.5 text-xs';

    // Issued before every night is posted, the invoice leaves those nights out: staff are told so.
    const nightsToPost = Number(folio.nights_to_post || 0);
    const issue = (e) => {
        e.preventDefault();
        const question = folio.stay_charges_complete === false
            ? `${t('folios.invoice_nights_pending').replace(':nights', nightsToPost)}\n\n${t('folios.invoice_issue_confirm')}`
            : t('folios.invoice_issue_confirm');
        if (!window.confirm(question)) return;
        form.post(`/folios/${folio.id}/invoices`, { preserveScroll: true, onSuccess: () => form.reset() });
    };
    const submitVoid = (e, invoice) => {
        e.preventDefault();
        voidForm.post(`/invoices/${invoice.id}/void`, { preserveScroll: true, onSuccess: () => { voidForm.reset(); setVoiding(null); } });
    };

    return (
        <section className="rounded-lg border border-line bg-white p-4 space-y-3 text-xs">
            <div>
                <h2 className="text-xs font-semibold text-zinc-800">{t('folios.invoices_title')}</h2>
                <p className="mt-0.5 text-[11px] text-zinc-500">{t('folios.invoices_hint')}</p>
            </div>

            {invoices.length > 0 && (
                <ul className="divide-y divide-line-soft">
                    {invoices.map((invoice) => (
                        <li key={invoice.id} className="py-2">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="font-mono font-semibold text-zinc-900">{invoice.number}</span>
                                <span className={`px-2 py-0.5 rounded-md border text-[11px] font-medium ${invoice.status === 'void' ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200'}`}>
                                    {invoice.status === 'void' ? t('folios.invoice_void') : t('folios.invoice_issued')}
                                </span>
                                <span className="text-zinc-700">{invoice.bill_to_name}</span>
                                <span className="font-mono text-zinc-900">{money(invoice.total_minor)}</span>
                                <span className="ml-auto flex gap-1.5">
                                    <a href={`/invoices/${invoice.id}`} target="_blank" rel="noreferrer"
                                        className="rounded-md border border-line-strong bg-white px-2 py-1 text-[11px] font-medium text-zinc-700 hover:bg-zinc-50">
                                        {t('folios.invoice_view')}
                                    </a>
                                    {invoice.status !== 'void' && (
                                        <button type="button" onClick={() => setVoiding(voiding === invoice.id ? null : invoice.id)}
                                            className="rounded-md border border-line-strong bg-white px-2 py-1 text-[11px] font-medium text-rose-700 hover:bg-rose-50">
                                            {voiding === invoice.id ? t('folios.discount_cancel') : t('folios.invoice_void_action')}
                                        </button>
                                    )}
                                </span>
                            </div>
                            {invoice.status === 'void' && invoice.void_reason && (
                                <p className="mt-0.5 text-[11px] text-zinc-500">{invoice.void_reason}</p>
                            )}
                            {voiding === invoice.id && (
                                <form onSubmit={(e) => submitVoid(e, invoice)} className="mt-2 flex flex-wrap items-center gap-2">
                                    <input required minLength={3} maxLength={200} value={voidForm.data.reason} onChange={(e) => voidForm.setData('reason', e.target.value)}
                                        placeholder={t('folios.invoice_void_reason')} aria-label={t('folios.invoice_void_reason')} className={`${input} flex-1 min-w-[14rem]`} />
                                    <button type="submit" disabled={voidForm.processing || voidForm.data.reason.trim().length < 3}
                                        className="rounded-md bg-rose-700 px-3 py-1.5 text-[11px] font-medium text-white hover:bg-rose-800 disabled:opacity-50">
                                        {t('folios.invoice_void_action')}
                                    </button>
                                    {(voidForm.errors.reason || voidForm.errors.invoice) && (
                                        <p className="w-full text-[11px] text-rose-600" role="alert">{voidForm.errors.reason || voidForm.errors.invoice}</p>
                                    )}
                                </form>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {canIssue ? (
                <form onSubmit={issue} className="space-y-2 border-t border-line-soft pt-3">
                    {folio.stay_charges_complete === false && (
                        <p className="rounded-md border border-amber-200 bg-amber-50 px-2.5 py-1.5 text-[11px] text-amber-800" role="status">
                            {t('folios.invoice_nights_pending').replace(':nights', nightsToPost)}
                        </p>
                    )}
                    <div className="flex flex-wrap gap-4">
                        {['guest', 'company'].map((option) => (
                            <label key={option} className="flex items-center gap-1.5 text-zinc-700">
                                <input type="radio" name="bill_to" value={option} checked={form.data.bill_to === option} onChange={() => form.setData('bill_to', option)} />
                                {t(`folios.invoice_bill_${option}`)}
                            </label>
                        ))}
                    </div>
                    {form.data.bill_to === 'company' && (
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <input required maxLength={150} value={form.data.company_name} onChange={(e) => form.setData('company_name', e.target.value)}
                                placeholder={t('folios.invoice_company_name')} aria-label={t('folios.invoice_company_name')} className={input} />
                            <input maxLength={30} value={form.data.company_tax_id} onChange={(e) => form.setData('company_tax_id', e.target.value)}
                                placeholder={t('folios.invoice_company_tax_id')} aria-label={t('folios.invoice_company_tax_id')} className={`${input} font-mono`} />
                            <textarea rows={2} maxLength={500} value={form.data.company_address} onChange={(e) => form.setData('company_address', e.target.value)}
                                placeholder={t('folios.invoice_company_address')} aria-label={t('folios.invoice_company_address')} className={input} />
                            <input type="email" maxLength={150} value={form.data.company_email} onChange={(e) => form.setData('company_email', e.target.value)}
                                placeholder={t('folios.invoice_company_email')} aria-label={t('folios.invoice_company_email')} className={input} />
                        </div>
                    )}
                    {Object.values(form.errors).length > 0 && (
                        <p className="text-[11px] text-rose-600" role="alert">{Object.values(form.errors)[0]}</p>
                    )}
                    <button type="submit" disabled={form.processing}
                        className="rounded-md bg-zinc-900 px-3 py-1.5 text-[11px] font-medium text-white hover:bg-zinc-800 disabled:opacity-50">
                        {t('folios.invoice_issue')}
                    </button>
                </form>
            ) : (
                <p className="text-[11px] text-zinc-500">{t('folios.invoice_live_hint')}</p>
            )}
        </section>
    );
}

/** C4.1: sells a catalog item; the server takes price and tax treatment from the catalog. */
function ItemSaleForm({ folio, items, t }) {
    const form = useForm({ catalog_item_id: items[0]?.id ?? '', quantity: 1 });
    const item = items.find((i) => String(i.id) === String(form.data.catalog_item_id));
    const quantity = Number(form.data.quantity) || 0;
    const total = item ? item.price_minor * quantity : 0;
    const money = (minor) => formatMoney(minor, folio.currency_code);
    const groups = groupCatalogItems(items, t);

    const submit = (e) => {
        e.preventDefault();
        form.post(`/folios/${folio.id}/items`, { preserveScroll: true, onSuccess: () => form.setData('quantity', 1) });
    };

    return (
        <form onSubmit={submit} className="rounded-lg border border-line bg-white p-4 flex flex-col justify-between gap-2.5">
            <div className="text-xs font-semibold text-zinc-800">{t('folios.sell_item')}</div>
            {items.length === 0 ? (
                <p className="text-[11px] text-zinc-500 leading-relaxed">
                    {t('folios.no_catalog')} <a href="/items" className="underline">{t('folios.open_catalog')}</a>
                </p>
            ) : (
                <>
                    <div className="space-y-2">
                        <select
                            value={form.data.catalog_item_id}
                            onChange={(e) => form.setData('catalog_item_id', e.target.value)}
                            className="w-full rounded-md border border-line-strong bg-white px-2 py-1.5 text-xs text-zinc-800"
                            aria-label={t('folios.sell_item')}
                        >
                            {groups.map((group) => (
                                <optgroup key={group.label} label={group.label}>
                                    {group.items.map((i) => (
                                        <option key={i.id} value={i.id}>{i.name} · {money(i.price_minor)}</option>
                                    ))}
                                </optgroup>
                            ))}
                        </select>
                        <div className="flex items-center gap-2">
                            <label htmlFor="sell_qty" className="text-[11px] text-zinc-600">{t('folios.quantity')}</label>
                            <input id="sell_qty" type="number" min="1" max="999" required value={form.data.quantity}
                                onChange={(e) => form.setData('quantity', e.target.value)}
                                className="w-20 rounded-md border border-line-strong bg-white px-2 py-1.5 text-xs font-mono" />
                            <span className="ml-auto font-mono text-xs text-zinc-900">{money(total)}</span>
                        </div>
                        <p className="text-[11px] text-zinc-500">{item?.apply_taxes ? t('folios.item_plus_tax') : t('folios.item_no_tax')}</p>
                        {(form.errors.catalog_item_id || form.errors.quantity) && (
                            <p className="text-[11px] text-rose-600" role="alert">{form.errors.catalog_item_id || form.errors.quantity}</p>
                        )}
                    </div>
                    <button type="submit" disabled={form.processing || !item || quantity < 1} className="w-full rounded-md bg-zinc-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-zinc-800 disabled:opacity-50">
                        {t('folios.sell_submit')}
                    </button>
                </>
            )}
        </form>
    );
}

export default function Show({ folio, siblingFolios = [], houseAccountFolios = [], entries = [], hasOpenShift, paymentLinks = [], catalogItems = [], invoices = [], can_issue_invoice: canIssueInvoice = false, can_request_hold: canRequestHold = false, can_open_reservation: canOpenReservation = true }) {
    const { errors = {} } = usePage().props;
    // Cancelling a link cannot be undone, so it takes a second click (no browser dialog).
    const [cancellingLink, setCancellingLink] = useState(null);
    const cancelLink = (tx) => router.post(`/folios/${folio.id}/payment-links/${tx.id}/cancel`, {}, {
        preserveScroll: true,
        onFinish: () => setCancellingLink(null),
    });
    const { t, locale } = useI18n();
    // Ledger types read as words; an unknown type is shown as stored.
    const entryTypeLabel = (type) => {
        const key = `folio_page.entry_types.${type}`;
        const label = t(key);
        return label === key ? type : label;
    };
    const [transferTarget, setTransferTarget] = useState({});
    const [reverseReason, setReverseReason] = useState({});
    const [discountFor, setDiscountFor] = useState(null);
    // A discount's service charge and tax cuts are undone with the discount, never on their own.
    const discountIds = new Set(entries.filter((x) => x.entry_type === 'discount').map((x) => x.id));
    // Lines a reversal cancelled: nothing left to move.
    const reversedIds = new Set(entries.filter((x) => x.reversed_entry_id).map((x) => x.reversed_entry_id));
    const discountCutIds = new Set(entries.filter((x) => discountIds.has(x.parent_entry_id)).map((x) => x.id));

    const addonForm = useForm({
        description: '',
        amount_minor: '',
        apply_taxes: true,
        category: 'other',
    });

    const payForm = useForm({
        method: hasOpenShift ? 'cash' : 'edc',
        amount_minor: folio.balance_minor > 0 ? String(folio.balance_minor) : '',
        note: '',
    });

    const linkForm = useForm({
        provider: 'xendit',
        amount_minor: folio.balance_minor > 0 ? String(folio.balance_minor) : '',
    });

    const creditMinor = Number(folio.credit_minor || 0);
    const refundForm = useForm({
        method: 'edc',
        amount_minor: creditMinor > 0 ? String(creditMinor) : '',
        note: '',
    });
    // The suggested amount follows the credit when a payment or charge changes it.
    useEffect(() => {
        refundForm.setData('amount_minor', creditMinor > 0 ? String(creditMinor) : '');
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [creditMinor]);

    const submitRefund = (e) => {
        e.preventDefault();
        refundForm.post(`/folios/${folio.id}/refunds`, {
            preserveScroll: true,
            onSuccess: () => refundForm.reset('note'),
        });
    };

    const holdForm = useForm({
        amount_minor: folio.balance_minor > 0 ? String(folio.balance_minor) : '',
        purpose: 'deposit',
    });
    const submitHold = (e) => {
        e.preventDefault();
        holdForm.post(`/folios/${folio.id}/card-holds`, { preserveScroll: true });
    };

    const fmt = (val) => formatMoney(val, folio.currency_code);

    const submitAddon = (e) => {
        e.preventDefault();
        addonForm.post(`/folios/${folio.id}/charges`, {
            preserveScroll: true,
            onSuccess: () => addonForm.reset('description', 'amount_minor'),
        });
    };

    const submitPayment = (e) => {
        e.preventDefault();
        payForm.post(`/folios/${folio.id}/payments`, {
            preserveScroll: true,
            onSuccess: () => payForm.reset('amount_minor', 'note'),
        });
    };

    const submitPaymentLink = (e) => {
        e.preventDefault();
        linkForm.post(`/folios/${folio.id}/payment-links`, {
            preserveScroll: true,
        });
    };

    const createSplit = () => router.post(`/folios/${folio.id}/split`);

    const transferEntry = (entryId) => {
        const targetId = transferTarget[entryId];
        if (!targetId) return;
        router.post(`/folios/entries/${entryId}/transfer`, { target_folio_id: targetId }, { preserveScroll: true });
    };

    const reverseEntry = (entryId) => {
        const reason = (reverseReason[entryId] || '').trim();
        if (reason.length < 3) return;
        router.post(`/folio-entries/${entryId}/reverse`, { reason }, { preserveScroll: true });
    };

    const canPost = folio.can_post !== false;
    const otherFolios = siblingFolios.filter((f) => f.id !== folio.id && f.status !== 'closed');
    const isSettled = folio.status === 'settled' || folio.status === 'closed';
    const owesGuest = folio.balance_minor < 0;
    const inputCls =
        'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

    return (
        <AppLayout title={`Folio ${folio.folio_number}`}>
            <div className="space-y-5">
                {/* Folio Header */}
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <div className="flex items-center gap-2.5">
                            <h2 className="text-lg font-semibold tracking-tight font-mono text-zinc-900">
                                {folio.folio_number}
                            </h2>
                            <span className={`inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 text-[11px] font-medium uppercase ${
                                isSettled && !owesGuest
                                    ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                    : 'bg-amber-50 text-amber-800 border-amber-200'
                            }`}>
                                <span className={`w-1.5 h-1.5 rounded-full ${isSettled && !owesGuest ? 'bg-emerald-500' : 'bg-amber-500'}`} />
                                {folioStatusLabel(folio.status, folio.balance_minor, locale)}
                            </span>
                        </div>
                        {folio.house_account ? (
                            <p className="mt-1 text-xs text-zinc-500">
                                {t('house_accounts.account')} <strong className="font-medium text-zinc-800">{folio.house_account.name}</strong>
                            </p>
                        ) : (
                            <p className="mt-1 text-xs text-zinc-500">
                                {t('folio_page.guest')} <strong className="font-medium text-zinc-800">{folio.guest_name}</strong> &middot; {t('folio_page.reservation')}{' '}
                                <span className="font-mono font-medium text-zinc-700">{folio.reservation_code}</span>
                            </p>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        {folio.house_account ? (
                            <Link
                                href={`/house-accounts/${folio.house_account.id}`}
                                className="rounded-md border border-line-strong bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 hover:bg-zinc-50"
                            >
                                &larr; {t('house_accounts.back_to_account')}
                            </Link>
                        ) : (
                            <Link
                                href={canOpenReservation ? `/reservations/${folio.reservation_id}` : '/reports/finance'}
                                className="rounded-md border border-line-strong bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 hover:bg-zinc-50"
                            >
                                &larr; {canOpenReservation ? t('folios.back_reservations') : t('folios.back_finance')}
                            </Link>
                        )}
                        {canPost && !folio.house_account && (
                            <button
                                onClick={createSplit}
                                type="button"
                                className="rounded-md border border-line-strong bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 hover:bg-zinc-50"
                            >
                                {t('folios.split_folio')}
                            </button>
                        )}
                        <a
                            href={`/folios/${folio.id}/invoice`}
                            target="_blank"
                            rel="noreferrer"
                            className="rounded-md bg-zinc-900 px-3.5 py-1.5 text-xs font-medium text-white hover:bg-zinc-800"
                        >
                            {t('folios.print_invoice')}
                        </a>
                    </div>
                </div>

                <InvoicesPanel folio={folio} invoices={invoices} canIssue={canIssueInvoice} t={t} />

                {/* Split Folio Tabs */}
                {siblingFolios.length > 1 && (
                    <div className="flex flex-wrap gap-1.5 border-b border-line pb-2">
                        {siblingFolios.map((f) => (
                            <Link
                                key={f.id}
                                href={`/folios/${f.id}`}
                                className={`rounded-md px-3 py-1.5 text-xs font-mono font-medium transition-colors ${
                                    f.id === folio.id
                                        ? 'bg-zinc-900 text-white'
                                        : 'bg-white text-zinc-600 hover:bg-zinc-100 border border-line'
                                }`}
                            >
                                {f.folio_number} ({fmt(f.balance_minor)})
                            </Link>
                        ))}
                    </div>
                )}

                {/* Balance + Operational Forms */}
                <div className="grid grid-cols-1 gap-3.5 lg:grid-cols-4">
                    <div className="rounded-lg border border-line bg-white p-4 flex flex-col justify-between">
                        <div>
                            <div className="text-[11px] font-medium uppercase tracking-wider text-zinc-500">
                                {t('folios.balance_due')}
                            </div>
                            <div className={`mt-2 text-2xl font-semibold font-mono tracking-tight tabular-nums ${
                                folio.balance_minor > 0 ? 'text-rose-700' : 'text-emerald-700'
                            }`}>
                                {fmt(folio.balance_minor)}
                            </div>
                        </div>
                        <p className="mt-4 text-[11px] text-zinc-500 leading-relaxed">
                            {t('folios.append_only_note')}
                        </p>
                    </div>

                    {!canPost && (
                        <div className="lg:col-span-3 rounded-lg border border-line bg-surface-muted p-4 text-xs text-zinc-600 leading-relaxed">
                            {t('folios.closed_notice')}
                        </div>
                    )}

                    {canPost && (<>
                    <ItemSaleForm folio={folio} items={catalogItems} t={t} />

                    <form onSubmit={submitAddon} className="rounded-lg border border-line bg-white p-4 flex flex-col justify-between gap-2.5">
                        <div className="text-xs font-semibold text-zinc-800">{t('folios.post_addon')}</div>
                        <div className="space-y-2">
                            <input
                                type="text"
                                placeholder={t('folio_page.charge_ph')}
                                value={addonForm.data.description}
                                onChange={(e) => addonForm.setData('description', e.target.value)}
                                className={inputCls}
                                required
                            />
                            <div className="flex items-center gap-2">
                                <input
                                    type="number"
                                    min="1"
                                    placeholder={t('folios.amount_placeholder').replace(':currency', folio.currency_code)}
                                    value={addonForm.data.amount_minor}
                                    onChange={(e) => addonForm.setData('amount_minor', e.target.value)}
                                    className={`${inputCls} font-mono`}
                                    required
                                />
                                <label className="flex items-center gap-1.5 text-[11px] text-zinc-600 whitespace-nowrap">
                                    <input
                                        type="checkbox"
                                        checked={addonForm.data.apply_taxes}
                                        onChange={(e) => addonForm.setData('apply_taxes', e.target.checked)}
                                    />
                                    {t('folio_page.plus_tax')}
                                </label>
                            </div>
                            {addonForm.data.apply_taxes && (
                                <select
                                    aria-label={t('folios.charge_category')}
                                    value={addonForm.data.category}
                                    onChange={(e) => addonForm.setData('category', e.target.value)}
                                    className={inputCls}
                                >
                                    {CHARGE_CATEGORIES.map((category) => (
                                        <option key={category} value={category}>{t(`items.categories.${category}`)}</option>
                                    ))}
                                </select>
                            )}
                        </div>
                        <button type="submit" disabled={addonForm.processing} className="w-full rounded-md bg-zinc-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-zinc-800 disabled:opacity-50">
                            {t('folio_page.post_charge')}
                        </button>
                    </form>

                    <form onSubmit={submitPayment} className="rounded-lg border border-line bg-white p-4 flex flex-col justify-between gap-2.5">
                        <div className="text-xs font-semibold text-zinc-800">{t('folios.offline_payment')}</div>
                        <div className="space-y-2">
                            <div className="flex gap-2">
                                <select
                                    aria-label={t('payments.method')}
                                    value={payForm.data.method}
                                    onChange={(e) => payForm.setData('method', e.target.value)}
                                    className="rounded-md border border-line-strong bg-white px-2 py-1.5 text-xs text-zinc-800"
                                >
                                    <PaymentMethodOptions cashOpen={hasOpenShift} t={t} />
                                </select>
                                <input
                                    type="number"
                                    min="1"
                                    placeholder={t('folio_page.amount')}
                                    value={payForm.data.amount_minor}
                                    onChange={(e) => payForm.setData('amount_minor', e.target.value)}
                                    className={`${inputCls} font-mono`}
                                    required
                                />
                            </div>
                            <input
                                type="text"
                                aria-label={referencePlaceholder(payForm.data.method, t)}
                                placeholder={referencePlaceholder(payForm.data.method, t)}
                                value={payForm.data.note}
                                onChange={(e) => payForm.setData('note', e.target.value)}
                                className={inputCls}
                                maxLength={180}
                                minLength={needsReference(payForm.data.method) ? 3 : undefined}
                                required={needsReference(payForm.data.method)}
                            />
                            {payForm.data.method === 'ota' && <p className="text-[11px] text-zinc-500">{t('payments.ota_hint')}</p>}
                        </div>
                        <button type="submit" disabled={payForm.processing} className="w-full rounded-md bg-emerald-700 px-3 py-1.5 text-xs font-medium text-white hover:bg-emerald-800 disabled:opacity-50">
                            {t('folio_page.record_payment')}
                        </button>
                    </form>

                    <form onSubmit={submitPaymentLink} className="rounded-lg border border-line bg-white p-4 flex flex-col justify-between gap-2.5">
                        <div className="text-xs font-semibold text-zinc-800">{t('folios.online_link')}</div>
                        <div className="space-y-2">
                            <select
                                value={linkForm.data.provider}
                                onChange={(e) => linkForm.setData('provider', e.target.value)}
                                className={inputCls}
                            >
                                <option value="xendit">{t('folio_page.xendit_option')}</option>
                                <option value="flywire">{t('folio_page.flywire_option')}</option>
                            </select>
                            <input
                                type="number"
                                min="1"
                                placeholder={t('folios.amount_placeholder').replace(':currency', folio.currency_code)}
                                value={linkForm.data.amount_minor}
                                onChange={(e) => linkForm.setData('amount_minor', e.target.value)}
                                className={`${inputCls} font-mono`}
                                required
                            />
                        </div>
                        <button type="submit" disabled={linkForm.processing} className="w-full rounded-md border border-zinc-900 bg-white px-3 py-1.5 text-xs font-medium text-zinc-900 hover:bg-zinc-900 hover:text-white transition-colors disabled:opacity-50">
                            {t('folio_page.generate_link')}
                        </button>
                    </form>
                    </>)}
                </div>

                {/* A credit before the stay is over is the nights still to come, paid ahead: it is
                    handed back only once the stay has ended (checked out, cancelled or no-show). */}
                {creditMinor > 0 && folio.stay_charges_complete === false && (
                    <p className="rounded-lg border border-line bg-surface-muted p-3 text-[11px] text-zinc-600 leading-relaxed" role="status">
                        {t('folios.refund_after_stay').replace(':amount', fmt(creditMinor))}
                    </p>
                )}

                {/* Guest credit: hand it back (also after check-out, e.g. a late online payment) */}
                {creditMinor > 0 && folio.stay_charges_complete !== false && (
                    <form onSubmit={submitRefund} className="rounded-lg border border-amber-200 bg-amber-50/60 p-4 space-y-2.5">
                        <div className="flex flex-wrap items-baseline justify-between gap-2">
                            <div className="text-xs font-semibold text-zinc-800">{t('folios.refund_title')}</div>
                            <div className="text-xs font-mono text-amber-800">{t('folios.refund_credit')}: {fmt(creditMinor)}</div>
                        </div>
                        <p className="text-[11px] text-zinc-600 leading-relaxed">{t('folios.refund_hint')}</p>
                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-[auto_1fr_2fr_auto]">
                            <select
                                value={refundForm.data.method}
                                onChange={(e) => refundForm.setData('method', e.target.value)}
                                className="rounded-md border border-line-strong bg-white px-2 py-1.5 text-xs text-zinc-800"
                            >
                                <option value="edc">{t('folios.refund_method_edc')}</option>
                                <option value="transfer">{t('folios.refund_method_transfer')}</option>
                                <option value="cash" disabled={!hasOpenShift}>
                                    {t('folios.refund_method_cash')} {!hasOpenShift ? `(${t('folios.refund_no_shift')})` : ''}
                                </option>
                            </select>
                            <input
                                type="number"
                                min="1"
                                max={creditMinor}
                                value={refundForm.data.amount_minor}
                                onChange={(e) => refundForm.setData('amount_minor', e.target.value)}
                                className={`${inputCls} font-mono`}
                                required
                            />
                            <input
                                type="text"
                                placeholder={t('folios.refund_note')}
                                value={refundForm.data.note}
                                onChange={(e) => refundForm.setData('note', e.target.value)}
                                className={inputCls}
                                required
                                minLength={3}
                                maxLength={150}
                            />
                            <button type="submit" disabled={refundForm.processing} className="rounded-md bg-zinc-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-zinc-800 disabled:opacity-50">
                                {t('folios.refund_submit')}
                            </button>
                        </div>
                        {(refundForm.errors.amount_minor || refundForm.errors.note) && (
                            <p className="text-xs text-rose-700">{refundForm.errors.amount_minor || refundForm.errors.note}</p>
                        )}
                    </form>
                )}

                {/* Card hold: the guest authorizes an amount on their card; finance captures or releases it later. */}
                {canRequestHold && (
                    <form onSubmit={submitHold} className="rounded-lg border border-line bg-white p-4 space-y-2.5">
                        <div className="text-xs font-semibold text-zinc-800">{t('folios.hold_title')}</div>
                        <p className="text-[11px] text-zinc-500 leading-relaxed">{t('folios.hold_hint')}</p>
                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-[1fr_auto_auto]">
                            <input
                                type="number"
                                min="1"
                                value={holdForm.data.amount_minor}
                                onChange={(e) => holdForm.setData('amount_minor', e.target.value)}
                                className="rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs font-mono"
                                required
                            />
                            <select
                                value={holdForm.data.purpose}
                                onChange={(e) => holdForm.setData('purpose', e.target.value)}
                                className="rounded-md border border-line-strong bg-white px-2 py-1.5 text-xs text-zinc-800"
                            >
                                <option value="deposit">{t('folios.hold_purpose_deposit')}</option>
                                <option value="guarantee">{t('folios.hold_purpose_guarantee')}</option>
                                <option value="incidentals">{t('folios.hold_purpose_incidentals')}</option>
                            </select>
                            <button type="submit" disabled={holdForm.processing} className="rounded-md bg-zinc-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-zinc-800 disabled:opacity-50">
                                {t('folios.hold_request')}
                            </button>
                        </div>
                        {holdForm.errors.amount_minor && <p className="text-xs text-rose-700">{holdForm.errors.amount_minor}</p>}
                    </form>
                )}

                {/* Online Payment Links Table */}
                {paymentLinks.length > 0 && (
                    <div className="overflow-x-auto rounded-lg border border-line bg-white">
                        <div className="border-b border-line-soft px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-zinc-700">
                            {t('folio_page.online_links')}
                        </div>
                        {(errors.payment_link || errors.card_hold || errors.amount_minor) && (
                            <p className="border-b border-line-soft bg-rose-50 px-4 py-2 text-xs text-rose-700">{errors.payment_link || errors.card_hold || errors.amount_minor}</p>
                        )}
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-line-soft bg-surface-muted text-[11px] font-medium text-zinc-500">
                                <tr>
                                    <th className="px-4 py-2">{t('folio_page.provider')}</th>
                                    <th className="px-4 py-2">{t('folio_page.reference')}</th>
                                    <th className="px-4 py-2 text-right">{t('folio_page.amount_col')}</th>
                                    <th className="px-4 py-2">{t('folio_page.status')}</th>
                                    <th className="px-4 py-2 text-right">{t('folio_page.checkout')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-line-soft">
                                {paymentLinks.map((tx) => (
                                    <tr key={tx.id} className="hover:bg-surface-muted">
                                        <td className="px-4 py-2 uppercase font-semibold text-[11px] text-zinc-700">{tx.provider}</td>
                                        <td className="px-4 py-2 font-mono text-[11px] text-zinc-700">
                                            {tx.external_reference}
                                            {tx.is_hold && (
                                                <div className="mt-0.5 font-sans text-[10px] uppercase tracking-wide text-zinc-500">
                                                    {t('folios.hold_badge')} · {t(`folios.hold_purpose_${['guarantee', 'incidentals'].includes(tx.purpose) ? tx.purpose : 'deposit'}`)}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-4 py-2 text-right font-mono tabular-nums text-zinc-900">
                                            {formatMoney(tx.amount_minor, tx.currency)}
                                            {tx.is_hold && tx.captured_amount_minor > 0 && (
                                                <div className="text-[10px] text-zinc-500">{t('folios.hold_captured')}: {formatMoney(tx.captured_amount_minor, tx.currency)}</div>
                                            )}
                                            {tx.is_hold && tx.status === 'authorized' && tx.authorization_expires_at && (
                                                <div className={`text-[10px] ${tx.expires_soon ? 'font-semibold text-amber-700' : 'text-zinc-500'}`}>
                                                    {tx.expires_soon ? t('folios.hold_expires_soon') : t('folios.hold_expires')}: {new Date(tx.authorization_expires_at).toLocaleString('id-ID')}
                                                </div>
                                            )}
                                        </td>
                                        <td className="px-4 py-2">
                                            <span className={`inline-flex items-center gap-1.5 rounded-md border px-2 py-0.5 text-[11px] font-medium ${
                                                tx.status === 'paid'
                                                    ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                    : tx.status === 'pending'
                                                        ? 'bg-amber-50 text-amber-800 border-amber-200'
                                                        : 'bg-zinc-50 text-zinc-500 border-zinc-200'
                                            }`}>
                                                <span className={`w-1.5 h-1.5 rounded-full ${tx.status === 'paid' ? 'bg-emerald-500' : tx.status === 'pending' ? 'bg-amber-500' : 'bg-zinc-400'}`} />
                                                {statusLabel('payment', tx.status)}
                                            </span>
                                        </td>
                                        <td className="px-4 py-2 text-right">
                                            {cancellingLink === tx.id ? (
                                                <div className="inline-flex flex-col items-end gap-1.5">
                                                    <span className="text-[11px] text-zinc-600">{t('folios.cancel_link_confirm')}</span>
                                                    <span className="inline-flex gap-1.5">
                                                        <button type="button" onClick={() => setCancellingLink(null)} className="px-2 py-0.5 rounded border border-line-strong text-[11px] text-zinc-700 hover:bg-zinc-50">
                                                            {t('folios.cancel_link_no')}
                                                        </button>
                                                        <button type="button" onClick={() => cancelLink(tx)} className="px-2 py-0.5 rounded bg-rose-700 text-[11px] font-medium text-white hover:bg-rose-800">
                                                            {t('folios.cancel_link_yes')}
                                                        </button>
                                                    </span>
                                                </div>
                                            ) : (
                                                <span className="inline-flex items-center gap-3">
                                                    {/* Only an open link may be handed to a guest; canceled or expired ones lead nowhere. */}
                                                    {tx.checkout_url && tx.status === 'pending' ? (
                                                        <a href={tx.checkout_url} target="_blank" rel="noreferrer" className="text-zinc-800 underline decoration-zinc-300 hover:decoration-zinc-900 font-medium">
                                                            {t('folio_page.open_checkout')} ↗
                                                        </a>
                                                    ) : '-'}
                                                    {tx.can_cancel && (
                                                        <button type="button" onClick={() => setCancellingLink(tx.id)} className="text-[11px] font-medium text-rose-700 hover:text-rose-900">
                                                            {t('folios.cancel_link')}
                                                        </button>
                                                    )}
                                                    {(tx.can_capture || tx.can_release || tx.refundable_minor > 0) && (
                                                        <OnlinePaymentActions tx={tx} folioId={folio.id} t={t} />
                                                    )}
                                                </span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {/* Folio Ledger Table */}
                <div className="overflow-x-auto rounded-lg border border-line bg-white">
                    <div className="border-b border-line-soft px-4 py-2.5 flex items-center justify-between">
                        <span className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('folios.ledger_entries')}</span>
                        <span className="font-mono text-[11px] text-zinc-400 tabular-nums">{entries.length} {t('folio_page.entries')}</span>
                    </div>
                    <table className="w-full text-left text-xs">
                        <thead className="border-b border-line-soft bg-surface-muted text-[11px] font-medium text-zinc-500">
                            <tr>
                                <th className="px-4 py-2.5">{t('folio_page.date')}</th>
                                <th className="px-4 py-2.5">{t('folio_page.type')}</th>
                                <th className="px-4 py-2.5">{t('folio_page.description')}</th>
                                <th className="px-4 py-2.5 text-right">{t('folio_page.amount_col')}</th>
                                <th className="px-4 py-2.5 text-right">{t('folio_page.actions')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line-soft">
                            {entries.length === 0 && (
                                <tr>
                                    <td colSpan="5" className="px-4 py-8 text-center text-zinc-400">
                                        {t('folio_page.no_entries')}
                                    </td>
                                </tr>
                            )}
                            {entries.map((e) => (
                                <React.Fragment key={e.id}>
                                <tr className="hover:bg-surface-muted">
                                    <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-600 whitespace-nowrap tabular-nums">
                                        {e.business_date}
                                    </td>
                                    <td className="px-4 py-2.5 whitespace-nowrap">
                                        <span className="rounded-md border border-line bg-surface-muted px-2 py-0.5 font-mono text-[10px] font-medium uppercase text-zinc-700">
                                            {entryTypeLabel(e.entry_type)}
                                        </span>
                                    </td>
                                    <td className="px-4 py-2.5">
                                        <div className="text-zinc-900">{e.description}</div>
                                        {e.reason && <div className="text-[11px] text-zinc-400 mt-0.5">{t('folio_page.reason')} {e.reason}</div>}
                                    </td>
                                    <td className={`px-4 py-2.5 text-right font-mono font-medium whitespace-nowrap tabular-nums ${
                                        e.amount_minor < 0 ? 'text-emerald-700' : 'text-zinc-900'
                                    }`}>
                                        {fmt(e.amount_minor)}
                                    </td>
                                    <td className="px-4 py-2.5 text-right">
                                        <div className="flex flex-wrap items-center justify-end gap-2">
                                            {canPost && (otherFolios.length > 0 || houseAccountFolios.length > 0) && e.amount_minor > 0 && e.entry_type !== 'reversal'
                                                && !e.moved && !reversedIds.has(e.id)
                                                && !(['service_charge', 'tax'].includes(e.entry_type) && e.parent_entry_id) && (
                                                <div className="flex items-center gap-1">
                                                    <select
                                                        value={transferTarget[e.id] || ''}
                                                        onChange={(ev) => setTransferTarget({ ...transferTarget, [e.id]: ev.target.value })}
                                                        className="rounded-md border border-line-strong bg-white px-1.5 py-1 text-[11px]"
                                                    >
                                                        <option value="">{t('folio_page.transfer_to')}</option>
                                                        {otherFolios.map((of) => (
                                                            <option key={of.id} value={of.id}>{of.folio_number}</option>
                                                        ))}
                                                        {houseAccountFolios.length > 0 && (
                                                            <optgroup label={t('house_accounts.title')}>
                                                                {houseAccountFolios.map((ha) => (
                                                                    <option key={ha.id} value={ha.id}>{ha.name}</option>
                                                                ))}
                                                            </optgroup>
                                                        )}
                                                    </select>
                                                    <button
                                                        type="button"
                                                        onClick={() => transferEntry(e.id)}
                                                        className="rounded-md border border-line-strong bg-white px-2 py-1 text-[11px] font-medium text-zinc-700 hover:bg-zinc-100"
                                                    >
                                                        {t('folio_page.move')}
                                                    </button>
                                                </div>
                                            )}
                                            {canPost && e.discountable_minor > 0 && (
                                                <button
                                                    type="button"
                                                    onClick={() => setDiscountFor(discountFor === e.id ? null : e.id)}
                                                    className="rounded-md border border-line-strong bg-white px-2 py-1 text-[11px] font-medium text-zinc-700 hover:bg-zinc-100"
                                                >
                                                    {discountFor === e.id ? t('folios.discount_cancel') : t('folios.discount')}
                                                </button>
                                            )}
                                            {e.entry_type !== 'reversal' && !e.reversed_entry_id && !discountCutIds.has(e.id) && !reversedIds.has(e.id)
                                                && !e.moved && !(e.entry_type === 'transfer_in' && e.parent_entry_id) && (
                                                <div className="flex items-center gap-1">
                                                    <input
                                                        type="text"
                                                        placeholder={t('folio_page.reversal_reason')}
                                                        value={reverseReason[e.id] || ''}
                                                        onChange={(ev) => setReverseReason({ ...reverseReason, [e.id]: ev.target.value })}
                                                        className="w-28 rounded-md border border-line-strong px-2 py-1 text-[11px] focus:outline-none focus:border-zinc-900"
                                                    />
                                                    <button
                                                        type="button"
                                                        onClick={() => reverseEntry(e.id)}
                                                        className="rounded-md border border-rose-200 bg-rose-50 px-2 py-1 text-[11px] font-medium text-rose-700 hover:bg-rose-100"
                                                    >
                                                        {t('folio_page.reverse')}
                                                    </button>
                                                </div>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                                {discountFor === e.id && e.discountable_minor > 0 && (
                                    <DiscountRow entry={e} currency={folio.currency_code} onDone={() => setDiscountFor(null)} t={t} />
                                )}
                                </React.Fragment>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}
