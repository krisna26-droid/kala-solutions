import React, { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, BedDouble, Circle, CircleAlert, CircleCheck, Copy, ExternalLink, LogIn, RefreshCw } from 'lucide-react';
import AppLayout from '../../Layouts/AppLayout';
import { GuestAlert, GuestBadges } from '../../Components/GuestFlags';
import Avatar from '../../Components/ui/Avatar';
import Pill from '../../Components/ui/Pill';
import { formatDate, formatStay } from '../../lib/dates';
import { formatMoney, useI18n } from '../../i18n';

const card = 'bg-white rounded-card border border-line p-5';
const inputCls = 'w-full px-3 py-2 rounded-lg border border-line-strong bg-white text-[13px] text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[12px] text-zinc-500 mb-1';
const ghostBtn = 'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-line-strong bg-white hover:bg-surface-hover text-[13px] font-medium text-zinc-700 whitespace-nowrap';
const CLEAN = ['clean', 'inspected'];

/** Step header: a number until the step is complete, then a tick. */
function StepTitle({ n, done, children, aside }) {
    return (
        <div className="mb-4 flex flex-wrap items-center gap-2.5">
            {done ? (
                <CircleCheck aria-hidden="true" className="w-6 h-6 text-emerald-600" strokeWidth={2} />
            ) : (
                <span aria-hidden="true" className="w-6 h-6 rounded-full bg-zinc-100 text-zinc-700 text-[12px] font-semibold flex items-center justify-center">{n}</span>
            )}
            <h2 className="text-sm font-semibold text-zinc-900">{children}</h2>
            {aside && <span className="ml-auto">{aside}</span>}
        </div>
    );
}

function FieldError({ message }) {
    return message ? <p className="mt-1 text-[12px] text-rose-600" role="alert">{message}</p> : null;
}

const HOLD_TONE = { pending: 'warning', authorized: 'success', captured: 'info' };

/**
 * Incidentals card hold (C2.4). Lives inside step 3 but posts on its own, so it never submits or
 * resets the check-in form; nothing here is required to check the guest in.
 */
