import React from 'react';
import { Link, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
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

export default function CheckIn({ business_date, reservation, guest, id_required, doc_types, rooms, payment }) {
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
    const canSubmit = roomsDone && roomsClean && (!id_required || idDone);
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
            <form onSubmit={submit} className="max-w-3xl space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <Link href="/front-desk" className="text-xs text-zinc-500 hover:text-zinc-900">&larr; {t('front_desk.title')}</Link>
                        <h1 className="mt-1 text-sm font-semibold text-zinc-900">
                            {guest.full_name}
                            <span className="ml-2 font-mono text-xs text-zinc-500">{reservation.confirmation_code}</span>
                        </h1>
                        <p className="text-[11px] text-zinc-500">
                            {reservation.check_in_date} &rarr; {reservation.check_out_date} · {reservation.nights} {t('reservation_detail.nights').toLowerCase()}
                            {reservation.group_name && ` · ${reservation.group_name}`}
                        </p>
                    </div>
                    <span className="text-[11px] text-zinc-500">{t('front_desk.business_date')}: <span className="font-mono">{business_date}</span></span>
                </div>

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
                    {payment.folio_ids.length > 0 && (
                        <div className="mt-2 flex gap-2">
                            {payment.folio_ids.map((id, i) => (
                                <Link key={id} href={`/folios/${id}`} className="px-2 py-1 rounded-md border border-[#DCD9D0] bg-white hover:bg-zinc-50 text-[11px]">
                                    {t('reservation_detail.open_folio')} {payment.folio_ids.length > 1 ? i + 1 : ''}
                                </Link>
                            ))}
                        </div>
                    )}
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
