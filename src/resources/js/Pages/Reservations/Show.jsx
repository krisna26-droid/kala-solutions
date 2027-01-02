import React, { useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, ArrowRightLeft, BadgeCheck, CalendarRange, History, LogIn, LogOut, Mail, Pencil, Plus, ReceiptText, Send, ShieldCheck, ShieldX, TriangleAlert, UserPlus, X } from 'lucide-react';
import AppLayout from '../../Layouts/AppLayout';
import ReservationStatus from '../../Components/ReservationStatus';
import Avatar from '../../Components/ui/Avatar';
import Pill from '../../Components/ui/Pill';
import { GuestAlert } from '../../Components/GuestFlags';
import { formatDate, formatStay } from '../../lib/dates';
import { folioStatusLabel, formatMoney, sourceLabel, statusLabel, useI18n } from '../../i18n';

const card = 'bg-white rounded-card border border-line p-5';
const cardTitle = 'text-sm font-semibold text-zinc-900 mb-3';
const label = 'text-[12px] text-zinc-500';
const value = 'text-[13px] text-zinc-900';
const ghostBtn = 'inline-flex items-center gap-1.5 whitespace-nowrap px-2.5 py-1.5 rounded-lg border border-line-strong bg-white hover:bg-surface-hover text-zinc-700 text-[13px] font-medium';
const linkBtn = 'inline-flex items-center gap-1 text-[13px] font-medium text-zinc-700 hover:text-zinc-950';

function Field({ name, children }) {
    return (
        <div>
            <div className={label}>{name}</div>
            <div className={value}>{children ?? '-'}</div>
        </div>
    );
}

function formatDateTime(iso, locale) {
    if (!iso) return '-';
    return new Date(iso).toLocaleString(locale === 'en' ? 'en-GB' : 'id-ID', { dateStyle: 'medium', timeStyle: 'short' });
}

function penaltyText(type, percent, t) {
    if (type === 'percent') return t('policy.penalty_percent_of_stay').replace(':percent', percent ?? 0);
    return t(`policy.penalty_types.${type || 'none'}`);
}

function PolicySummary({ policy, deposit, currency, t }) {
    if (!policy) {
        return <p className="text-[13px] text-zinc-500">{t('policy.no_terms')}</p>;
    }
    const refundable = policy.free_cancellation_days !== null;
    const paidPct = deposit && deposit.required_minor > 0 ? Math.min(100, Math.round((deposit.paid_minor / deposit.required_minor) * 100)) : 0;

    return (
        <div className="space-y-3 text-[13px] text-zinc-900">
            <div>
                <div className="font-semibold">{policy.name}</div>
                {policy.description && <p className="mt-0.5 text-[12px] text-zinc-600">{policy.description}</p>}
            </div>
            <div className={`flex items-start gap-2 rounded-lg px-3 py-2 text-[12px] ${refundable ? 'bg-emerald-50 text-emerald-900' : 'bg-rose-50 text-rose-800'}`}>
                {refundable
                    ? <ShieldCheck aria-hidden="true" className="w-4 h-4 shrink-0" />
                    : <ShieldX aria-hidden="true" className="w-4 h-4 shrink-0" />}
                <span>{refundable ? t('policy.free_until').replace(':days', policy.free_cancellation_days) : t('policy.non_refundable')}</span>
            </div>
            <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-[12px]">
                <dt className="text-zinc-500">{t('policy.cancellation_penalty')}</dt>
                <dd className="text-zinc-800">{penaltyText(policy.cancellation_penalty_type, policy.cancellation_penalty_percent, t)}</dd>
                <dt className="text-zinc-500">{t('policy.no_show_penalty')}</dt>
                <dd className="text-zinc-800">{penaltyText(policy.no_show_penalty_type, policy.no_show_penalty_percent, t)}</dd>
            </dl>
            {deposit && (
                <div className="space-y-1.5">
                    <div className="flex items-baseline justify-between gap-2 text-[12px]">
                        <span className="text-zinc-500">{t('policy.deposit')}</span>
                        <span className="tabular-nums text-zinc-800">
                            {formatMoney(deposit.paid_minor, currency)} / {formatMoney(deposit.required_minor, currency)}
                        </span>
                    </div>
                    <div aria-hidden="true" className="h-1.5 w-full rounded-full bg-zinc-100 overflow-hidden">
                        <div className={`h-full rounded-full ${deposit.is_met ? 'bg-emerald-500' : 'bg-amber-400'}`} style={{ width: `${paidPct}%` }} />
                    </div>
                    <Pill tone={deposit.is_met ? 'success' : 'warning'}>
                        {deposit.is_met ? t('resv_detail_v2.deposit_met') : t('resv_detail_v2.deposit_due')}
                    </Pill>
                </div>
            )}
        </div>
    );
}

/** Cancel or no-show with the policy fee shown up front; finance roles may waive it with a reason. */
function PolicyAction({ url, labelText, confirmText, feeMinor, feeLabel, canWaive, currency, className, t }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: '', waive_fee: false, waive_reason: '' });

    if (!open) {
        return (
            <button type="button" onClick={() => setOpen(true)} className={className}>
                {labelText}
            </button>
        );
    }

    const submit = (e) => {
        e.preventDefault();
        form.post(url, { preserveScroll: true, onSuccess: () => setOpen(false) });
    };

    return (
        <form className="w-full space-y-2" onSubmit={submit}>
            <p className="text-[13px] text-zinc-700">{confirmText}</p>
            <div className={`text-[12px] font-medium px-3 py-2 rounded-lg ${feeMinor > 0 ? 'bg-amber-50 text-amber-900' : 'bg-emerald-50 text-emerald-900'}`}>
                {feeMinor > 0 ? `${feeLabel}: ${formatMoney(feeMinor, currency)}` : t('policy.no_fee')}
            </div>
            <input
                value={form.data.reason}
                onChange={(e) => form.setData('reason', e.target.value)}
                placeholder={t('reservation_detail.reason_placeholder')}
                className={inputBase}
                maxLength={250}
                required
            />
            {feeMinor > 0 && canWaive && (
                <div className="space-y-1.5">
                    <label className="flex items-center gap-2 text-[13px] text-zinc-700">
                        <input type="checkbox" className="w-4 h-4 accent-zinc-900" checked={form.data.waive_fee} onChange={(e) => form.setData('waive_fee', e.target.checked)} />
                        {t('policy.waive_fee')}
                    </label>
                    {form.data.waive_fee && (
                        <input
                            value={form.data.waive_reason}
                            onChange={(e) => form.setData('waive_reason', e.target.value)}
                            placeholder={t('policy.waive_reason')}
                            className={inputBase}
                            maxLength={250}
                            required
                        />
                    )}
                </div>
            )}
            {['fee', 'waive_reason', 'status', 'reason'].map((k) => form.errors[k]).filter(Boolean).slice(0, 1).map((msg) => (
                <div key={msg} className="text-[12px] text-rose-600" role="alert">{msg}</div>
            ))}
            <div className="flex gap-2">
                <button type="submit" disabled={form.processing} className={className}>{labelText}</button>
                <button type="button" onClick={() => setOpen(false)} className={secondaryBtn}>
                    {t('common.cancel')}
                </button>
            </div>
        </form>
    );
}