function CardHoldPanel({ reservation, payment, currency, t, locale }) {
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
        <div className="mt-5 border-t border-line-soft pt-4">
            <h3 className="text-[13px] font-semibold text-zinc-900">{t('check_in.hold_title')}</h3>
            <p className="mt-0.5 text-[12px] text-zinc-500 leading-relaxed">{t('check_in.hold_hint')}</p>

            {holds.length > 0 && (
                <ul className="mt-3 space-y-2">
                    {holds.map((hold) => (
                        <li key={hold.id} className="rounded-lg border border-line p-3 text-[13px]">
                            <div className="flex flex-wrap items-center gap-2">
                                <Pill tone={HOLD_TONE[hold.status] || 'neutral'}>{statusLabel(hold)}</Pill>
                                <span className="tabular-nums font-medium text-zinc-900">{formatMoney(hold.status === 'pending' ? hold.amount_minor : hold.authorized_amount_minor || hold.amount_minor, hold.currency || currency)}</span>
                                <span className="tabular-nums text-[12px] text-zinc-500">{hold.reference}</span>
                                {hold.status === 'authorized' && hold.authorization_expires_at && (
                                    <span className="text-[12px] text-zinc-500">
                                        {t('check_in.hold_valid_until').replace(':date', formatDate(hold.authorization_expires_at.slice(0, 10), locale))}
                                    </span>
                                )}
                            </div>
                            {hold.checkout_url && (
                                <div className="mt-2 space-y-1.5">
                                    <p className="text-[12px] text-zinc-600">{t('check_in.hold_link_hint')}</p>
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <input readOnly value={hold.checkout_url} onFocus={(e) => e.target.select()} aria-label={t('check_in.hold_link')}
                                            className={`${inputCls} flex-1 min-w-[12rem] text-[12px]`} />
                                        <button type="button" onClick={() => copy(hold)} className={ghostBtn}>
                                            <Copy aria-hidden="true" className="w-3.5 h-3.5" />
                                            {copied === hold.id ? t('check_in.hold_copied') : t('check_in.hold_copy')}
                                        </button>
                                        <a href={hold.checkout_url} target="_blank" rel="noopener noreferrer" className={ghostBtn}>
                                            <ExternalLink aria-hidden="true" className="w-3.5 h-3.5" />
                                            {t('check_in.hold_open')}
                                        </a>
                                        <button type="button" onClick={() => router.reload({ only: ['payment'], preserveScroll: true })} className={ghostBtn}>
                                            <RefreshCw aria-hidden="true" className="w-3.5 h-3.5" />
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
                            className={`${inputCls} w-44 tabular-nums`} />
                    </div>
                    <button type="button" onClick={request} disabled={holdForm.processing || !(Number(holdForm.data.amount_minor) > 0)}
                        className="px-3 py-2 rounded-lg bg-zinc-900 hover:bg-zinc-800 text-white text-[13px] font-medium disabled:opacity-50">
                        {t('check_in.hold_request')}
                    </button>
                </div>
            )}
            <FieldError message={holdForm.errors.card_hold || holdForm.errors.amount_minor} />
        </div>
    );
}

/** One line of the readiness list: ticked, still to do (blocks check-in), or a note that does not block. */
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

export default function CheckIn({ business_date, opens_on = null, reservation, guest, id_required, doc_types, rooms, payment }) {
    const { t, locale } = useI18n();
    const form = useForm({
        room_assignments: Object.fromEntries(rooms.filter((r) => r.room_number === null).map((r) => [r.id, r.candidates[0]?.id ?? ''])),
        doc_type: guest.doc_type ?? 'PASSPORT',
        issuing_country: guest.issuing_country ?? '',
        id_number: '',
    });

    const unassigned = rooms.filter((r) => r.room_number === null);
    const roomsDone = unassigned.every((r) => form.data.room_assignments[r.id]);
    const roomsClean = rooms.filter((r) => r.room_number !== null).every((r) => CLEAN.includes(r.housekeeping_status));
    const idDone = guest.has_id_document || form.data.id_number.trim() !== '';
    const canSubmit = opens_on === null && roomsDone && roomsClean && (!id_required || idDone);
    const currency = reservation.currency_code || 'IDR';
    const fmt = (minor) => formatMoney(minor, currency);
    const depositShort = payment.deposit_required_minor !== null
        && payment.balance_minor > 0
        && payment.estimated_total_minor - payment.balance_minor < payment.deposit_required_minor;

    // The room each line will get: the one already on it, or the one picked in step 1.
    const chosenRoom = (room) => {
        if (room.room_number !== null) return room.room_number;
        const picked = room.candidates.find((c) => String(c.id) === String(form.data.room_assignments[room.id]));
        return picked?.room_number ?? null;
    };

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

    const balanceTone = payment.balance_minor > 0 ? 'text-rose-700' : payment.balance_minor < 0 ? 'text-sky-800' : 'text-zinc-950';
    const balanceNote = payment.balance_minor > 0
        ? t('reservations_v2.owed')
        : payment.balance_minor < 0 ? t('front_desk.credit') : t('resv_detail_v2.nothing_open');

    return (
        <AppLayout title={`${t('check_in.title')} · ${reservation.confirmation_code}`}>
            {/* noValidate: the card hold amount sits inside this form but is optional and posts on its own;
                the browser must never hold up check-in over it. The server checks every field. */}
            <form onSubmit={submit} noValidate className="max-w-6xl space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Link href="/front-desk" className="inline-flex items-center gap-1.5 text-[13px] text-zinc-500 hover:text-zinc-900">
                        <ArrowLeft aria-hidden="true" className="w-4 h-4" /> {t('front_desk.title')}
                    </Link>
                    <span className="text-[12px] text-zinc-500">
                        {t('front_desk.business_date')}: <span className="tabular-nums font-medium text-zinc-700">{formatDate(business_date, locale)}</span>
                    </span>
                </div>

                <GuestAlert guest={guest} t={t} />

                {opens_on && (
                    <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-[13px] text-amber-800" role="status">
                        {t('check_in.opens_on').replace(':date', formatDate(opens_on, locale))}
                    </p>
                )}

                <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_20rem] items-start">
                    <div className="space-y-4 min-w-0">
                        <section className={card}>
                            <StepTitle n={1} done={roomsDone && roomsClean}>{t('check_in.step_rooms')}</StepTitle>
                            <ul className="divide-y divide-line-soft">
                                {rooms.map((room) => (
                                    <li key={room.id} className="flex flex-wrap items-center justify-between gap-2 py-2.5 first:pt-0 last:pb-0 text-[13px]">
                                        <span className="inline-flex items-center gap-2 text-zinc-800">
                                            <BedDouble aria-hidden="true" className="w-4 h-4 text-zinc-400" />
                                            {room.room_type}
                                        </span>
                                        {room.room_number !== null ? (
                                            <span className="inline-flex items-center gap-2">
                                                <span className="tabular-nums font-semibold text-zinc-900">{room.room_number}</span>
                                                <Pill tone={CLEAN.includes(room.housekeeping_status) ? 'success' : 'danger'}>
                                                    {t(`front_desk.hk.${room.housekeeping_status}`)}
                                                </Pill>
                                            </span>
                                        ) : room.candidates.length === 0 ? (
                                            <Pill tone="danger">{t('check_in.no_clean_room')}</Pill>
                                        ) : (
                                            <select
                                                aria-label={t('check_in.assign_room').replace(':type', room.room_type)}
                                                value={form.data.room_assignments[room.id] ?? ''}
                                                onChange={(e) => form.setData('room_assignments', { ...form.data.room_assignments, [room.id]: e.target.value })}
                                                className={`${inputCls} w-48 tabular-nums`}
                                            >
                                                {room.candidates.map((c) => (
                                                    <option key={c.id} value={c.id}>{c.room_number} · {t(`front_desk.hk.${c.housekeeping_status}`)}</option>
                                                ))}
                                            </select>
                                        )}
                                    </li>
                                ))}
                            </ul>
                            {!roomsClean && <p className="mt-3 text-[12px] text-rose-700">{t('check_in.room_not_ready')}</p>}
                            <FieldError message={form.errors.rooms} />
                        </section>

                        <section className={card}>
                            <StepTitle
                                n={2}
                                done={idDone}
                                aside={<Pill tone={id_required ? 'warning' : 'neutral'}>{id_required ? t('check_in.id_required') : t('check_in.id_optional')}</Pill>}
                            >
                                {t('check_in.step_identity')}
                            </StepTitle>
                            {guest.has_id_document && (
                                <p className="mb-3 text-[12px] text-emerald-700">
                                    {t('check_in.id_on_file').replace(':doc', `${guest.doc_type ?? ''} ${guest.issuing_country ?? ''}`.trim())}
                                </p>
                            )}
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                <div>
                                    <label htmlFor="ci_doc" className={labelCls}>{t('new_booking.id_type')}</label>
                                    <select id="ci_doc" value={form.data.doc_type} onChange={(e) => form.setData('doc_type', e.target.value)} className={inputCls}>
                                        {doc_types.map((d) => <option key={d} value={d}>{d}</option>)}
                                    </select>
                                </div>
                                <div>
                                    <label htmlFor="ci_country" className={labelCls}>{t('check_in.country')}</label>
                                    <input id="ci_country" maxLength={2} value={form.data.issuing_country} placeholder="ID"
                                        onChange={(e) => form.setData('issuing_country', e.target.value.toUpperCase())} className={`${inputCls} uppercase`} />
                                </div>
                                <div>
                                    <label htmlFor="ci_number" className={labelCls}>{t('new_booking.id_number')}</label>
                                    <input id="ci_number" value={form.data.id_number} autoComplete="off" maxLength={64}
                                        placeholder={guest.has_id_document ? t('check_in.replace_id') : ''}
                                        onChange={(e) => form.setData('id_number', e.target.value)} className={`${inputCls} tabular-nums`} />
                                </div>
                            </div>
                            <p className="mt-2 text-[12px] text-zinc-500">{t('check_in.id_privacy')}</p>
                            <FieldError message={form.errors.id_number || form.errors.doc_type || form.errors.issuing_country} />
                        </section>

                        <section className={card}>
                            <StepTitle n={3} done={payment.balance_minor <= 0}>{t('check_in.step_payment')}</StepTitle>
                            <dl className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                <div className="rounded-lg bg-surface-muted px-3 py-2.5">
                                    <dt className="text-[12px] text-zinc-500">{t('check_in.stay_total')}</dt>
                                    <dd className="mt-0.5 text-[15px] font-semibold tabular-nums text-zinc-900">{fmt(payment.estimated_total_minor)}</dd>
                                </div>
                                <div className="rounded-lg bg-surface-muted px-3 py-2.5">
                                    <dt className="text-[12px] text-zinc-500">{t('reservations.col_balance')}</dt>
                                    <dd className={`mt-0.5 text-[15px] font-semibold tabular-nums ${balanceTone}`}>{fmt(Math.abs(payment.balance_minor))}</dd>
                                    <dd className={`text-[12px] ${payment.balance_minor === 0 ? 'text-zinc-500' : balanceTone}`}>{balanceNote}</dd>
                                </div>
                                {payment.deposit_required_minor !== null && (
                                    <div className="rounded-lg bg-surface-muted px-3 py-2.5">
                                        <dt className="text-[12px] text-zinc-500">{t('policy.deposit')}</dt>
                                        <dd className="mt-0.5 text-[15px] font-semibold tabular-nums text-zinc-900">{fmt(payment.deposit_required_minor)}</dd>
                                    </div>
                                )}
                            </dl>
                            {depositShort && <p className="mt-3 text-[12px] text-amber-700">{t('check_in.deposit_short')}</p>}
                            <p className="mt-3 text-[12px] text-zinc-500 leading-relaxed">{t('check_in.payment_hint')}</p>
                            {payment.can_open_folios && payment.folio_ids.length > 0 && (
                                <div className="mt-3 flex flex-wrap gap-2">
                                    {payment.folio_ids.map((id, i) => (
                                        <Link key={id} href={`/folios/${id}`} className={ghostBtn}>
                                            {t('reservation_detail.open_folio')} {payment.folio_ids.length > 1 ? i + 1 : ''}
                                        </Link>
                                    ))}
                                </div>
                            )}
                            <CardHoldPanel reservation={reservation} payment={payment} currency={currency} t={t} locale={locale} />
                        </section>
                    </div>

                    <aside className="lg:sticky lg:top-4 space-y-4">
                        <div className={card}>
                            <div className="text-[12px] font-medium text-zinc-500">{t('check_in_v2.summary')}</div>
                            <div className="mt-3 flex items-start gap-3">
                                <Avatar name={guest.full_name} />
                                <div className="min-w-0">
                                    <h1 className="text-[15px] font-semibold text-zinc-950 leading-6 break-words">{guest.full_name}</h1>
                                    <div className="mt-1 flex flex-wrap gap-1"><GuestBadges guest={guest} t={t} /></div>
                                </div>
                            </div>
                            <dl className="mt-4 space-y-2 text-[13px]">
                                <div className="flex justify-between gap-3">
                                    <dt className="text-zinc-500">{t('check_in_v2.code')}</dt>
                                    <dd className="tabular-nums font-medium text-zinc-900">{reservation.confirmation_code}</dd>
                                </div>
                                <div className="flex justify-between gap-3">
                                    <dt className="text-zinc-500">{t('check_in_v2.stay')}</dt>
                                    <dd className="text-right text-zinc-900">
                                        {formatStay(reservation.check_in_date, reservation.check_out_date, locale)}
                                        <span className="text-zinc-500"> · {reservation.nights} {t('reservation_detail.nights').toLowerCase()}</span>
                                    </dd>
                                </div>
                                {reservation.group_name && (
                                    <div className="flex justify-between gap-3">
                                        <dt className="text-zinc-500">{t('check_in_v2.group')}</dt>
                                        <dd className="text-right text-zinc-900">{reservation.group_name}</dd>
                                    </div>
                                )}
                                <div className="flex justify-between gap-3">
                                    <dt className="text-zinc-500">{t('check_in.step_rooms')}</dt>
                                    <dd className="flex flex-wrap justify-end gap-1">
                                        {rooms.map((room) => {
                                            const number = chosenRoom(room);
                                            return number !== null
                                                ? <span key={room.id} className="rounded-md bg-zinc-100 px-1.5 py-0.5 tabular-nums text-[12px] font-medium text-zinc-800">{number}</span>
                                                : <span key={room.id} className="text-[12px] text-rose-700">{t('check_in_v2.room_tbd')}</span>;
                                        })}
                                    </dd>
                                </div>
                                <div className="flex justify-between gap-3 border-t border-line-soft pt-2">
                                    <dt className="text-zinc-500">{t('reservations.col_balance')}</dt>
                                    <dd className={`tabular-nums font-semibold ${balanceTone}`}>{fmt(Math.abs(payment.balance_minor))}</dd>
                                </div>
                            </dl>
                        </div>

                        <div className={card}>
                            <div className="text-sm font-semibold text-zinc-900">{t('check_in_v2.ready_title')}</div>
                            <ul className="mt-3 space-y-2">
                                <ReadyItem state={opens_on === null ? 'done' : 'todo'}>
                                    {opens_on === null ? t('check_in_v2.ready_date') : t('check_in_v2.ready_date_wait').replace(':date', formatDate(opens_on, locale))}
                                </ReadyItem>
                                <ReadyItem state={roomsDone ? 'done' : 'todo'}>
                                    {roomsDone ? t('check_in_v2.ready_rooms') : t('check_in_v2.ready_rooms_todo')}
                                </ReadyItem>
                                <ReadyItem state={roomsClean ? 'done' : 'todo'}>
                                    {roomsClean ? t('check_in_v2.ready_clean') : t('check_in_v2.ready_clean_todo')}
                                </ReadyItem>
                                <ReadyItem state={idDone ? 'done' : id_required ? 'todo' : 'note'}>
                                    {idDone ? t('check_in_v2.ready_id') : id_required ? t('check_in_v2.ready_id_todo') : t('check_in_v2.ready_id_optional')}
                                </ReadyItem>
                                <ReadyItem state={payment.balance_minor <= 0 ? 'done' : 'note'}>
                                    {payment.balance_minor <= 0 ? t('check_in_v2.ready_paid') : t('check_in_v2.ready_balance').replace(':amount', fmt(payment.balance_minor))}
                                </ReadyItem>
                            </ul>

                            <FieldError message={form.errors.status} />
                            <button type="submit" disabled={form.processing || !canSubmit}
                                className="mt-4 w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-lg bg-emerald-700 hover:bg-emerald-800 text-white text-[13px] font-semibold disabled:opacity-50 disabled:hover:bg-emerald-700">
                                <LogIn aria-hidden="true" className="w-4 h-4" />
                                {t('check_in.confirm')}
                            </button>
                            {!canSubmit && <p className="mt-2 text-center text-[12px] text-zinc-500">{t('check_in_v2.blocked_hint')}</p>}
                            <div className="mt-2 text-center">
                                <Link href={`/reservations/${reservation.id}`} className="text-[13px] text-zinc-600 hover:text-zinc-900">{t('common.cancel')}</Link>
                            </div>
                        </div>
                    </aside>
                </div>
            </form>
        </AppLayout>
    );
}
