import React, { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Circle, CircleAlert, CircleCheck, Clock, CreditCard, LogOut, ReceiptText, ShoppingBasket, Wallet } from 'lucide-react';
import AppLayout from '../../Layouts/AppLayout';
import Avatar from '../../Components/ui/Avatar';
import Pill from '../../Components/ui/Pill';
import { formatDate, formatStay } from '../../lib/dates';
import { formatMoney, useI18n } from '../../i18n';
import PaymentMethodOptions, { needsReference, referencePlaceholder } from '../../Components/PaymentMethodOptions';

const card = 'bg-white rounded-card border border-line p-5';
const inputCls = 'w-full px-3 py-2 rounded-lg border border-line-strong bg-white text-[13px] text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[12px] text-zinc-500 mb-1';
const darkBtn = 'px-3 py-2 rounded-lg bg-zinc-900 hover:bg-zinc-800 text-white text-[13px] font-medium whitespace-nowrap disabled:opacity-50';
const ghostBtn = 'px-3 py-2 rounded-lg border border-line-strong bg-white hover:bg-surface-hover text-[13px] font-medium text-zinc-700 whitespace-nowrap disabled:opacity-50';

function CardTitle({ icon: Icon, children, aside }) {
    return (
        <div className="mb-4 flex flex-wrap items-center gap-2">
            <Icon aria-hidden="true" className="w-4 h-4 text-zinc-400" />
            <h2 className="text-sm font-semibold text-zinc-900">{children}</h2>
            {aside && <span className="ml-auto">{aside}</span>}
        </div>
    );
}

function PaymentForm({ reservationId, folio, cashShiftOpen, currency, t }) {
    const form = useForm({ folio_id: folio.id, method: cashShiftOpen ? 'cash' : 'edc', amount_minor: folio.balance_minor, note: '' });
    const submit = (e) => {
        e.preventDefault();
        form.post(`/reservations/${reservationId}/check-out/payments`, { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1.4fr)_auto] items-end">
            <div>
                <label htmlFor={`m_${folio.id}`} className={labelCls}>{t('check_out.method')}</label>
                <select id={`m_${folio.id}`} value={form.data.method} onChange={(e) => form.setData('method', e.target.value)} className={inputCls}>
                    <PaymentMethodOptions cashOpen={cashShiftOpen} t={t} />
                </select>
            </div>
            <div>
                <label htmlFor={`a_${folio.id}`} className={labelCls}>{t('check_out.amount')} ({currency})</label>
                <input id={`a_${folio.id}`} type="number" min="1" max={folio.balance_minor} value={form.data.amount_minor}
                    onChange={(e) => form.setData('amount_minor', e.target.value)} className={`${inputCls} tabular-nums`} required />
            </div>
            <div>
                <label htmlFor={`n_${folio.id}`} className={labelCls}>{needsReference(form.data.method) ? t('payments.reference') : t('check_out.note')}</label>
                <input id={`n_${folio.id}`} value={form.data.note} maxLength={180} onChange={(e) => form.setData('note', e.target.value)} className={inputCls}
                    placeholder={referencePlaceholder(form.data.method, t)} required={needsReference(form.data.method)}
                    minLength={needsReference(form.data.method) ? 3 : undefined} />
            </div>
            <button type="submit" disabled={form.processing} className={darkBtn}>
                {t('check_out.take_payment')}
            </button>
            {(form.errors.payment || form.errors.amount_minor) && (
                <p className="sm:col-span-4 text-[12px] text-rose-600" role="alert">{form.errors.payment || form.errors.amount_minor}</p>
            )}
        </form>
    );
}