const inputBase =
    'w-full px-3 py-2 rounded-lg border border-line-strong bg-white text-[13px] focus:outline-none focus:border-zinc-900 disabled:bg-zinc-50 disabled:text-zinc-500';
const primaryBtn = 'px-3.5 py-2 rounded-lg bg-zinc-900 hover:bg-zinc-800 text-white text-[13px] font-medium disabled:opacity-50';
const secondaryBtn = 'px-3.5 py-2 rounded-lg border border-line-strong bg-white hover:bg-surface-hover text-zinc-700 text-[13px] font-medium';

const EMAIL_STATUS_TONE = { sent: 'success', failed: 'danger', log_only: 'warning' };

/** C9.1: what was emailed to the guest and whether it went out; the desk can send the confirmation again. */
function GuestEmails({ reservationId, emails, canSend }) {
    const { t } = useI18n();
    const { errors = {} } = usePage().props;
    const [sending, setSending] = useState(false);

    const send = () => {
        router.post(`/reservations/${reservationId}/emails/confirmation`, {}, {
            preserveScroll: true,
            onStart: () => setSending(true),
            onFinish: () => setSending(false),
        });
    };

    return (
        <section className={card}>
            <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                <h2 className="flex items-center gap-2 text-sm font-semibold text-zinc-900"><Mail aria-hidden="true" className="w-4 h-4 text-zinc-500" /> {t('guest_emails.title')}</h2>
                {canSend && (
                    <button type="button" onClick={send} disabled={sending} className={`${ghostBtn} disabled:opacity-50`}>
                        <Send aria-hidden="true" className="w-3.5 h-3.5" /> {t('guest_emails.send_confirmation')}
                    </button>
                )}
            </div>
            {errors.email && <p className="mb-2 text-[12px] text-rose-600" role="alert">{errors.email}</p>}
            {emails.length === 0 ? (
                <p className="text-[13px] text-zinc-500">{t('guest_emails.none')}</p>
            ) : (
                <ul className="divide-y divide-line-soft">
                    {emails.map((e) => (
                        <li key={e.id} className="py-2.5 text-[13px]">
                            <div className="flex items-center justify-between gap-2">
                                <span className="font-medium text-zinc-900">{t(`guest_emails.kinds.${e.kind}`)}</span>
                                <Pill tone={EMAIL_STATUS_TONE[e.status] ?? 'neutral'}>{t(`guest_emails.statuses.${e.status}`)}</Pill>
                            </div>
                            <div className="text-[12px] text-zinc-500 break-all">{e.recipient}</div>
                            <div className="text-[12px] text-zinc-400 tabular-nums">
                                {e.sent_at}{e.sent_by ? ` · ${e.sent_by}` : ''}
                            </div>
                            {e.error && <div className="text-[12px] text-rose-700 break-words">{e.error}</div>}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function FirstError({ errors, keys }) {
    const message = keys.map((k) => errors[k]).find(Boolean);
    return message ? <div className="text-[12px] text-rose-600" role="alert">{message}</div> : null;
}

function DetailsForm({ reservation, sourceOptions, segmentOptions = [], canEditOccupancy, t, onDone }) {
    const form = useForm({
        adults: reservation.adults,
        children: reservation.children,
        source: reservation.source,
        notes: reservation.notes ?? '',
        group_name: reservation.group_name ?? '',
        market_segment_id: reservation.market_segment?.id ?? '',
    });

    const submit = (e) => {
        e.preventDefault();
        form.post(`/reservations/${reservation.id}/details`, { preserveScroll: true, onSuccess: onDone });
    };

    return (
        <form onSubmit={submit} className="mt-4 p-3 rounded-lg border border-line bg-surface-muted space-y-3">
            <div className="grid grid-cols-3 gap-3">
                <div>
                    <label htmlFor="adults" className={label}>{t('reservation_detail.adults')}</label>
                    <input id="adults" type="number" min="1" max="20" value={form.data.adults} disabled={!canEditOccupancy}
                        onChange={(e) => form.setData('adults', e.target.value)} className={inputBase} required />
                </div>
                <div>
                    <label htmlFor="children" className={label}>{t('reservation_detail.children')}</label>
                    <input id="children" type="number" min="0" max="20" value={form.data.children} disabled={!canEditOccupancy}
                        onChange={(e) => form.setData('children', e.target.value)} className={inputBase} required />
                </div>
                <div>
                    <label htmlFor="source" className={label}>{t('reservation_detail.source')}</label>
                    <select id="source" value={form.data.source} disabled={!canEditOccupancy}
                        onChange={(e) => form.setData('source', e.target.value)} className={inputBase}>
                        {sourceOptions.map((option) => (
                            <option key={option} value={option}>{sourceLabel(option)}</option>
                        ))}
                    </select>
                </div>
            </div>
            <div className={segmentOptions.length > 0 ? 'grid grid-cols-1 sm:grid-cols-2 gap-3' : ''}>
                <div>
                    <label htmlFor="group_name" className={label}>{t('reservation_detail.group_name')}</label>
                    <input id="group_name" maxLength={120} value={form.data.group_name} disabled={!canEditOccupancy}
                        placeholder={t('reservation_detail.group_name_placeholder')}
                        onChange={(e) => form.setData('group_name', e.target.value)} className={inputBase} />
                </div>
                {segmentOptions.length > 0 && (
                    <div>
                        <label htmlFor="market_segment_id" className={label}>{t('reservation_detail.segment')}</label>
                        <select id="market_segment_id" value={form.data.market_segment_id} disabled={!canEditOccupancy}
                            onChange={(e) => form.setData('market_segment_id', e.target.value)} className={inputBase}>
                            <option value="">{t('reservation_detail.no_segment')}</option>
                            {segmentOptions.map((segment) => (
                                <option key={segment.id} value={segment.id}>{segment.name} ({segment.code})</option>
                            ))}
                        </select>
                    </div>
                )}
            </div>
            <div>
                <label htmlFor="notes" className={label}>{t('reservation_detail.notes')}</label>
                <textarea id="notes" rows={3} maxLength={2000} value={form.data.notes}
                    onChange={(e) => form.setData('notes', e.target.value)} className={inputBase} />
            </div>
            {!canEditOccupancy && <p className="text-[12px] text-zinc-500">{t('reservation_detail.closed_notes_only')}</p>}
            <FirstError errors={form.errors} keys={['details', 'adults', 'children', 'source', 'group_name', 'market_segment_id', 'notes']} />
            <div className="flex gap-2">
                <button type="submit" disabled={form.processing} className={primaryBtn}>{t('reservation_detail.save')}</button>
                <button type="button" onClick={onDone} className={secondaryBtn}>{t('common.cancel')}</button>
            </div>
        </form>
    );
}

function GuestForm({ url, initial, submitLabel, t, onDone }) {
    const form = useForm({
        first_name: initial.first_name ?? '',
        last_name: initial.last_name ?? '',
        email: initial.email ?? '',
        phone: initial.phone ?? '',
    });

    const submit = (e) => {
        e.preventDefault();
        form.post(url, { preserveScroll: true, onSuccess: () => { form.reset(); onDone(); } });
    };

    return (
        <form onSubmit={submit} className="space-y-2 p-3 rounded-lg border border-line bg-surface-muted">
            <div className="grid grid-cols-2 gap-2">
                <input aria-label={t('reservation_detail.first_name')} placeholder={t('reservation_detail.first_name')} value={form.data.first_name}
                    onChange={(e) => form.setData('first_name', e.target.value)} className={inputBase} required maxLength={100} />
                <input aria-label={t('reservation_detail.last_name')} placeholder={t('reservation_detail.last_name')} value={form.data.last_name}
                    onChange={(e) => form.setData('last_name', e.target.value)} className={inputBase} required maxLength={100} />
            </div>
            <input type="email" aria-label={t('reservation_detail.email')} placeholder={t('reservation_detail.email')} value={form.data.email}
                onChange={(e) => form.setData('email', e.target.value)} className={inputBase} maxLength={160} />
            <input aria-label={t('reservation_detail.phone')} placeholder={t('reservation_detail.phone')} value={form.data.phone}
                onChange={(e) => form.setData('phone', e.target.value)} className={inputBase} maxLength={40} />
            <FirstError errors={form.errors} keys={['guests', 'first_name', 'last_name', 'email', 'phone']} />
            <div className="flex gap-2">
                <button type="submit" disabled={form.processing} className={primaryBtn}>{submitLabel}</button>
                <button type="button" onClick={onDone} className={secondaryBtn}>{t('common.cancel')}</button>
            </div>
        </form>
    );
}

/** Adds a room for the whole stay; a custom nightly price is offered only to rate managers. */
function AddRoomForm({ reservationId, options, canSetRate, currency, t, onDone }) {
    const firstAvailable = options.find((o) => o.available > 0);
    const form = useForm({ room_type_id: firstAvailable?.room_type_id ?? '', room_id: '', rate_minor: '' });
    const selected = options.find((o) => String(o.room_type_id) === String(form.data.room_type_id));

    const submit = (e) => {
        e.preventDefault();
        form.transform((data) => ({
            room_type_id: data.room_type_id,
            room_id: data.room_id || null,
            rate_minor: canSetRate && data.rate_minor !== '' ? data.rate_minor : null,
        }));
        form.post(`/reservations/${reservationId}/rooms`, { preserveScroll: true, onSuccess: onDone });
    };

    return (
        <form onSubmit={submit} className="mt-3 p-3 rounded-lg border border-line bg-surface-muted space-y-2">
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                <div>
                    <label htmlFor="add_room_type" className={label}>{t('reservation_detail.room_type')}</label>
                    <select id="add_room_type" value={form.data.room_type_id} required
                        onChange={(e) => form.setData({ ...form.data, room_type_id: e.target.value, room_id: '' })} className={inputBase}>
                        {options.map((o) => (
                            <option key={o.room_type_id} value={o.room_type_id} disabled={o.available === 0}>
                                {o.room_type} · {t('reservation_detail.available_units').replace(':count', o.available)}
                            </option>
                        ))}
                    </select>
                </div>
                <div>
                    <label htmlFor="add_room_id" className={label}>{t('reservation_detail.room')}</label>
                    <select id="add_room_id" value={form.data.room_id} onChange={(e) => form.setData('room_id', e.target.value)} className={inputBase}>
                        <option value="">{t('reservation_detail.unassigned')}</option>
                        {(selected?.free_rooms ?? []).map((r) => (
                            <option key={r.id} value={r.id}>{r.room_number}</option>
                        ))}
                    </select>
                </div>
                {canSetRate && (
                    <div>
                        <label htmlFor="add_rate" className={label}>{t('reservation_detail.group_rate')}</label>
                        <input id="add_rate" type="number" min="0" value={form.data.rate_minor}
                            placeholder={selected ? String(selected.base_rate_minor) : ''}
                            onChange={(e) => form.setData('rate_minor', e.target.value)} className={`${inputBase}`} />
                    </div>
                )}
            </div>
            <p className="text-[12px] text-zinc-500">
                {t('reservation_detail.add_room_hint').replace(':currency', currency)}
            </p>
            <FirstError errors={form.errors} keys={['rooms', 'room_type_id', 'room_id', 'rate_minor']} />
            <div className="flex gap-2">
                <button type="submit" disabled={form.processing || !form.data.room_type_id} className={primaryBtn}>{t('reservation_detail.add_room')}</button>
                <button type="button" onClick={onDone} className={secondaryBtn}>{t('common.cancel')}</button>
            </div>
        </form>
    );
}

function ReleaseRoomForm({ reservationId, room, t, onDone }) {
    const form = useForm({ reason: '' });

    const submit = (e) => {
        e.preventDefault();
        form.post(`/reservations/${reservationId}/rooms/${room.id}/release`, { preserveScroll: true, onSuccess: onDone });
    };

    return (
        <form onSubmit={submit} className="my-2 p-3 rounded-lg border border-rose-200 bg-rose-50 space-y-2">
            <p className="text-[12px] text-rose-900">
                {t('reservation_detail.release_room_confirm').replace(':room', room.room_number ?? room.room_type)}
            </p>
            <input value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} maxLength={250} required
                placeholder={t('reservation_detail.reason_placeholder')} className={inputBase} />
            <FirstError errors={form.errors} keys={['rooms', 'reason']} />
            <div className="flex gap-2">
                <button type="submit" disabled={form.processing} className="px-3.5 py-2 rounded-lg bg-rose-700 hover:bg-rose-800 text-white text-[13px] font-medium disabled:opacity-50">
                    {t('reservation_detail.release_room')}
                </button>
                <button type="button" onClick={onDone} className={secondaryBtn}>{t('common.cancel')}</button>
            </div>
        </form>
    );
}

function MoveRoomForm({ reservationId, room, t, onDone }) {
    const form = useForm({ target_room_id: room.move_candidates[0]?.id ?? '', rate_policy: 'keep' });
    const target = room.move_candidates.find((c) => String(c.id) === String(form.data.target_room_id));
    const selectCls =
        'w-full px-3 py-2 rounded-lg border border-line-strong bg-white text-[13px] focus:outline-none focus:border-zinc-900';

    if (room.move_candidates.length === 0) {
        return (
            <div className="text-[12px] text-zinc-500 py-2">
                {t('reservation_detail.no_free_rooms')}{' '}
                <button type="button" onClick={onDone} className="underline">{t('common.close')}</button>
            </div>
        );
    }

    const submit = (e) => {
        e.preventDefault();
        form.post(`/reservations/${reservationId}/rooms/${room.id}/move`, { preserveScroll: true, onSuccess: onDone });
    };

    return (
        <form onSubmit={submit} className="py-2 space-y-2">
            <select
                value={form.data.target_room_id}
                onChange={(e) => form.setData('target_room_id', e.target.value)}
                className={selectCls}
                aria-label={t('reservation_detail.target_room')}
            >
                {room.move_candidates.map((c) => (
                    <option key={c.id} value={c.id}>
                        {c.room_number} · {c.room_type}{c.same_type ? '' : ` (${t('reservation_detail.other_type')})`}
                    </option>
                ))}
            </select>
            {target && !target.same_type && (
                <div className="flex flex-col gap-1 text-[12px] text-zinc-700">
                    <label className="inline-flex items-center gap-1.5">
                        <input type="radio" name={`rate_policy_${room.id}`} checked={form.data.rate_policy === 'keep'} onChange={() => form.setData('rate_policy', 'keep')} />
                        {t('reservation_detail.rate_keep')}
                    </label>
                    <label className="inline-flex items-center gap-1.5">
                        <input type="radio" name={`rate_policy_${room.id}`} checked={form.data.rate_policy === 'reprice'} onChange={() => form.setData('rate_policy', 'reprice')} />
                        {t('reservation_detail.rate_reprice')}
                    </label>
                </div>
            )}
            {(form.errors.room || form.errors.rate_policy || form.errors.target_room_id) && (
                <div className="text-[12px] text-rose-600" role="alert">{form.errors.room || form.errors.rate_policy || form.errors.target_room_id}</div>
            )}
            <div className="flex gap-2">
                <button type="submit" disabled={form.processing} className="px-2.5 py-1 rounded-lg bg-zinc-900 hover:bg-zinc-800 text-white text-[12px] font-medium disabled:opacity-50">
                    {t('reservation_detail.move_room')}
                </button>
                <button type="button" onClick={onDone} className="px-2.5 py-1 rounded-lg border border-line-strong bg-white text-zinc-700 text-[12px] font-medium">
                    {t('common.cancel')}
                </button>
            </div>
        </form>
    );
}

function ChangeDatesForm({ reservation, actions, businessDate, t, onDone }) {
    const form = useForm({ check_in_date: reservation.check_in_date, check_out_date: reservation.check_out_date });
    const inputCls =
        'w-full px-3 py-2 rounded-lg border border-line-strong bg-white text-[13px] focus:outline-none focus:border-zinc-900 disabled:bg-zinc-50 disabled:text-zinc-500';

    const submit = (e) => {
        e.preventDefault();
        form.post(`/reservations/${reservation.id}/dates`, { preserveScroll: true, onSuccess: onDone });
    };

    return (
        <form onSubmit={submit} className="mt-4 p-3 rounded-lg border border-line bg-surface-muted space-y-3">
            <div className="grid grid-cols-2 gap-3">
                <div>
                    <label htmlFor="change_check_in" className={label}>{t('reservation_detail.check_in')}</label>
                    <input
                        id="change_check_in"
                        type="date"
                        value={form.data.check_in_date}
                        min={businessDate}
                        disabled={!actions.can_change_check_in}
                        onChange={(e) => form.setData('check_in_date', e.target.value)}
                        className={inputCls}
                        required
                    />
                </div>
                <div>
                    <label htmlFor="change_check_out" className={label}>{t('reservation_detail.check_out')}</label>
                    <input
                        id="change_check_out"
                        type="date"
                        value={form.data.check_out_date}
                        min={form.data.check_in_date}
                        onChange={(e) => form.setData('check_out_date', e.target.value)}
                        className={inputCls}
                        required
                    />
                </div>
            </div>
            {!actions.can_change_check_in && <p className="text-[12px] text-zinc-500">{t('reservation_detail.in_house_departure_only')}</p>}
            <p className="text-[12px] text-zinc-500">{t('reservation_detail.reprice_note')}</p>
            {(form.errors.dates || form.errors.check_out_date || form.errors.check_in_date) && (
                <div className="text-[13px] text-rose-600" role="alert">
                    {form.errors.dates || form.errors.check_out_date || form.errors.check_in_date}
                </div>
            )}
            <div className="flex gap-2">
                <button type="submit" disabled={form.processing} className="px-3 py-1.5 rounded-lg bg-zinc-900 hover:bg-zinc-800 text-white text-[12px] font-medium disabled:opacity-50">
                    {t('reservation_detail.save_dates')}
                </button>
                <button type="button" onClick={onDone} className="px-3 py-1.5 rounded-lg border border-line-strong bg-white text-zinc-700 text-[12px] font-medium">
                    {t('common.cancel')}
                </button>
            </div>
        </form>
    );
}

export default function ReservationShow({ reservation, guest, additional_guests, rooms, folios, payments, history, actions, business_date, source_options, segment_options = [], totals = null, policy = null, fees = null, deposit = null, add_room_options = [], promo = null, addons = [], emails = [], can_send_confirmation = false }) {
    const [editingDates, setEditingDates] = useState(false);
    const [editingDetails, setEditingDetails] = useState(false);
    const [editingGuest, setEditingGuest] = useState(false);
    const [addingGuest, setAddingGuest] = useState(false);
    const [movingRoomId, setMovingRoomId] = useState(null);
    const [releasingRoomId, setReleasingRoomId] = useState(null);
    const [addingRoom, setAddingRoom] = useState(false);
    const { errors = {} } = usePage().props;
    const { t, locale } = useI18n();
    const currency = reservation.currency_code || 'IDR';
    const totalBalance = folios.reduce((sum, f) => sum + Number(f.balance_minor || 0), 0);
    const activeRooms = rooms.filter((room) => room.status === 'active');
    const longDate = (iso) => formatDate(iso, locale, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
    const historyLabel = (action) => {
        const key = `reservation_detail.history_actions.${String(action).replace('reservation.', '')}`;
        const translated = t(key);
        return translated === key ? action : translated;
    };

    return (
        <AppLayout title={`${t('reservation_detail.title')} ${reservation.confirmation_code}`}>
            <div className="mb-5 space-y-3">
                <Link href="/reservations" className="inline-flex items-center gap-1.5 text-[13px] text-zinc-500 hover:text-zinc-900">
                    <ArrowLeft aria-hidden="true" className="w-4 h-4" /> {t('reservation_detail.back')}
                </Link>
                <section className="bg-white rounded-card border border-line p-5 flex flex-col lg:flex-row lg:items-center gap-5" aria-label={t('resv_detail_v2.summary_label')}>
                    <div className="flex items-start gap-3.5 min-w-0 flex-1">
                        <Avatar name={guest?.full_name || reservation.confirmation_code} />
                        <div className="min-w-0">
                            <div className="flex flex-wrap items-center gap-2">
                                <h1 className="text-lg font-semibold text-zinc-950 leading-7">{guest?.full_name || reservation.confirmation_code}</h1>
                                <ReservationStatus status={reservation.status} />
                                {guest?.is_vip && <Pill tone="warning" icon={BadgeCheck}>{t('guests.vip')}</Pill>}
                                {guest?.is_blacklisted && <Pill tone="danger" icon={TriangleAlert}>{t('guests.blacklisted')}</Pill>}
                            </div>
                            <p className="mt-1 text-[13px] text-zinc-500">
                                <span className="tabular-nums text-zinc-700">{reservation.confirmation_code}</span>
                                {' · '}<span className="tabular-nums">{formatStay(reservation.check_in_date, reservation.check_out_date, locale)}</span>
                                {' · '}{t('reservations_v2.nights').replace(':count', reservation.nights)}
                                {' · '}{sourceLabel(reservation.source, locale)}
                                {reservation.group_name && <>{' · '}<span className="text-sky-800">{reservation.group_name}</span></>}
                            </p>
                            <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                {activeRooms.map((room) => (room.room_number
                                    ? <span key={room.id} className="rounded-lg bg-zinc-100 px-1.5 py-0.5 text-[12px] font-semibold text-zinc-800 tabular-nums" title={room.room_type}>{room.room_number}</span>
                                    : <Pill key={room.id} tone="warning">{t('reservations_v2.no_room')}</Pill>))}
                                {activeRooms.length > 0 && <span className="text-[12px] text-zinc-500">{[...new Set(activeRooms.map((r) => r.room_type))].join(', ')}</span>}
                            </div>
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center justify-between lg:justify-end gap-5 lg:pl-5 lg:border-l lg:border-line-soft">
                        <div className="lg:text-right">
                            <div className="text-[12px] text-zinc-500">{t('reservation_detail.balance')}</div>
                            <div className={`text-xl font-semibold tabular-nums ${totalBalance > 0 ? 'text-rose-700' : totalBalance < 0 ? 'text-sky-800' : 'text-zinc-950'}`}>
                                {formatMoney(Math.abs(totalBalance), currency)}
                            </div>
                            <div className={`text-[12px] ${totalBalance > 0 ? 'text-rose-700' : totalBalance < 0 ? 'text-sky-800' : 'text-zinc-500'}`}>
                                {totalBalance > 0 ? t('reservations_v2.owed') : totalBalance < 0 ? t('front_desk.credit') : t('resv_detail_v2.nothing_open')}
                            </div>
                        </div>
                        {(actions.can_check_in || actions.can_check_out) && (
                            <div className="flex items-center gap-2">
                                {actions.can_check_in && (
                                    <Link href={`/reservations/${reservation.id}/check-in`}
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-emerald-700 hover:bg-emerald-800 px-3.5 py-2 text-[13px] font-medium text-white">
                                        <LogIn aria-hidden="true" className="w-4 h-4" /> {t('reservations.check_in')}
                                    </Link>
                                )}
                                {actions.can_check_out && (
                                    <Link href={`/reservations/${reservation.id}/check-out`}
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-zinc-900 hover:bg-zinc-800 px-3.5 py-2 text-[13px] font-medium text-white">
                                        <LogOut aria-hidden="true" className="w-4 h-4" /> {t('reservations.check_out')}
                                    </Link>
                                )}
                            </div>
                        )}
                    </div>
                </section>
            </div>

            <div className="grid grid-cols-1 xl:grid-cols-12 gap-5 items-start">
                <div className="xl:col-span-8 space-y-5">
                    <section className={card}>
                        <div className="flex flex-wrap items-center justify-between gap-x-3">
                            <h2 className={cardTitle}>{t('reservation_detail.stay')}</h2>
                            <div className="flex flex-wrap gap-2">
                            {actions.can_edit_details && !editingDetails && (
                                <button type="button" onClick={() => setEditingDetails(true)} className={`mb-3 ${ghostBtn}`}>
                                    <Pencil aria-hidden="true" className="w-3.5 h-3.5" /> {t('reservation_detail.edit_details')}
                                </button>
                            )}
                            {actions.can_change_dates && !editingDates && (
                                <button type="button" onClick={() => setEditingDates(true)} className={`mb-3 ${ghostBtn}`}>
                                    <CalendarRange aria-hidden="true" className="w-3.5 h-3.5" /> {t('reservation_detail.change_dates')}
                                </button>
                            )}
                            </div>
                        </div>
                        <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                            <Field name={t('reservation_detail.check_in')}><span className="tabular-nums">{longDate(reservation.check_in_date)}</span></Field>
                            <Field name={t('reservation_detail.check_out')}><span className="tabular-nums">{longDate(reservation.check_out_date)}</span></Field>
                            <Field name={t('reservation_detail.nights')}>{reservation.nights}</Field>
                            <Field name={t('reservation_detail.source')}>{sourceLabel(reservation.source, locale)}</Field>
                            {reservation.allotment && (
                                <Field name={t('reservation_detail.allotment')}>{reservation.allotment.name} <span className="text-zinc-500">({reservation.allotment.code})</span></Field>
                            )}
                            {reservation.market_segment && (
                                <Field name={t('reservation_detail.segment')}>{reservation.market_segment.name} <span className="text-zinc-500">({reservation.market_segment.code})</span></Field>
                            )}
                            {reservation.group_name && <Field name={t('reservation_detail.group_name')}>{reservation.group_name}</Field>}
                            <Field name={t('reservation_detail.occupancy')}>
                                {reservation.adults} {t('reservation_detail.adults').toLowerCase()} · {reservation.children} {t('reservation_detail.children').toLowerCase()}
                            </Field>
                            <Field name={t('reservation_detail.total_charges')}>{formatMoney(totals?.total_minor ?? reservation.estimated_total_minor, currency)}</Field>
                            <Field name={t('reservation_detail.booked_at')}>{formatDateTime(reservation.created_at, locale)}</Field>
                        </div>
                        {editingDetails && (
                            <DetailsForm
                                reservation={reservation}
                                sourceOptions={source_options}
                                segmentOptions={segment_options}
                                canEditOccupancy={actions.can_edit_occupancy}
                                t={t}
                                onDone={() => setEditingDetails(false)}
                            />
                        )}
                        {editingDates && (
                            <ChangeDatesForm
                                key={`${reservation.check_in_date}-${reservation.check_out_date}`}
                                reservation={reservation}
                                actions={actions}
                                businessDate={business_date}
                                t={t}
                                onDone={() => setEditingDates(false)}
                            />
                        )}
                        {reservation.notes && (
                            <div className="mt-4 px-3.5 py-2.5 rounded-lg bg-amber-50 text-[13px] text-amber-900 whitespace-pre-line">
                                <span className="font-semibold">{t('reservation_detail.notes')}:</span> {reservation.notes}
                            </div>
                        )}

                        <div className="mt-4 overflow-x-auto">
                            <table className="w-full min-w-[34rem] text-[13px]">
                                <thead>
                                    <tr className="text-left text-[12px] text-zinc-500 border-b border-line-soft">
                                        <th className="py-2 pr-3 font-medium">{t('reservation_detail.room_type')}</th>
                                        <th className="py-2 pr-3 font-medium">{t('reservation_detail.room')}</th>
                                        <th className="py-2 pr-3 font-medium">{t('reservation_detail.dates')}</th>
                                        <th className="py-2 pr-3 font-medium">{t('reservation_detail.nights')}</th>
                                        <th className="py-2 pr-3 font-medium">{t('reservation_detail.status')}</th>
                                        <th className="py-2 font-medium" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {rooms.map((room) => (
                                        <React.Fragment key={room.id}>
                                            <tr className="border-b border-line-soft last:border-0">
                                                <td className="py-2.5 pr-3 text-zinc-900">{room.room_type}</td>
                                                <td className="py-2.5 pr-3">
                                                    {room.room_number
                                                        ? <span className="rounded-lg bg-zinc-100 px-1.5 py-0.5 text-[12px] font-semibold text-zinc-800 tabular-nums">{room.room_number}</span>
                                                        : <Pill tone="warning">{t('reservations_v2.no_room')}</Pill>}
                                                </td>
                                                <td className="py-2.5 pr-3 text-zinc-600 whitespace-nowrap tabular-nums">{formatStay(room.check_in_date, room.check_out_date, locale)}</td>
                                                <td className="py-2.5 pr-3 tabular-nums">{room.nights}</td>
                                                <td className="py-2.5 pr-3"><Pill tone={room.status === 'active' ? 'success' : 'neutral'}>{statusLabel('stay', room.status)}</Pill></td>
                                                <td className="py-2.5 text-right whitespace-nowrap">
                                                    {actions.can_move_rooms && room.status === 'active' && movingRoomId !== room.id && (
                                                        <button type="button" onClick={() => setMovingRoomId(room.id)} className={ghostBtn}>
                                                            <ArrowRightLeft aria-hidden="true" className="w-3.5 h-3.5" /> {t('reservation_detail.move_room')}
                                                        </button>
                                                    )}
                                                    {actions.can_release_rooms && room.status === 'active' && releasingRoomId !== room.id && (
                                                        <button type="button" onClick={() => setReleasingRoomId(room.id)}
                                                            className="ml-1.5 inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-rose-200 bg-white hover:bg-rose-50 text-rose-700 text-[13px] font-medium">
                                                            <X aria-hidden="true" className="w-3.5 h-3.5" /> {t('reservation_detail.release_room')}
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                            {room.nightly_rates?.length > 0 && (
                                                <tr className="border-b border-line-soft last:border-0">
                                                    <td colSpan="6" className="pb-2">
                                                        <div className="flex flex-wrap gap-1.5">
                                                            {room.nightly_rates.map((night) => (
                                                                <span
                                                                    key={night.date}
                                                                    title={t('reservation_detail.locked_rate_hint')}
                                                                    className="px-2 py-0.5 rounded-full bg-surface-muted text-[12px] text-zinc-600 tabular-nums"
                                                                >
                                                                    {formatDate(night.date, locale, { day: 'numeric', month: 'short' })} · {formatMoney(night.rate_minor, currency)}
                                                                </span>
                                                            ))}
                                                        </div>
                                                    </td>
                                                </tr>
                                            )}
                                            {movingRoomId === room.id && (
                                                <tr>
                                                    <td colSpan="6">
                                                        <MoveRoomForm reservationId={reservation.id} room={room} t={t} onDone={() => setMovingRoomId(null)} />
                                                    </td>
                                                </tr>
                                            )}
                                            {releasingRoomId === room.id && (
                                                <tr>
                                                    <td colSpan="6">
                                                        <ReleaseRoomForm reservationId={reservation.id} room={room} t={t} onDone={() => setReleasingRoomId(null)} />
                                                    </td>
                                                </tr>
                                            )}
                                        </React.Fragment>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        {actions.can_add_rooms && (
                            addingRoom ? (
                                <AddRoomForm
                                    reservationId={reservation.id}
                                    options={add_room_options}
                                    canSetRate={actions.can_set_room_rate}
                                    currency={currency}
                                    t={t}
                                    onDone={() => setAddingRoom(false)}
                                />
                            ) : (
                                <button type="button" onClick={() => setAddingRoom(true)} className={`mt-3 ${linkBtn}`}>
                                    <Plus aria-hidden="true" className="w-4 h-4" /> {t('reservation_detail.add_room')}
                                </button>
                            )
                        )}
                    </section>

                    <section className={card}>
                        <h2 className={cardTitle}>{t('reservation_detail.folios')}</h2>
                        {folios.length === 0 ? (
                            <p className="text-[13px] text-zinc-500">{t('reservation_detail.no_folio')}</p>
                        ) : (
                            <ul className="divide-y divide-line-soft">
                                {folios.map((folio) => (
                                    <li key={folio.id} className="py-2.5 flex items-center justify-between gap-3">
                                        <div>
                                            <div className="text-[13px] font-medium text-zinc-900 tabular-nums">{folio.folio_number}</div>
                                            <div className="text-[12px] text-zinc-500">
                                                {folio.room_number
                                                    ? t('reservation_detail.room_folio').replace(':room', folio.room_number)
                                                    : folios.some((f) => f.room_number)
                                                        ? t('reservation_detail.master_folio')
                                                        : null}
                                                <span className={`ml-1 ${folio.balance_minor < 0 ? 'text-amber-700 font-medium' : ''}`}>{folioStatusLabel(folio.status, folio.balance_minor, locale)}</span>
                                            </div>
                                        </div>
                                        <div className="flex items-center gap-3">
                                            <span className={`text-[13px] font-semibold tabular-nums ${folio.balance_minor > 0 ? 'text-rose-700' : folio.balance_minor < 0 ? 'text-sky-800' : 'text-zinc-700'}`}>
                                                {formatMoney(folio.balance_minor, folio.currency_code || currency)}
                                            </span>
                                            {actions.can_open_folios && (
                                                <Link href={`/folios/${folio.id}`} className={ghostBtn}>
                                                    <ReceiptText aria-hidden="true" className="w-3.5 h-3.5" /> {t('reservation_detail.open_folio')}
                                                </Link>
                                            )}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                        {actions.can_split_folios_per_room && (
                            <div className="mt-3 pt-3 border-t border-line-soft">
                                <p className="text-[12px] text-zinc-500 mb-2">{t('reservation_detail.split_per_room_hint')}</p>
                                <button
                                    type="button"
                                    onClick={() => router.post(`/reservations/${reservation.id}/folios/per-room`, {}, { preserveScroll: true })}
                                    className="px-2.5 py-1 rounded-lg border border-line-strong bg-white hover:bg-surface-hover text-zinc-700 text-[12px] font-medium"
                                >
                                    {t('reservation_detail.split_per_room')}
                                </button>
                                {errors?.folios && <div className="mt-1 text-[12px] text-rose-600" role="alert">{errors.folios}</div>}
                            </div>
                        )}
                    </section>

                    <section className={card}>
                        <h2 className={cardTitle}>{t('reservation_detail.payments')}</h2>
                        {payments.length === 0 ? (
                            <p className="text-[13px] text-zinc-500">{t('reservation_detail.no_payments')}</p>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[34rem] text-[13px]">
                                    <thead>
                                        <tr className="text-left text-[12px] text-zinc-500 border-b border-line-soft">
                                            <th className="py-2 pr-3 font-medium">{t('reservation_detail.reference')}</th>
                                            <th className="py-2 pr-3 font-medium">{t('reservation_detail.type')}</th>
                                            <th className="py-2 pr-3 font-medium">{t('reservation_detail.status')}</th>
                                            <th className="py-2 text-right font-medium">{t('reservation_detail.amount')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {payments.map((p) => (
                                            <tr key={p.id} className="border-b border-line-soft last:border-0">
                                                <td className="py-2 pr-3 text-[12px]">{p.external_reference}</td>
                                                <td className="py-2 pr-3 text-zinc-600">
                                                    {p.capture_method === 'manual' ? t('reservation_detail.card_hold') : t('reservation_detail.payment_link')}
                                                    {p.purpose && p.purpose !== 'payment' ? ` · ${p.purpose}` : ''}
                                                </td>
                                                <td className="py-2 pr-3"><Pill tone={['paid', 'settled', 'captured', 'authorized', 'succeeded'].includes(p.status) ? 'success' : ['failed', 'expired', 'cancelled', 'voided'].includes(p.status) ? 'neutral' : 'warning'}>{statusLabel('payment', p.status)}</Pill></td>
                                                <td className="py-2 text-right tabular-nums">
                                                    {formatMoney(p.capture_method === 'manual' ? (p.captured_amount_minor || p.authorized_amount_minor || p.amount_minor) : p.amount_minor, p.currency || currency)}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </section>
                </div>

                <div className="xl:col-span-4 space-y-5">
                    <section className={card}>
                        <div className="flex flex-wrap items-center justify-between gap-x-3">
                            <h2 className={cardTitle}>{t('reservation_detail.guest')}</h2>
                            {guest && actions.can_edit_guests && !editingGuest && (
                                <button type="button" onClick={() => setEditingGuest(true)} className={`mb-3 ${linkBtn}`}>
                                    <Pencil aria-hidden="true" className="w-3.5 h-3.5" /> {t('reservation_detail.edit')}
                                </button>
                            )}
                        </div>
                        {guest && editingGuest && (
                            <GuestForm
                                url={`/reservations/${reservation.id}/guest`}
                                initial={guest}
                                submitLabel={t('reservation_detail.save')}
                                t={t}
                                onDone={() => setEditingGuest(false)}
                            />
                        )}
                        {guest && !editingGuest ? (
                            <div className="space-y-3">
                                <div className="flex items-center gap-2.5">
                                    <Avatar name={guest.full_name} size="sm" />
                                    <Link href={`/guests/${guest.id}`} className="text-sm font-semibold text-zinc-950 underline-offset-2 hover:underline">{guest.full_name}</Link>
                                </div>
                                <GuestAlert guest={guest} t={t} />
                                <Field name={t('reservation_detail.email')}>{guest.email}</Field>
                                <Field name={t('reservation_detail.phone')}>{guest.phone}</Field>
                                <Field name={t('reservation_detail.id_document')}>
                                    {guest.has_id_document
                                        ? `${String(guest.doc_type || '').toUpperCase()} ${guest.issuing_country ? `(${guest.issuing_country})` : ''}`
                                        : t('reservation_detail.no_id_document')}
                                </Field>
                            </div>
                        ) : (
                            !guest && <p className="text-[13px] text-zinc-500">-</p>
                        )}

                        <div className="mt-4 pt-3 border-t border-line-soft">
                            <div className={label}>{t('reservation_detail.additional_guests')}</div>
                            {additional_guests.length === 0 ? (
                                <p className="text-[12px] text-zinc-400 mt-1">{t('reservation_detail.no_additional_guests')}</p>
                            ) : (
                                <ul className="mt-1 space-y-1">
                                    {additional_guests.map((g) => (
                                        <li key={g.id} className="flex items-center justify-between text-[13px] text-zinc-900">
                                            <span>{g.full_name}</span>
                                            {actions.can_edit_guests && (
                                                <button
                                                    type="button"
                                                    onClick={() => router.post(`/reservations/${reservation.id}/guests/${g.id}/remove`, {}, { preserveScroll: true })}
                                                    className="text-[12px] text-rose-700 hover:underline"
                                                >
                                                    {t('reservation_detail.remove')}
                                                </button>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {actions.can_edit_guests && (
                                addingGuest ? (
                                    <div className="mt-2">
                                        <GuestForm
                                            url={`/reservations/${reservation.id}/guests`}
                                            initial={{}}
                                            submitLabel={t('reservation_detail.add_guest')}
                                            t={t}
                                            onDone={() => setAddingGuest(false)}
                                        />
                                    </div>
                                ) : (
                                    <button type="button" onClick={() => setAddingGuest(true)} className={`mt-2 ${linkBtn}`}>
                                        <UserPlus aria-hidden="true" className="w-4 h-4" /> {t('reservation_detail.add_guest')}
                                    </button>
                                )
                            )}
                        </div>
                    </section>

                    <section className={card}>
                        <h2 className={cardTitle}>{t('policy.title')}</h2>
                        <PolicySummary policy={policy} deposit={deposit} currency={currency} t={t} />
                        {promo && (
                            <div className="mt-3 rounded-lg bg-emerald-50 px-3 py-2 text-[12px] text-emerald-800">
                                {t('reservation_detail.promo_used')
                                    .replace(':code', promo.code)
                                    .replace(':amount', formatMoney(promo.discount_minor, currency))}
                                {promo.name ? ` (${promo.name})` : ''}
                            </div>
                        )}
                    </section>

                    {addons.length > 0 && (
                        <section className={card}>
                            <h2 className={cardTitle}>{t('reservation_detail.addons_title')}</h2>
                            <ul className="divide-y divide-line-soft text-[13px]">
                                {addons.map((addon) => (
                                    <li key={addon.id} className="flex items-start justify-between gap-3 py-1.5">
                                        <div>
                                            <div className="font-medium text-zinc-900">{addon.name}</div>
                                            <div className="text-[12px] text-zinc-500">
                                                {addon.quantity} × {formatMoney(addon.unit_price_minor, currency)} · {t(`items.pricing.${addon.pricing}`)}
                                            </div>
                                        </div>
                                        <span className="tabular-nums text-zinc-900">{formatMoney(addon.subtotal_minor, currency)}</span>
                                    </li>
                                ))}
                            </ul>
                            <p className="mt-2 text-[12px] text-zinc-500">{t('reservation_detail.addons_hint')}</p>
                        </section>
                    )}

                    {(actions.can_cancel || actions.can_no_show) && (
                        <section className={card}>
                            <h2 className={cardTitle}>{t('reservation_detail.other_actions')}</h2>
                            <div className="space-y-3">
                                {actions.can_no_show && (
                                    <PolicyAction
                                        t={t}
                                        url={`/reservations/${reservation.id}/no-show`}
                                        labelText={t('reservation_detail.mark_no_show')}
                                        confirmText={t('reservation_detail.confirm_no_show')}
                                        feeMinor={fees?.no_show?.amount_minor ?? 0}
                                        feeLabel={t('policy.no_show_fee')}
                                        canWaive={actions.can_waive_fee}
                                        currency={currency}
                                        className="px-3.5 py-2 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-[13px] font-medium disabled:opacity-50"
                                    />
                                )}
                                {actions.can_cancel && (
                                    <PolicyAction
                                        t={t}
                                        url={`/reservations/${reservation.id}/cancel`}
                                        labelText={t('reservation_detail.cancel_reservation')}
                                        confirmText={t('reservation_detail.confirm_cancel')}
                                        feeMinor={fees?.cancellation?.amount_minor ?? 0}
                                        feeLabel={t('policy.cancellation_fee')}
                                        canWaive={actions.can_waive_fee}
                                        currency={currency}
                                        className="px-3.5 py-2 rounded-lg bg-rose-700 hover:bg-rose-800 text-white text-[13px] font-medium disabled:opacity-50"
                                    />
                                )}
                            </div>
                        </section>
                    )}

                    <GuestEmails reservationId={reservation.id} emails={emails} canSend={can_send_confirmation} />

                    <section className={card}>
                        <h2 className={`${cardTitle} flex items-center gap-2`}><History aria-hidden="true" className="w-4 h-4 text-zinc-500" /> {t('reservation_detail.history')}</h2>
                        <ol className="relative space-y-3 before:absolute before:left-[3px] before:top-2 before:bottom-2 before:w-px before:bg-line">
                            {history.map((h, i) => (
                                <li key={i} className="relative pl-4">
                                    <span className="absolute left-0 top-1.5 w-[7px] h-[7px] rounded-full bg-zinc-400 ring-2 ring-white" />
                                    <div className="text-[13px] text-zinc-900">{historyLabel(h.action)}</div>
                                    <div className="text-[12px] text-zinc-500">
                                        {formatDateTime(h.at, locale)}
                                        {h.actor_name ? ` · ${h.actor_name}` : ''}
                                        {h.details?.source ? ` · ${sourceLabel(h.details.source, locale)}` : ''}
                                    </div>
                                    {h.details?.reason && <div className="text-[12px] text-zinc-600 italic">{h.details.reason}</div>}
                                    {h.details?.fee_minor > 0 && (
                                        <div className="text-[12px] text-zinc-600">{t('policy.fee_posted')}: {formatMoney(h.details.fee_minor, currency)}</div>
                                    )}
                                    {h.details?.fee_waived && (
                                        <div className="text-[12px] text-zinc-600">{t('policy.fee_waived')}: {formatMoney(h.details.waived_fee_minor ?? 0, currency)}</div>
                                    )}
                                    {h.details?.from?.room_number !== undefined && h.details?.to?.room_number !== undefined && (
                                        <div className="text-[12px] text-zinc-600">
                                            {h.details.from.room_number ?? '-'} ({h.details.from.room_type}) &rarr; {h.details.to.room_number} ({h.details.to.room_type})
                                            {h.details.rate_policy ? ` · ${t(`reservation_detail.rate_policy_${h.details.rate_policy}`)}` : ''}
                                        </div>
                                    )}
                                    {h.details?.from?.check_in_date && h.details?.to?.check_in_date && (
                                        <div className="text-[12px] text-zinc-600">
                                            {h.details.from.check_in_date} &rarr; {h.details.from.check_out_date}
                                            {' ⇒ '}
                                            {h.details.to.check_in_date} &rarr; {h.details.to.check_out_date}
                                        </div>
                                    )}
                                </li>
                            ))}
                        </ol>
                    </section>
                </div>
            </div>
        </AppLayout>
    );
}
