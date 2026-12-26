import React, { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { GuestAlert, GuestBadges } from '../../Components/GuestFlags';
import { formatMoney, useI18n } from '../../i18n';

const card = 'bg-white rounded-lg border border-[#E7E5E0] p-5';
const title = 'text-xs font-semibold uppercase tracking-wider text-zinc-700 mb-3 flex items-center gap-2';
const inputCls = 'w-full px-2.5 py-1.5 rounded-md border border-[#DCD9D0] bg-white text-xs focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[11px] text-zinc-500 mb-1';

function StepBadge({ n, done }) {
    return (
        <span className={`w-5 h-5 rounded-full text-[10px] flex items-center justify-center ${done ? 'bg-emerald-600 text-white' : 'bg-zinc-200 text-zinc-700'}`}>
            {done ? '✓' : n}
        </span>
    );
}

function FieldError({ message }) {
    return message ? <p className="mt-1 text-[11px] text-rose-600" role="alert">{message}</p> : null;
}

const HOLD_STATUS_STYLE = {
    pending: 'bg-amber-50 text-amber-800 border-amber-200',
    authorized: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    captured: 'bg-sky-50 text-sky-800 border-sky-200',
};

/**
 * Incidentals card hold (C2.4). Lives inside step 3 but posts on its own, so it never submits or
 * resets the check-in form; nothing here is required to check the guest in.
 */
function CardHoldPanel({ reservation, payment, currency, t }) {
    const nightly = reservation.nights > 0 ? payment.estimated_total_minor / reservation.nights : payment.estimated_total_minor;
    const suggested = Math.max(100000, Math.round(nightly / 1000) * 1000);
    const holdForm = useForm({ amount_minor: suggested });
    const [copied, setCopied] = useState(null);
    const holds = payment.card_holds || [];

    const request = () => {
        if (holdForm.processing) return;
        holdForm.post(`/reservations/${reservation.id}/check-in/card-hold`, { preserveScroll: true });
    };

    const copy = async (hold) => {
        try {
            await navigator.clipboard.writeText(hold.checkout_url);
            setCopied(hold.id);
        } catch {
            setCopied(null);
        }
    };

    const statusLabel = (hold) => {
        const key = `check_in.hold_status_${hold.status}`;
        const label = t(key);
        return label === key ? hold.status : label;
    };

    return (
        <div className="mt-4 border-t border-[#F1EFEA] pt-4">
            <h3 className="text-[11px] font-semibold text-zinc-700">{t('check_in.hold_title')}</h3>
            <p className="mt-0.5 text-[11px] text-zinc-500">{t('check_in.hold_hint')}</p>

            {holds.length > 0 && (
                <ul className="mt-3 space-y-2">
                    {holds.map((hold) => (
                        <li key={hold.id} className="rounded-md border border-[#E7E5E0] p-3 text-xs">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className={`px-2 py-0.5 rounded-md border text-[11px] font-medium ${HOLD_STATUS_STYLE[hold.status] || 'bg-zinc-100 text-zinc-600 border-zinc-200'}`}>
                                    {statusLabel(hold)}
                                </span>
                                <span className="font-mono text-zinc-900">{formatMoney(hold.status === 'pending' ? hold.amount_minor : hold.authorized_amount_minor || hold.amount_minor, hold.currency || currency)}</span>
                                <span className="font-mono text-[11px] text-zinc-500">{hold.reference}</span>
                                {hold.status === 'authorized' && hold.authorization_expires_at && (
                                    <span className="text-[11px] text-zinc-500">
                                        {t('check_in.hold_valid_until').replace(':date', hold.authorization_expires_at.slice(0, 10))}
                                    </span>
                                )}
                            </div>
                            {hold.checkout_url && (
                                <div className="mt-2 space-y-1.5">
                                    <p className="text-[11px] text-zinc-600">{t('check_in.hold_link_hint')}</p>
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <input readOnly value={hold.checkout_url} onFocus={(e) => e.target.select()} aria-label={t('check_in.hold_link')}
                                            className={`${inputCls} flex-1 min-w-[12rem] font-mono text-[11px]`} />
                                        <button type="button" onClick={() => copy(hold)} className="px-2 py-1 rounded-md border border-[#DCD9D0] bg-white hover:bg-zinc-50 text-[11px]">
                                            {copied === hold.id ? t('check_in.hold_copied') : t('check_in.hold_copy')}
                                        </button>
                                        <a href={hold.checkout_url} target="_blank" rel="noopener noreferrer" className="px-2 py-1 rounded-md border border-[#DCD9D0] bg-white hover:bg-zinc-50 text-[11px]">
                                            {t('check_in.hold_open')}
                                        </a>
                                        <button type="button" onClick={() => router.reload({ only: ['payment'], preserveScroll: true })}
                                            className="px-2 py-1 rounded-md border border-[#DCD9D0] bg-white hover:bg-zinc-50 text-[11px]">
                                            {t('check_in.hold_refresh')}
                                        </button>
                                    </div>
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {payment.can_request_hold && (
                <div className="mt-3 flex flex-wrap items-end gap-2">
                    <div>
                        <label htmlFor="ci_hold_amount" className={labelCls}>{t('check_in.hold_amount')} ({currency})</label>
                        <input id="ci_hold_amount" type="number" min={1} step={1} value={holdForm.data.amount_minor}
                            onChange={(e) => holdForm.setData('amount_minor', e.target.value)}
                            onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); request(); } }}
                            className={`${inputCls} w-40 font-mono`} />
                    </div>
                    <button type="button" onClick={request} disabled={holdForm.processing || !(Number(holdForm.data.amount_minor) > 0)}
                        className="px-3 py-1.5 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-xs font-medium disabled:opacity-50">
                        {t('check_in.hold_request')}
                    </button>
                </div>
            )}
            <FieldError message={holdForm.errors.card_hold || holdForm.errors.amount_minor} />
        </div>
    );
}

export default function CheckIn({ business_date, opens_on = null, reservation, guest, id_required, doc_types, rooms, payment }) {
    const { t } = useI18n();
    const form = useForm({
        room_assignments: Object.fromEntries(rooms.filter((r) => r.room_number === null).map((r) => [r.id, r.candidates[0]?.id ?? ''])),
        doc_type: guest.doc_type ?? 'PASSPORT',
        issuing_country: guest.issuing_country ?? '',
        id_number: '',
    });

    const unassigned = rooms.filter((r) => r.room_number === null);
    const roomsDone = unassigned.every((r) => form.data.room_assignments[r.id]);
    const roomsClean = rooms.filter((r) => r.room_number !== null).every((r) => ['clean', 'inspected'].includes(r.housekeeping_status));
    const idDone = guest.has_id_document || form.data.id_number.trim() !== '';
    const canSubmit = opens_on === null && roomsDone && roomsClean && (!id_required || idDone);
    const currency = reservation.currency_code || 'IDR';
    const depositShort = payment.deposit_required_minor !== null
        && payment.balance_minor > 0
        && payment.estimated_total_minor - payment.balance_minor < payment.deposit_required_minor;

    const submit = (e) => {
        e.preventDefault();
        form.transform((data) => ({
            room_assignments: Object.fromEntries(Object.entries(data.room_assignments).filter(([, roomId]) => roomId)),
            ...(data.id_number.trim()
                ? { doc_type: data.doc_type, issuing_country: data.issuing_country.toUpperCase(), id_number: data.id_number.trim() }
                : {}),
        }));
        form.post(`/reservations/${reservation.id}/check-in`);
    };

    return (
        <AppLayout title={`${t('check_in.title')} · ${reservation.confirmation_code}`}>
            {/* noValidate: the card hold amount sits inside this form but is optional and posts on its own;
                the browser must never hold up check-in over it. The server checks every field. */}
            <form onSubmit={submit} noValidate className="max-w-3xl space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <Link href="/front-desk" className="text-xs text-zinc-500 hover:text-zinc-900">&larr; {t('front_desk.title')}</Link>
                        <h1 className="mt-1 text-sm font-semibold text-zinc-900">
                            {guest.full_name}
                            <span className="ml-2 inline-flex gap-1 align-middle"><GuestBadges guest={guest} t={t} /></span>
                            <span className="ml-2 font-mono text-xs text-zinc-500">{reservation.confirmation_code}</span>
                        </h1>
                        <p className="text-[11px] text-zinc-500">
                            {reservation.check_in_date} &rarr; {reservation.check_out_date} · {reservation.nights} {t('reservation_detail.nights').toLowerCase()}
                            {reservation.group_name && ` · ${reservation.group_name}`}
                        </p>
                    </div>
                    <span className="text-[11px] text-zinc-500">{t('front_desk.business_date')}: <span className="font-mono">{business_date}</span></span>
                </div>

                <GuestAlert guest={guest} t={t} />

                {opens_on && (
                    <p className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800" role="status">
                        {t('check_in.opens_on').replace(':date', opens_on)}
                    </p>
                )}

                <section className={card}>
                    <h2 className={title}><StepBadge n={1} done={roomsDone && roomsClean} />{t('check_in.step_rooms')}</h2>
                    <ul className="space-y-2">
                        {rooms.map((room) => (
                            <li key={room.id} className="flex flex-wrap items-center justify-between gap-2 text-xs">
                                <span className="text-zinc-700">{room.room_type}</span>
                                {room.room_number !== null ? (
                                    <span className={`font-mono ${['clean', 'inspected'].includes(room.housekeeping_status) ? 'text-emerald-700' : 'text-rose-700'}`}>
                                        {room.room_number} · {t(`front_desk.hk.${room.housekeeping_status}`)}
                                    </span>
                                ) : room.candidates.length === 0 ? (
                                    <span className="text-rose-700">{t('check_in.no_clean_room')}</span>
                                ) : (
                                    <select
                                        aria-label={t('check_in.assign_room').replace(':type', room.room_type)}
                                        value={form.data.room_assignments[room.id] ?? ''}
                                        onChange={(e) => form.setData('room_assignments', { ...form.data.room_assignments, [room.id]: e.target.value })}
                                        className={`${inputCls} w-40 font-mono`}
                                    >
                                        {room.candidates.map((c) => (
                                            <option key={c.id} value={c.id}>{c.room_number} · {t(`front_desk.hk.${c.housekeeping_status}`)}</option>
                                        ))}
                                    </select>
                                )}
                            </li>
                        ))}
                    </ul>
                    {!roomsClean && <p className="mt-2 text-[11px] text-rose-700">{t('check_in.room_not_ready')}</p>}
                    <FieldError message={form.errors.rooms} />
                </section>

                <section className={card}>
                    <h2 className={title}>
                        <StepBadge n={2} done={idDone} />
                        {t('check_in.step_identity')}
                        <span className="ml-auto font-normal normal-case tracking-normal text-[11px] text-zinc-500">
                            {id_required ? t('check_in.id_required') : t('check_in.id_optional')}
                        </span>
                    </h2>
                    {guest.has_id_document && (
                        <p className="mb-3 text-[11px] text-emerald-700">
                            {t('check_in.id_on_file').replace(':doc', `${guest.doc_type ?? ''} ${guest.issuing_country ?? ''}`.trim())}
                        </p>
                    )}
                    <div className="grid grid-cols-3 gap-2">
                        <div>
                            <label htmlFor="ci_doc" className={labelCls}>{t('new_booking.id_type')}</label>
                            <select id="ci_doc" value={form.data.doc_type} onChange={(e) => form.setData('doc_type', e.target.value)} className={inputCls}>
                                {doc_types.map((d) => <option key={d} value={d}>{d}</option>)}
                            </select>
                        </div>
                        <div>
                            <label htmlFor="ci_country" className={labelCls}>{t('check_in.country')}</label>
                            <input id="ci_country" maxLength={2} value={form.data.issuing_country} placeholder="ID"
                                onChange={(e) => form.setData('issuing_country', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                        </div>
                        <div>
                            <label htmlFor="ci_number" className={labelCls}>{t('new_booking.id_number')}</label>
                            <input id="ci_number" value={form.data.id_number} autoComplete="off" maxLength={64}
                                placeholder={guest.has_id_document ? t('check_in.replace_id') : ''}
                                onChange={(e) => form.setData('id_number', e.target.value)} className={`${inputCls} font-mono`} />
                        </div>
                    </div>
                    <p className="mt-2 text-[11px] text-zinc-500">{t('check_in.id_privacy')}</p>
                    <FieldError message={form.errors.id_number || form.errors.doc_type || form.errors.issuing_country} />
                </section>

                <section className={card}>
                    <h2 className={title}><StepBadge n={3} done={payment.balance_minor <= 0} />{t('check_in.step_payment')}</h2>
                    <dl className="grid grid-cols-3 gap-3 text-xs">
                        <div>
                            <dt className="text-[11px] text-zinc-500">{t('check_in.stay_total')}</dt>
                            <dd className="font-mono">{formatMoney(payment.estimated_total_minor, currency)}</dd>
                        </div>
                        <div>
                            <dt className="text-[11px] text-zinc-500">{t('reservations.col_balance')}</dt>
                            <dd className={`font-mono ${payment.balance_minor > 0 ? 'text-rose-700' : 'text-emerald-700'}`}>{formatMoney(payment.balance_minor, currency)}</dd>
                        </div>
                        {payment.deposit_required_minor !== null && (
                            <div>
                                <dt className="text-[11px] text-zinc-500">{t('policy.deposit')}</dt>
                                <dd className="font-mono">{formatMoney(payment.deposit_required_minor, currency)}</dd>
                            </div>
                        )}
                    </dl>
                    {depositShort && <p className="mt-2 text-[11px] text-amber-700">{t('check_in.deposit_short')}</p>}
                    <p className="mt-2 text-[11px] text-zinc-500">{t('check_in.payment_hint')}</p>
                    {payment.can_open_folios && payment.folio_ids.length > 0 && (
                        <div className="mt-2 flex gap-2">
                            {payment.folio_ids.map((id, i) => (
                                <Link key={id} href={`/folios/${id}`} className="px-2 py-1 rounded-md border border-[#DCD9D0] bg-white hover:bg-zinc-50 text-[11px]">
                                    {t('reservation_detail.open_folio')} {payment.folio_ids.length > 1 ? i + 1 : ''}
                                </Link>
                            ))}
                        </div>
                    )}
                    <CardHoldPanel reservation={reservation} payment={payment} currency={currency} t={t} />
                </section>

                <FieldError message={form.errors.status} />
                <div className="flex items-center gap-2">
                    <button type="submit" disabled={form.processing || !canSubmit}
                        className="px-4 py-2 rounded-md bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-medium disabled:opacity-50">
                        {t('check_in.confirm')}
                    </button>
                    <Link href={`/reservations/${reservation.id}`} className="text-xs text-zinc-600 hover:text-zinc-900">{t('common.cancel')}</Link>
                </div>
            </form>
        </AppLayout>
    );
}