/** One card held for this stay: charge the bill to it (up to what the folio owes) or release it. */
function HeldCard({ reservationId, hold, currency, t, locale }) {
    const capture = useForm({ amount_minor: hold.max_capture_minor });
    const release = useForm({});
    const base = `/reservations/${reservationId}/check-out/card-holds/${hold.id}`;
    const money = (minor) => formatMoney(minor, hold.currency || currency);

    const doRelease = () => {
        if (!window.confirm(t('check_out.hold_release_confirm').replace(':amount', money(hold.authorized_amount_minor)))) return;
        release.post(`${base}/release`, { preserveScroll: true });
    };

    if (hold.status === 'pending' || hold.expired) {
        return (
            <li className="rounded-lg border border-line p-3 text-[13px]">
                <div className="flex flex-wrap items-center gap-2">
                    <Pill tone={hold.expired ? 'neutral' : 'warning'}>{hold.expired ? t('check_in.hold_status_expired') : t('check_in.hold_status_pending')}</Pill>
                    <span className="tabular-nums text-[12px] text-zinc-500">{hold.reference}</span>
                </div>
                <p className={`mt-1.5 text-[12px] leading-relaxed ${hold.expired ? 'text-zinc-500' : 'text-amber-700'}`}>
                    {hold.expired ? t('check_out.hold_expired') : t('check_out.hold_pending').replace(':amount', money(hold.amount_minor))}
                </p>
            </li>
        );
    }

    return (
        <li className="rounded-lg border border-line p-3 text-[13px]">
            <div className="flex flex-wrap items-center gap-2">
                <Pill tone="success">{t('check_out.hold_authorized')}</Pill>
                <span className="tabular-nums font-semibold text-zinc-900">{money(hold.authorized_amount_minor)}</span>
                <span className="tabular-nums text-[12px] text-zinc-500">{hold.reference}</span>
                {hold.authorization_expires_at && (
                    <span className="text-[12px] text-zinc-500">{t('check_out.hold_valid_until').replace(':date', formatDate(hold.authorization_expires_at.slice(0, 10), locale))}</span>
                )}
            </div>
            <div className="mt-3 flex flex-wrap items-end gap-2">
                {hold.can_capture && (
                    <form
                        onSubmit={(e) => { e.preventDefault(); capture.post(`${base}/capture`, { preserveScroll: true }); }}
                        className="flex flex-wrap items-end gap-2"
                    >
                        <div className="w-44">
                            <label htmlFor={`hold_${hold.id}`} className={labelCls}>{t('check_out.hold_capture_amount')} ({currency})</label>
                            <input id={`hold_${hold.id}`} type="number" min="1" max={hold.max_capture_minor} value={capture.data.amount_minor}
                                onChange={(e) => capture.setData('amount_minor', e.target.value)} className={`${inputCls} tabular-nums`} required />
                        </div>
                        <button type="submit" disabled={capture.processing || release.processing} className={darkBtn}>
                            {t('check_out.hold_capture')}
                        </button>
                    </form>
                )}
                <button type="button" onClick={doRelease} disabled={capture.processing || release.processing} className={ghostBtn}>
                    {t('check_out.hold_release')}
                </button>
            </div>
            <p className="mt-2 text-[12px] text-zinc-500 leading-relaxed">{hold.can_capture ? t('check_out.hold_capture_hint') : t('check_out.hold_nothing_owed')}</p>
            {(capture.errors.amount_minor || capture.errors.card_hold || release.errors.card_hold) && (
                <p className="mt-1 text-[12px] text-rose-600" role="alert">{capture.errors.amount_minor || capture.errors.card_hold || release.errors.card_hold}</p>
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
        return <p className="text-[12px] text-zinc-500">{t('check_out.extras_empty')}</p>;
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
                    onChange={(e) => form.setData('quantity', e.target.value)} className={`${inputCls} tabular-nums`} />
            </div>
            {openFolios.length > 1 && (
                <div className="w-44">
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
            <span className="pb-2 tabular-nums text-[13px] font-semibold text-zinc-900">{formatMoney(item ? item.price_minor * quantity : 0, currency)}</span>
            <button type="submit" disabled={form.processing || !item || quantity < 1} className={darkBtn}>
                {t('check_out.extras_add')}
            </button>
            <p className="w-full text-[12px] text-zinc-500">{item?.apply_taxes ? t('folios.item_plus_tax') : t('folios.item_no_tax')}</p>
            {error && <p className="w-full text-[12px] text-rose-600" role="alert">{error}</p>}
        </form>
    );
}

/** One line of the readiness list: ticked, or still to do before the guest can leave. */
function ReadyItem({ state, children }) {
    const Icon = state === 'done' ? CircleCheck : state === 'todo' ? CircleAlert : Circle;
    const tone = state === 'done' ? 'text-emerald-600' : state === 'todo' ? 'text-rose-600' : 'text-zinc-400';

    return (
        <li className="flex items-start gap-2 text-[13px] text-zinc-700">
            <Icon aria-hidden="true" className={`w-4 h-4 mt-0.5 shrink-0 ${tone}`} strokeWidth={2} />
            <span>{children}</span>
        </li>
    );
}

export default function CheckOut({ business_date, reservation, guest, early_departure, arrived_today, folios, balance_minor, cash_shift_open, card_holds = [], catalog_items = [], late_check_out = null }) {
    const { t, locale } = useI18n();
    const currency = reservation.currency_code || 'IDR';
    const fmt = (minor) => formatMoney(minor, currency);
    const lateFee = useForm({ amount_minor: late_check_out?.fee_minor ? String(late_check_out.fee_minor) : '' });
    const [confirmEarly, setConfirmEarly] = useState(false);
    const [emailReceipt, setEmailReceipt] = useState(Boolean(guest.email));
    const [processing, setProcessing] = useState(false);

    const settled = balance_minor === 0;
    const cardStillHeld = card_holds.some((hold) => hold.can_release);
    const canCheckOut = settled && !cardStillHeld && (!early_departure || (confirmEarly && !arrived_today));
    const totalCharges = folios.reduce((sum, f) => sum + f.charges_minor, 0);
    const totalPaid = folios.reduce((sum, f) => sum + f.payments_minor, 0);
    const balanceTone = balance_minor > 0 ? 'text-rose-700' : balance_minor < 0 ? 'text-sky-800' : 'text-emerald-700';

    const checkOut = () => {
        setProcessing(true);
        router.post(
            `/reservations/${reservation.id}/check-out`,
            { early_departure: early_departure && confirmEarly, email_receipt: emailReceipt },
            { onFinish: () => setProcessing(false) },
        );
    };

    const folioPill = (folio) => {
        if (folio.balance_minor > 0) return <Pill tone="danger">{t('reservations_v2.owed')}</Pill>;
        if (folio.balance_minor < 0) return <Pill tone="info">{t('front_desk.credit')}</Pill>;
        return <Pill tone="success">{t('check_out_v2.folio_settled')}</Pill>;
    };

    return (
        <AppLayout title={`${t('check_out.title')} · ${reservation.confirmation_code}`}>
            <div className="max-w-6xl space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Link href="/front-desk" className="inline-flex items-center gap-1.5 text-[13px] text-zinc-500 hover:text-zinc-900">
                        <ArrowLeft aria-hidden="true" className="w-4 h-4" /> {t('front_desk.title')}
                    </Link>
                    <span className="text-[12px] text-zinc-500">
                        {t('front_desk.business_date')}: <span className="tabular-nums font-medium text-zinc-700">{formatDate(business_date, locale)}</span>
                    </span>
                </div>

                {early_departure && (
                    <div className="px-4 py-3 rounded-lg border border-amber-200 bg-amber-50 text-[13px] text-amber-900" role="status">
                        {arrived_today
                            ? t('check_out.arrived_today')
                            : t('check_out.early_notice').replace(':date', formatDate(reservation.check_out_date, locale))}
                    </div>
                )}

                <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_20rem] items-start">
                    <div className="space-y-4 min-w-0">
                        <section className={card}>
                            <CardTitle icon={Wallet}>{t('check_out_v2.folios_title')}</CardTitle>
                            <ul className="divide-y divide-line-soft">
                                {folios.map((folio) => (
                                    <li key={folio.id} className="py-4 first:pt-0 last:pb-0">
                                        <div className="flex flex-wrap items-start justify-between gap-3">
                                            <div className="min-w-0">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <span className="tabular-nums text-[13px] font-semibold text-zinc-900">{folio.folio_number}</span>
                                                    {folioPill(folio)}
                                                </div>
                                                <div className="mt-0.5 text-[12px] text-zinc-500">
                                                    {folio.room_number ? t('reservation_detail.room_folio').replace(':room', folio.room_number) : t('reservation_detail.master_folio')}
                                                </div>
                                            </div>
                                            <a href={`/reservations/${reservation.id}/folios/${folio.id}/receipt`} target="_blank" rel="noreferrer"
                                                className="inline-flex items-center gap-1.5 text-[13px] font-medium text-zinc-700 hover:text-zinc-950">
                                                <ReceiptText aria-hidden="true" className="w-4 h-4" /> {t('check_out.receipt')}
                                            </a>
                                        </div>
                                        <dl className="mt-3 grid grid-cols-3 gap-2">
                                            <div className="rounded-lg bg-surface-muted px-3 py-2">
                                                <dt className="text-[12px] text-zinc-500">{t('check_out.charges')}</dt>
                                                <dd className="tabular-nums text-[13px] font-semibold text-zinc-900">{fmt(folio.charges_minor)}</dd>
                                            </div>
                                            <div className="rounded-lg bg-surface-muted px-3 py-2">
                                                <dt className="text-[12px] text-zinc-500">{t('check_out.paid')}</dt>
                                                <dd className="tabular-nums text-[13px] font-semibold text-zinc-900">{fmt(folio.payments_minor)}</dd>
                                            </div>
                                            <div className="rounded-lg bg-surface-muted px-3 py-2">
                                                <dt className="text-[12px] text-zinc-500">{t('check_out_v2.balance')}</dt>
                                                <dd className={`tabular-nums text-[13px] font-semibold ${folio.balance_minor > 0 ? 'text-rose-700' : folio.balance_minor < 0 ? 'text-sky-800' : 'text-emerald-700'}`}>
                                                    {fmt(Math.abs(folio.balance_minor))}
                                                </dd>
                                            </div>
                                        </dl>
                                        {folio.balance_minor > 0 && (
                                            <PaymentForm key={`${folio.id}-${folio.balance_minor}`} reservationId={reservation.id} folio={folio} cashShiftOpen={cash_shift_open} currency={currency} t={t} />
                                        )}
                                        {folio.balance_minor < 0 && <p className="mt-2 text-[12px] text-sky-800">{t('check_out.credit_balance')}</p>}
                                    </li>
                                ))}
                            </ul>
                        </section>

                        {card_holds.length > 0 && (
                            <section className={card}>
                                <CardTitle icon={CreditCard}>{t('check_out.held_cards')}</CardTitle>
                                <ul className="space-y-3">
                                    {card_holds.map((hold) => (
                                        <HeldCard key={`${hold.id}-${hold.status}-${hold.max_capture_minor}`} reservationId={reservation.id} hold={hold} currency={currency} t={t} locale={locale} />
                                    ))}
                                </ul>
                            </section>
                        )}

                        <section className={card}>
                            <CardTitle icon={ShoppingBasket}>{t('check_out.extras')}</CardTitle>
                            <ExtrasForm reservationId={reservation.id} folios={folios} items={catalog_items} currency={currency} t={t} />
                        </section>

                        <section className={card}>
                            <CardTitle icon={Clock}>{t('check_out.late_fee')}</CardTitle>
                            <form
                                onSubmit={(e) => { e.preventDefault(); lateFee.post(`/reservations/${reservation.id}/check-out/late-fee`, { preserveScroll: true, onSuccess: () => lateFee.reset() }); }}
                                className="flex flex-wrap items-end gap-2"
                            >
                                <div className="w-48">
                                    <label htmlFor="late_amount" className={labelCls}>{t('check_out.amount')} ({currency})</label>
                                    <input id="late_amount" type="number" min="1" value={lateFee.data.amount_minor}
                                        onChange={(e) => lateFee.setData('amount_minor', e.target.value)} className={`${inputCls} tabular-nums`} required />
                                </div>
                                <button type="submit" disabled={lateFee.processing} className={ghostBtn}>
                                    {t('check_out.add_late_fee')}
                                </button>
                                <p className="w-full text-[12px] text-zinc-500">{t('check_out.late_fee_hint')}</p>
                                {late_check_out && (
                                    <p className="w-full text-[12px] text-zinc-500">
                                        {late_check_out.until
                                            ? t('check_out.late_rule').replace(':check_out', late_check_out.check_out_time).replace(':until', late_check_out.until)
                                            : t('check_out.late_rule_none').replace(':check_out', late_check_out.check_out_time)}
                                    </p>
                                )}
                            </form>
                        </section>
                    </div>

                    <aside className="lg:sticky lg:top-4 space-y-4">
                        <div className={card}>
                            <div className="text-[12px] font-medium text-zinc-500">{t('check_in_v2.summary')}</div>
                            <div className="mt-3 flex items-center gap-3">
                                <Avatar name={guest.full_name} />
                                <h1 className="min-w-0 text-[15px] font-semibold text-zinc-950 leading-6 break-words">{guest.full_name}</h1>
                            </div>
                            <dl className="mt-4 space-y-2 text-[13px]">
                                <div className="flex justify-between gap-3">
                                    <dt className="text-zinc-500">{t('check_in_v2.code')}</dt>
                                    <dd className="tabular-nums font-medium text-zinc-900">{reservation.confirmation_code}</dd>
                                </div>
                                <div className="flex justify-between gap-3">
                                    <dt className="text-zinc-500">{t('check_in_v2.stay')}</dt>
                                    <dd className="text-right text-zinc-900">{formatStay(reservation.check_in_date, reservation.check_out_date, locale)}</dd>
                                </div>
                                {reservation.group_name && (
                                    <div className="flex justify-between gap-3">
                                        <dt className="text-zinc-500">{t('check_in_v2.group')}</dt>
                                        <dd className="text-right text-zinc-900">{reservation.group_name}</dd>
                                    </div>
                                )}
                                <div className="flex justify-between gap-3 border-t border-line-soft pt-2">
                                    <dt className="text-zinc-500">{t('check_out_v2.total_charges')}</dt>
                                    <dd className="tabular-nums text-zinc-900">{fmt(totalCharges)}</dd>
                                </div>
                                <div className="flex justify-between gap-3">
                                    <dt className="text-zinc-500">{t('check_out_v2.total_paid')}</dt>
                                    <dd className="tabular-nums text-zinc-900">{fmt(totalPaid)}</dd>
                                </div>
                                <div className="flex justify-between gap-3">
                                    <dt className="text-zinc-500">{balance_minor < 0 ? t('front_desk.credit') : t('check_out_v2.balance')}</dt>
                                    <dd className={`tabular-nums font-semibold ${balanceTone}`}>{fmt(Math.abs(balance_minor))}</dd>
                                </div>
                            </dl>
                        </div>

                        <div className={card}>
                            <div className="text-sm font-semibold text-zinc-900">{t('check_out_v2.ready_title')}</div>
                            <ul className="mt-3 space-y-2">
                                <ReadyItem state={settled ? 'done' : 'todo'}>
                                    {settled
                                        ? t('check_out_v2.ready_settled')
                                        : balance_minor > 0
                                            ? t('check_out_v2.ready_owed').replace(':amount', fmt(balance_minor))
                                            : t('check_out_v2.ready_credit').replace(':amount', fmt(-balance_minor))}
                                </ReadyItem>
                                {card_holds.length > 0 && (
                                    <ReadyItem state={cardStillHeld ? 'todo' : 'done'}>
                                        {cardStillHeld ? t('check_out_v2.ready_hold_todo') : t('check_out_v2.ready_hold')}
                                    </ReadyItem>
                                )}
                                {early_departure && (
                                    <ReadyItem state={arrived_today || !confirmEarly ? 'todo' : 'done'}>
                                        {arrived_today
                                            ? t('check_out_v2.ready_arrived_today')
                                            : confirmEarly ? t('check_out_v2.ready_early') : t('check_out_v2.ready_early_todo')}
                                    </ReadyItem>
                                )}
                            </ul>

                            <div className="mt-4 space-y-2 border-t border-line-soft pt-3 text-[13px] text-zinc-700">
                                {early_departure && !arrived_today && (
                                    <label className="flex items-start gap-2">
                                        <input type="checkbox" className="mt-0.5" checked={confirmEarly} onChange={(e) => setConfirmEarly(e.target.checked)} />
                                        <span>{t('check_out.confirm_early').replace(':date', formatDate(business_date, locale))}</span>
                                    </label>
                                )}
                                <label className="flex items-start gap-2">
                                    <input type="checkbox" className="mt-0.5" checked={emailReceipt} disabled={!guest.email} onChange={(e) => setEmailReceipt(e.target.checked)} />
                                    <span className="break-words min-w-0">{guest.email ? t('check_out.email_receipt').replace(':email', guest.email) : t('check_out.no_email')}</span>
                                </label>
                            </div>

                            <button type="button" onClick={checkOut} disabled={!canCheckOut || processing}
                                className="mt-4 w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-[13px] font-semibold disabled:opacity-50 disabled:hover:bg-amber-600">
                                <LogOut aria-hidden="true" className="w-4 h-4" />
                                {t('check_out.confirm')}
                            </button>
                            {!canCheckOut && <p className="mt-2 text-center text-[12px] text-zinc-500">{t('check_in_v2.blocked_hint')}</p>}
                        </div>
                    </aside>
                </div>
            </div>
        </AppLayout>
    );
}
