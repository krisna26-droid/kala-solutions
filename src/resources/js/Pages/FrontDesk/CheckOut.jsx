import React, { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, useI18n } from '../../i18n';
import PaymentMethodOptions, { needsReference, referencePlaceholder } from '../../Components/PaymentMethodOptions';

const card = 'bg-white rounded-lg border border-line p-5';
const title = 'text-xs font-semibold uppercase tracking-wider text-zinc-700 mb-3';
const inputCls = 'w-full px-2.5 py-1.5 rounded-md border border-line-strong bg-white text-xs focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[11px] text-zinc-500 mb-1';

function PaymentForm({ reservationId, folio, cashShiftOpen, currency, t }) {
    const form = useForm({ folio_id: folio.id, method: cashShiftOpen ? 'cash' : 'edc', amount_minor: folio.balance_minor, note: '' });
    const submit = (e) => {
        e.preventDefault();
        form.post(`/reservations/${reservationId}/check-out/payments`, { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="mt-2 grid grid-cols-1 sm:grid-cols-4 gap-2 items-end">
            <div>
                <label htmlFor={`m_${folio.id}`} className={labelCls}>{t('check_out.method')}</label>
                <select id={`m_${folio.id}`} value={form.data.method} onChange={(e) => form.setData('method', e.target.value)} className={inputCls}>
                    <PaymentMethodOptions cashOpen={cashShiftOpen} t={t} />
                </select>
            </div>
            <div>
                <label htmlFor={`a_${folio.id}`} className={labelCls}>{t('check_out.amount')} ({currency})</label>
                <input id={`a_${folio.id}`} type="number" min="1" max={folio.balance_minor} value={form.data.amount_minor}
                    onChange={(e) => form.setData('amount_minor', e.target.value)} className={`${inputCls} font-mono`} required />
            </div>
            <div>
                <label htmlFor={`n_${folio.id}`} className={labelCls}>{needsReference(form.data.method) ? t('payments.reference') : t('check_out.note')}</label>
                <input id={`n_${folio.id}`} value={form.data.note} maxLength={180} onChange={(e) => form.setData('note', e.target.value)} className={inputCls}
                    placeholder={referencePlaceholder(form.data.method, t)} required={needsReference(form.data.method)}
                    minLength={needsReference(form.data.method) ? 3 : undefined} />
            </div>
            <button type="submit" disabled={form.processing} className="px-3 py-1.5 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-[11px] font-medium disabled:opacity-50">
                {t('check_out.take_payment')}
            </button>
            {(form.errors.payment || form.errors.amount_minor) && (
                <p className="sm:col-span-4 text-[11px] text-rose-600" role="alert">{form.errors.payment || form.errors.amount_minor}</p>
            )}
        </form>
    );
}

/** One card held for this stay: charge the bill to it (up to what the folio owes) or release it. */
function HeldCard({ reservationId, hold, currency, t }) {
    const capture = useForm({ amount_minor: hold.max_capture_minor });
    const release = useForm({});
    const base = `/reservations/${reservationId}/check-out/card-holds/${hold.id}`;
    const money = (minor) => formatMoney(minor, hold.currency || currency);

    const doRelease = () => {
        if (!window.confirm(t('check_out.hold_release_confirm').replace(':amount', money(hold.authorized_amount_minor)))) return;
        release.post(`${base}/release`, { preserveScroll: true });
    };

    if (hold.status === 'pending') {
        return (
            <li className="text-xs">
                <span className="font-mono text-[11px] text-zinc-500">{hold.reference}</span>
                <p className="mt-0.5 text-[11px] text-amber-700">{t('check_out.hold_pending').replace(':amount', money(hold.amount_minor))}</p>
            </li>
        );
    }

    if (hold.expired) {
        return (
            <li className="text-xs">
                <span className="font-mono text-[11px] text-zinc-500">{hold.reference}</span>
                <p className="mt-0.5 text-[11px] text-zinc-500">{t('check_out.hold_expired')}</p>
            </li>
        );
    }

    return (
        <li className="text-xs">
            <div className="flex flex-wrap items-center gap-2">
                <span className="px-2 py-0.5 rounded-md border border-emerald-200 bg-emerald-50 text-emerald-800 text-[11px] font-medium">{t('check_out.hold_authorized')}</span>
                <span className="font-mono text-zinc-900">{money(hold.authorized_amount_minor)}</span>
                <span className="font-mono text-[11px] text-zinc-500">{hold.reference}</span>
                {hold.authorization_expires_at && (
                    <span className="text-[11px] text-zinc-500">{t('check_out.hold_valid_until').replace(':date', hold.authorization_expires_at.slice(0, 10))}</span>
                )}
            </div>
            <div className="mt-2 flex flex-wrap items-end gap-2">
                {hold.can_capture && (
                    <form
                        onSubmit={(e) => { e.preventDefault(); capture.post(`${base}/capture`, { preserveScroll: true }); }}
                        className="flex flex-wrap items-end gap-2"
                    >
                        <div className="w-44">
                            <label htmlFor={`hold_${hold.id}`} className={labelCls}>{t('check_out.hold_capture_amount')} ({currency})</label>
                            <input id={`hold_${hold.id}`} type="number" min="1" max={hold.max_capture_minor} value={capture.data.amount_minor}
                                onChange={(e) => capture.setData('amount_minor', e.target.value)} className={`${inputCls} font-mono`} required />
                        </div>
                        <button type="submit" disabled={capture.processing || release.processing}
                            className="px-3 py-1.5 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-[11px] font-medium disabled:opacity-50">
                            {t('check_out.hold_capture')}
                        </button>
                    </form>
                )}
                <button type="button" onClick={doRelease} disabled={capture.processing || release.processing}
                    className="px-3 py-1.5 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-[11px] font-medium disabled:opacity-50">
                    {t('check_out.hold_release')}
                </button>
            </div>
            <p className="mt-1 text-[11px] text-zinc-500">{hold.can_capture ? t('check_out.hold_capture_hint') : t('check_out.hold_nothing_owed')}</p>
            {(capture.errors.amount_minor || capture.errors.card_hold || release.errors.card_hold) && (
                <p className="mt-1 text-[11px] text-rose-600" role="alert">{capture.errors.amount_minor || capture.errors.card_hold || release.errors.card_hold}</p>
            )}
        </li>
    );
}

/** Minibar and other extras at the catalog price (C4.1): front desk picks item and quantity only. */
function ExtrasForm({ reservationId, folios, items, currency, t }) {
    const openFolios = folios.filter((f) => f.status !== 'closed');
    const form = useForm({ folio_id: openFolios[0]?.id ?? '', catalog_item_id: items[0]?.id ?? '', quantity: 1 });
    const item = items.find((i) => String(i.id) === String(form.data.catalog_item_id));
    const quantity = Number(form.data.quantity) || 0;
    const categories = [...new Set(items.map((i) => i.category))];

    if (items.length === 0 || openFolios.length === 0) {
        return <p className="text-[11px] text-zinc-500">{t('check_out.extras_empty')}</p>;
    }

    const submit = (e) => {
        e.preventDefault();
        form.post(`/reservations/${reservationId}/check-out/items`, { preserveScroll: true, onSuccess: () => form.setData('quantity', 1) });
    };
    const error = form.errors.catalog_item_id || form.errors.quantity || form.errors.folio_id || form.errors.status;

    return (
        <form onSubmit={submit} className="flex flex-wrap items-end gap-2">
            <div className="min-w-[14rem] flex-1">
                <label htmlFor="extra_item" className={labelCls}>{t('check_out.extras_item')}</label>
                <select id="extra_item" value={form.data.catalog_item_id} onChange={(e) => form.setData('catalog_item_id', e.target.value)} className={inputCls}>
                    {categories.map((category) => (
                        <optgroup key={category} label={t(`items.categories.${category}`)}>
                            {items.filter((i) => i.category === category).map((i) => (
                                <option key={i.id} value={i.id}>{i.name} · {formatMoney(i.price_minor, currency)}</option>
                            ))}
                        </optgroup>
                    ))}
                </select>
            </div>
            <div className="w-20">
                <label htmlFor="extra_qty" className={labelCls}>{t('folios.quantity')}</label>
                <input id="extra_qty" type="number" min="1" max="999" required value={form.data.quantity}
                    onChange={(e) => form.setData('quantity', e.target.value)} className={`${inputCls} font-mono`} />
            </div>
            {openFolios.length > 1 && (
                <div className="w-40">
                    <label htmlFor="extra_folio" className={labelCls}>{t('check_out.extras_folio')}</label>
                    <select id="extra_folio" value={form.data.folio_id} onChange={(e) => form.setData('folio_id', e.target.value)} className={inputCls}>
                        {openFolios.map((f) => (
                            <option key={f.id} value={f.id}>
                                {f.room_number ? t('reservation_detail.room_folio').replace(':room', f.room_number) : t('reservation_detail.master_folio')}
                            </option>
                        ))}
                    </select>
                </div>
            )}
            <span className="pb-1.5 font-mono text-xs text-zinc-900">{formatMoney(item ? item.price_minor * quantity : 0, currency)}</span>
            <button type="submit" disabled={form.processing || !item || quantity < 1}
                className="px-3 py-1.5 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-[11px] font-medium disabled:opacity-50">
                {t('check_out.extras_add')}
            </button>
            <p className="w-full text-[11px] text-zinc-500">{item?.apply_taxes ? t('folios.item_plus_tax') : t('folios.item_no_tax')}</p>
            {error && <p className="w-full text-[11px] text-rose-600" role="alert">{error}</p>}
        </form>
    );
}

export default function CheckOut({ business_date, reservation, guest, early_departure, arrived_today, folios, balance_minor, cash_shift_open, card_holds = [], catalog_items = [], late_check_out = null }) {
    const { t } = useI18n();
    const currency = reservation.currency_code || 'IDR';
    const lateFee = useForm({ amount_minor: late_check_out?.fee_minor ? String(late_check_out.fee_minor) : '' });
    const [confirmEarly, setConfirmEarly] = useState(false);
    const [emailReceipt, setEmailReceipt] = useState(Boolean(guest.email));
    const [processing, setProcessing] = useState(false);

    const settled = balance_minor === 0;
    const cardStillHeld = card_holds.some((hold) => hold.can_release);
    const canCheckOut = settled && !cardStillHeld && (!early_departure || (confirmEarly && !arrived_today));

    const checkOut = () => {
        setProcessing(true);
        router.post(
            `/reservations/${reservation.id}/check-out`,
            { early_departure: early_departure && confirmEarly, email_receipt: emailReceipt },
            { onFinish: () => setProcessing(false) },
        );
    };

    return (
        <AppLayout title={`${t('check_out.title')} · ${reservation.confirmation_code}`}>
            <div className="max-w-3xl space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <Link href="/front-desk" className="text-xs text-zinc-500 hover:text-zinc-900">&larr; {t('front_desk.title')}</Link>
                        <h1 className="mt-1 text-sm font-semibold text-zinc-900">
                            {guest.full_name}
                            <span className="ml-2 font-mono text-xs text-zinc-500">{reservation.confirmation_code}</span>
                        </h1>
                        <p className="text-[11px] text-zinc-500">
                            {reservation.check_in_date} &rarr; {reservation.check_out_date}
                            {reservation.group_name && ` · ${reservation.group_name}`}
                        </p>
                    </div>
                    <span className="text-[11px] text-zinc-500">{t('front_desk.business_date')}: <span className="font-mono">{business_date}</span></span>
                </div>

                {early_departure && (
                    <div className="px-4 py-3 rounded-lg border border-amber-200 bg-amber-50 text-xs text-amber-900">
                        {arrived_today
                            ? t('check_out.arrived_today')
                            : t('check_out.early_notice').replace(':date', reservation.check_out_date)}
                    </div>
                )}

                {card_holds.length > 0 && (
                    <section className={card}>
                        <h2 className={title}>{t('check_out.held_cards')}</h2>
                        <ul className="space-y-4">
                            {card_holds.map((hold) => (
                                <HeldCard key={`${hold.id}-${hold.status}-${hold.max_capture_minor}`} reservationId={reservation.id} hold={hold} currency={currency} t={t} />
                            ))}
                        </ul>
                    </section>
                )}

                <section className={card}>
                    <h2 className={title}>{t('check_out.extras')}</h2>
                    <ExtrasForm reservationId={reservation.id} folios={folios} items={catalog_items} currency={currency} t={t} />
                </section>

                <section className={card}>
                    <h2 className={title}>{t('reservation_detail.folios')}</h2>
                    <ul className="space-y-4">
                        {folios.map((folio) => (
                            <li key={folio.id} className="pb-3 border-b border-surface-hover last:border-0 last:pb-0">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <div className="font-mono text-xs text-zinc-900">{folio.folio_number}</div>
                                        <div className="text-[11px] text-zinc-500">
                                            {folio.room_number ? t('reservation_detail.room_folio').replace(':room', folio.room_number) : t('reservation_detail.master_folio')}
                                        </div>
                                    </div>
                                    <div className="flex items-center gap-4 text-xs font-mono">
                                        <span className="text-zinc-500">{t('check_out.charges')} {formatMoney(folio.charges_minor, currency)}</span>
                                        <span className="text-zinc-500">{t('check_out.paid')} {formatMoney(folio.payments_minor, currency)}</span>
                                        <span className={folio.balance_minor > 0 ? 'text-rose-700 font-semibold' : 'text-emerald-700 font-semibold'}>
                                            {formatMoney(folio.balance_minor, currency)}
                                        </span>
                                        <a href={`/reservations/${reservation.id}/folios/${folio.id}/receipt`} target="_blank" rel="noreferrer"
                                            className="font-sans text-[11px] text-zinc-700 underline underline-offset-2">{t('check_out.receipt')}</a>
                                    </div>
                                </div>
                                {folio.balance_minor > 0 && (
                                    <PaymentForm key={`${folio.id}-${folio.balance_minor}`} reservationId={reservation.id} folio={folio} cashShiftOpen={cash_shift_open} currency={currency} t={t} />
                                )}
                                {folio.balance_minor < 0 && <p className="mt-1 text-[11px] text-amber-700">{t('check_out.credit_balance')}</p>}
                            </li>
                        ))}
                    </ul>
                </section>

                <section className={card}>
                    <h2 className={title}>{t('check_out.late_fee')}</h2>
                    <form
                        onSubmit={(e) => { e.preventDefault(); lateFee.post(`/reservations/${reservation.id}/check-out/late-fee`, { preserveScroll: true, onSuccess: () => lateFee.reset() }); }}
                        className="flex flex-wrap items-end gap-2"
                    >
                        <div className="w-48">
                            <label htmlFor="late_amount" className={labelCls}>{t('check_out.amount')} ({currency})</label>
                            <input id="late_amount" type="number" min="1" value={lateFee.data.amount_minor}
                                onChange={(e) => lateFee.setData('amount_minor', e.target.value)} className={`${inputCls} font-mono`} required />
                        </div>
                        <button type="submit" disabled={lateFee.processing} className="px-3 py-1.5 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-[11px] font-medium">
                            {t('check_out.add_late_fee')}
                        </button>
                        <p className="w-full text-[11px] text-zinc-500">{t('check_out.late_fee_hint')}</p>
                        {late_check_out && (
                            <p className="w-full text-[11px] text-zinc-500">
                                {late_check_out.until
                                    ? t('check_out.late_rule').replace(':check_out', late_check_out.check_out_time).replace(':until', late_check_out.until)
                                    : t('check_out.late_rule_none').replace(':check_out', late_check_out.check_out_time)}
                            </p>
                        )}
                    </form>
                </section>

                <section className={card}>
                    <h2 className={title}>{t('check_out.finish')}</h2>
                    <div className="space-y-2 text-xs">
                        <div className={settled ? 'text-emerald-700' : 'text-rose-700'}>
                            {settled ? t('check_out.all_settled') : t('check_out.outstanding').replace(':amount', formatMoney(balance_minor, currency))}
                        </div>
                        {cardStillHeld && <div className="text-rose-700">{t('check_out.hold_blocks')}</div>}
                        {early_departure && !arrived_today && (
                            <label className="flex items-center gap-2">
                                <input type="checkbox" checked={confirmEarly} onChange={(e) => setConfirmEarly(e.target.checked)} />
                                {t('check_out.confirm_early').replace(':date', business_date)}
                            </label>
                        )}
                        <label className="flex items-center gap-2">
                            <input type="checkbox" checked={emailReceipt} disabled={!guest.email} onChange={(e) => setEmailReceipt(e.target.checked)} />
                            {guest.email ? t('check_out.email_receipt').replace(':email', guest.email) : t('check_out.no_email')}
                        </label>
                        <button type="button" onClick={checkOut} disabled={!canCheckOut || processing}
                            className="mt-1 px-4 py-2 rounded-md bg-amber-600 hover:bg-amber-700 text-white text-xs font-medium disabled:opacity-50">
                            {t('check_out.confirm')}
                        </button>
                    </div>
                </section>
            </div>
        </AppLayout>
    );
}
