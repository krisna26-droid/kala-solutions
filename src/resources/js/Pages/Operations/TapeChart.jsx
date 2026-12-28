import React, { useEffect, useMemo, useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import CloseButton from '../../Components/CloseButton';
import FormErrors from '../../Components/FormErrors';
import ReservationStatus from '../../Components/ReservationStatus';
import { useTapeChartRealtime } from '../../hooks/useTapeChartRealtime';
import { formatDate, formatStay } from '../../lib/dates';
import { formatMoney, statusLabel, useI18n } from '../../i18n';

// Soft fills with a strong edge: readable dark text, and the colour still tells the status at a glance.
const STATUS_COLORS = {
    confirmed: 'bg-sky-100 hover:bg-sky-200 text-sky-950',
    checked_in: 'bg-emerald-100 hover:bg-emerald-200 text-emerald-950',
    checked_out: 'bg-zinc-100 hover:bg-zinc-200 text-zinc-600',
    cancelled: 'bg-rose-50 text-rose-700',
};

const STATUS_EDGE = {
    confirmed: 'shadow-[inset_3px_0_0_var(--color-sky-600)]',
    checked_in: 'shadow-[inset_3px_0_0_var(--color-emerald-600)]',
    checked_out: 'shadow-[inset_3px_0_0_var(--color-zinc-400)]',
    cancelled: 'shadow-[inset_3px_0_0_var(--color-rose-500)]',
};

const LEGEND = [
    ['confirmed', 'tape_page.confirmed', 'bg-sky-100 shadow-[inset_3px_0_0_var(--color-sky-600)]'],
    ['checked_in', 'tape_page.in_house', 'bg-emerald-100 shadow-[inset_3px_0_0_var(--color-emerald-600)]'],
    ['checked_out', 'tape_page.checked_out', 'bg-zinc-100 shadow-[inset_3px_0_0_var(--color-zinc-400)]'],
    ['ooo', 'tape_page.ooo', 'bg-rose-100 shadow-[inset_3px_0_0_var(--color-rose-500)]'],
];

const HK_DOT = {
    inspected: 'bg-emerald-500',
    clean: 'bg-sky-500',
    dirty: 'bg-amber-400',
    out_of_order: 'bg-rose-500',
    ooo: 'bg-rose-500',
};

function addDays(dateStr, delta) {
    const d = new Date(`${dateStr}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + delta);
    return d.toISOString().slice(0, 10);
}

function dayOf(dateStr) {
    return new Date(`${dateStr}T00:00:00Z`);
}

/** Short weekday and day/month in the staff's language, e.g. "Sen 22/12". */
function useDateLabels(locale) {
    return useMemo(() => {
        const tag = locale === 'en' ? 'en-GB' : 'id-ID';
        const weekday = new Intl.DateTimeFormat(tag, { weekday: 'short', timeZone: 'UTC' });
        return (dateStr) => ({
            weekday: weekday.format(dayOf(dateStr)).replace('.', ''),
            day: `${dateStr.slice(8, 10)}/${dateStr.slice(5, 7)}`,
            weekend: [0, 6].includes(dayOf(dateStr).getUTCDay()),
        });
    }, [locale]);
}

export default function TapeChart({ property, matrix, openTickets, recentPayments, channels, outOfService = [], canOpenFolios = false }) {
    const { t, locale } = useI18n();
    const label = useDateLabels(locale);
    const businessDate = property.current_business_date;
    const unassigned = matrix.unassigned ?? [];
    const oos = useMemo(() => new Set(outOfService), [outOfService]);

    const [draggedResRoomId, setDraggedResRoomId] = useState(null);
    const [dropTargetRoomId, setDropTargetRoomId] = useState(null);
    const [selecting, setSelecting] = useState(null);
    const [quickBookModal, setQuickBookModal] = useState(null);
    const [selectedRes, setSelectedRes] = useState(null);
    const [drawerMoveRoomId, setDrawerMoveRoomId] = useState('');
    const [showOps, setShowOps] = useState(false);
    const [busy, setBusy] = useState(false);

    useTapeChartRealtime(property?.id, () => {
        router.reload({ only: ['matrix', 'openTickets', 'outOfService'], preserveScroll: true });
    });

    useEffect(() => {
        if (!selectedRes && !quickBookModal) return undefined;
        const onKeyDown = (e) => { if (e.key === 'Escape') { setSelectedRes(null); setQuickBookModal(null); } };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [selectedRes, quickBookModal]);

    const qbForm = useForm({ first_name: '', last_name: '', email: '', room_id: '', check_in_date: '', check_out_date: '' });

    // Rooms free each night: active rooms without a booking or block, less rooms booked by type only.
    const freeByDate = useMemo(() => {
        const out = {};
        matrix.dates.forEach((d) => {
            const taken = matrix.rooms.filter((room) => room.cells?.[d]).length;
            const open = unassigned.filter((u) => u.check_in_date <= d && u.check_out_date > d).length;
            out[d] = Math.max(0, matrix.rooms.length - taken - open);
        });
        return out;
    }, [matrix, unassigned]);

    const navigateDates = (newStart, newDays = matrix.days) => {
        router.get('/tape-chart', { start_date: newStart, days: newDays }, { preserveScroll: true });
    };

    const moveTo = (reservationRoomId, targetRoomId, onSuccess) => {
        setBusy(true);
        router.post('/tape-chart/move', { reservation_room_id: reservationRoomId, target_room_id: targetRoomId }, {
            preserveScroll: true,
            onSuccess,
            onFinish: () => { setBusy(false); setDraggedResRoomId(null); },
        });
    };

    const handleDropOnRoom = (room) => {
        setDropTargetRoomId(null);
        if (!draggedResRoomId) return;
        moveTo(draggedResRoomId, room.room_id);
    };

    const openQuickBooking = (room, d1, d2) => {
        const [start, end] = d1 <= d2 ? [d1, d2] : [d2, d1];
        const checkOut = addDays(end, 1);
        qbForm.clearErrors();
        qbForm.setData({ first_name: '', last_name: '', email: '', room_id: room.room_id, check_in_date: start, check_out_date: checkOut });
        setQuickBookModal({ room, checkIn: start, checkOut });
    };

    const handleMouseUp = () => {
        if (selecting) {
            openQuickBooking(selecting.room, selecting.startDate, selecting.endDate);
            setSelecting(null);
        }
    };

    const isCellSelected = (roomId, date) => {
        if (!selecting || selecting.room.room_id !== roomId) return false;
        const [s, e] = selecting.startDate <= selecting.endDate
            ? [selecting.startDate, selecting.endDate]
            : [selecting.endDate, selecting.startDate];
        return date >= s && date <= e;
    };

    const openDrawer = (resRoomId, room) => {
        const res = matrix.reservations?.[resRoomId];
        if (!res) return;
        setSelectedRes({ ...res, room_id: room.room_id, room_number: room.room_number, room_type_name: room.room_type_name });
        setDrawerMoveRoomId(String(room.room_id));
    };

    const openUnassigned = (line) => {
        setSelectedRes({ ...line, room_id: null, room_number: null, unassigned: true });
        const sameType = matrix.rooms.find((r) => r.room_type_id === line.room_type_id && !oos.has(r.room_id));
        setDrawerMoveRoomId(sameType ? String(sameType.room_id) : '');
    };

    const frontDeskAction = (action, question) => {
        if (!window.confirm(question)) return;
        router.post(`/reservations/${selectedRes.reservation_id}/${action}`, {}, { onSuccess: () => setSelectedRes(null) });
    };

    const inputCls =
        'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
    const navBtn = 'px-2.5 py-1.5 rounded-md border border-line-strong bg-white hover:bg-surface-hover font-medium text-zinc-700';

    // Rooms for the move list: the booked type first, rooms out of service left out.
    const moveOptions = selectedRes
        ? [...matrix.rooms]
            .filter((r) => !oos.has(r.room_id) || r.room_id === selectedRes.room_id)
            .sort((a, b) => Number(b.room_type_id === selectedRes.room_type_id) - Number(a.room_type_id === selectedRes.room_type_id))
        : [];

    return (
        <AppLayout title={t('tape_page.title')}>
            <div className="space-y-4 select-none" onMouseUp={handleMouseUp}>
                <div className="bg-white rounded-lg border border-line px-4 py-2.5 flex flex-wrap items-center justify-between gap-3 text-xs">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <button type="button" onClick={() => navigateDates(addDays(matrix.start_date, -7))} className={navBtn}>
                            &larr; {t('tape_page.prev_week')}
                        </button>
                        <button
                            type="button"
                            onClick={() => navigateDates(businessDate || matrix.start_date)}
                            className="px-3 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800"
                        >
                            {t('tape_page.today')}
                        </button>
                        <button type="button" onClick={() => navigateDates(addDays(matrix.start_date, 7))} className={navBtn}>
                            {t('tape_page.next_week')} &rarr;
                        </button>
                        <input
                            type="date"
                            value={matrix.start_date}
                            onChange={(e) => e.target.value && navigateDates(e.target.value)}
                            aria-label={t('tape_page.jump_to')}
                            className="rounded-md border border-line-strong px-2 py-1 bg-white text-zinc-700"
                        />
                        <select
                            value={matrix.days}
                            onChange={(e) => navigateDates(matrix.start_date, Number(e.target.value))}
                            aria-label={t('tape_page.range')}
                            className="rounded-md border border-line-strong px-2.5 py-1.5 bg-white font-medium text-zinc-700"
                        >
                            <option value={14}>{t('tape_page.days_14')}</option>
                            <option value={30}>{t('tape_page.days_30')}</option>
                        </select>
                    </div>

                    <div className="flex flex-wrap items-center gap-3 text-[12px] text-zinc-600">
                        {LEGEND.map(([key, label, swatch]) => (
                            <span key={key} className="flex items-center gap-1.5"><span aria-hidden="true" className={`w-4 h-3 rounded-[3px] inline-block ${swatch}`} /> {t(label)}</span>
                        ))}
                        <button
                            type="button"
                            onClick={() => setShowOps((v) => !v)}
                            aria-expanded={showOps}
                            className="px-2.5 py-1.5 rounded-md border border-line-strong bg-surface-muted text-zinc-800 font-medium hover:bg-surface-hover"
                        >
                            {showOps ? t('tape_page.hide_ops') : t('tape_page.show_ops').replace(':count', openTickets.length)}
                        </button>
                    </div>
                </div>

                {unassigned.length > 0 && (
                    <div className="bg-white rounded-lg border border-amber-200 px-4 py-3">
                        <div className="flex flex-wrap items-baseline justify-between gap-2 mb-2">
                            <h2 className="text-xs font-medium text-zinc-900">
                                {t('tape_page.unassigned').replace(':count', unassigned.length)}
                            </h2>
                            <p className="text-[12px] text-zinc-500">{t('tape_page.unassigned_hint')}</p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            {unassigned.map((line) => (
                                <button
                                    key={line.reservation_room_id}
                                    type="button"
                                    draggable
                                    onDragStart={() => setDraggedResRoomId(line.reservation_room_id)}
                                    onDragEnd={() => { setDraggedResRoomId(null); setDropTargetRoomId(null); }}
                                    onClick={() => openUnassigned(line)}
                                    className="text-left rounded-md border border-amber-200 bg-amber-50 hover:bg-amber-100 px-2.5 py-1.5 cursor-grab active:cursor-grabbing"
                                >
                                    <div className="text-[12px] font-medium text-zinc-900">{line.guest_name}</div>
                                    <div className="text-[11px] text-zinc-600">
                                        <span>{line.room_type_code}</span> · <span className="tabular-nums">{formatStay(line.check_in_date, line.check_out_date, locale)}</span>
                                    </div>
                                </button>
                            ))}
                        </div>
                    </div>
                )}

                <div className="bg-white rounded-lg border border-line overflow-x-auto">
                    <table className="w-full border-collapse text-xs">
                        <thead>
                            <tr className="bg-surface-muted border-b border-line-soft">
                                <th className="sticky left-0 z-20 bg-surface-muted px-3 py-2 text-left text-[12px] font-medium text-zinc-600 border-r border-line-soft min-w-[150px]">
                                    {t('tape_page.room_count')} ({matrix.room_count})
                                </th>
                                {matrix.dates.map((d) => {
                                    const l = label(d);
                                    const isToday = d === businessDate;
                                    return (
                                        <th
                                            key={d}
                                            className={`px-1 py-1.5 text-center border-r border-line-soft min-w-[72px] font-normal ${
                                                isToday ? 'bg-sky-50 shadow-[inset_0_-2px_0_0_var(--color-terracotta-400)]' : l.weekend ? 'bg-beige/40' : ''
                                            }`}
                                        >
                                            <div className={`text-[11px] uppercase tracking-wide ${isToday ? 'text-sky-800' : 'text-zinc-500'}`}>{l.weekday}</div>
                                            <div className={`text-[12px] tabular-nums ${isToday ? 'text-zinc-950 font-semibold' : 'text-zinc-700 font-medium'}`}>{l.day}</div>
                                        </th>
                                    );
                                })}
                            </tr>
                            <tr className="border-b border-line">
                                <th className="sticky left-0 z-20 bg-white px-3 py-1 text-left text-[11px] font-normal text-zinc-500 border-r border-line-soft">
                                    {t('tape_page.free_rooms')}
                                </th>
                                {matrix.dates.map((d) => (
                                    <th key={d} className={`py-1 text-center text-[12px] font-medium tabular-nums border-r border-line-soft ${freeByDate[d] === 0 ? 'text-rose-700 bg-rose-50' : 'text-zinc-600'}`}>
                                        {freeByDate[d]}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line-soft">
                            {matrix.rooms.map((room) => {
                                const isDropTarget = dropTargetRoomId === room.room_id;
                                const roomOos = oos.has(room.room_id);
                                const renderedCells = [];
                                let i = 0;
                                while (i < matrix.dates.length) {
                                    const date = matrix.dates[i];
                                    const cell = room.cells?.[date];
                                    const weekend = label(date).weekend;

                                    if (cell && cell.block_type === 'reservation' && cell.reservation_room_id) {
                                        let span = 1;
                                        while (
                                            i + span < matrix.dates.length &&
                                            room.cells?.[matrix.dates[i + span]]?.reservation_room_id === cell.reservation_room_id
                                        ) {
                                            span++;
                                        }
                                        const res = matrix.reservations?.[cell.reservation_room_id];
                                        const colorClass = STATUS_COLORS[res?.status] || STATUS_COLORS.confirmed;
                                        const edgeClass = STATUS_EDGE[res?.status] || STATUS_EDGE.confirmed;
                                        // Bars that run in from before the window or out past it say so.
                                        const startsBefore = res && res.check_in_date < date;
                                        const endsAfter = res && res.check_out_date > addDays(matrix.dates[i + span - 1], 1);

                                        renderedCells.push(
                                            <td key={date} colSpan={span} className="p-1 border-r border-line-soft align-middle">
                                                <div
                                                    draggable
                                                    onDragStart={() => setDraggedResRoomId(cell.reservation_room_id)}
                                                    onDragEnd={() => { setDraggedResRoomId(null); setDropTargetRoomId(null); }}
                                                    onClick={() => openDrawer(cell.reservation_room_id, room)}
                                                    title={`${res?.guest_name ?? ''} · ${res?.check_in_date ?? ''} → ${res?.check_out_date ?? ''}`}
                                                    className={`cursor-grab active:cursor-grabbing px-2.5 py-1.5 text-[12px] font-semibold truncate transition-colors ${colorClass} ${
                                                        startsBefore ? 'rounded-l-none' : `rounded-l-md ${edgeClass}`
                                                    } ${endsAfter ? 'rounded-r-none' : 'rounded-r-md'}`}
                                                >
                                                    <span>{res?.guest_name || `#${cell.reservation_room_id}`}</span>
                                                    {res?.confirmation_code && span > 1 && (
                                                        <span className="ml-1.5 font-normal opacity-60 text-[11px] tabular-nums">{res.confirmation_code}</span>
                                                    )}
                                                </div>
                                            </td>
                                        );
                                        i += span;
                                    } else if (cell && cell.block_type === 'ooo') {
                                        renderedCells.push(
                                            <td key={date} className="p-1 border-r border-line-soft text-center">
                                                <span className="inline-block w-full rounded-md bg-rose-100 text-rose-800 text-[11px] font-semibold py-1.5 shadow-[inset_3px_0_0_var(--color-rose-500)]">
                                                    {t('tape_page.ooo')}
                                                </span>
                                            </td>
                                        );
                                        i++;
                                    } else if (date < businessDate) {
                                        // The past cannot be sold: no quick booking there.
                                        renderedCells.push(
                                            <td key={date} className="border-r border-line-soft h-9 bg-surface-muted/70" />
                                        );
                                        i++;
                                    } else {
                                        const selected = isCellSelected(room.room_id, date);
                                        renderedCells.push(
                                            <td
                                                key={date}
                                                onMouseDown={() => setSelecting({ room, startDate: date, endDate: date })}
                                                onMouseEnter={() => {
                                                    if (selecting && selecting.room.room_id === room.room_id) {
                                                        setSelecting({ ...selecting, endDate: date });
                                                    }
                                                }}
                                                className={`border-r border-line-soft h-9 cursor-crosshair transition ${
                                                    selected ? 'bg-sky-200/70' : weekend ? 'bg-beige/20 hover:bg-surface-hover' : 'hover:bg-surface-hover'
                                                }`}
                                            />
                                        );
                                        i++;
                                    }
                                }

                                return (
                                    <tr
                                        key={room.room_id}
                                        onDragOver={(e) => { e.preventDefault(); setDropTargetRoomId(room.room_id); }}
                                        onDragLeave={() => setDropTargetRoomId(null)}
                                        onDrop={(e) => { e.preventDefault(); handleDropOnRoom(room); }}
                                        className={isDropTarget ? 'bg-sky-50 ring-1 ring-inset ring-sky-400' : ''}
                                    >
                                        <td className="sticky left-0 z-10 bg-white px-3 py-2 border-r border-line-soft">
                                            <div className="flex items-center gap-2">
                                                <span
                                                    className={`w-2 h-2 rounded-full shrink-0 ${HK_DOT[room.housekeeping_status] || 'bg-zinc-400'}`}
                                                    title={t(`front_desk.hk.${room.housekeeping_status}`)}
                                                />
                                                <span className="font-semibold text-zinc-950 tabular-nums">{room.room_number}</span>
                                                <span className="text-[11px] px-1.5 py-0.5 rounded-full bg-surface-muted text-zinc-600" title={room.room_type_name}>
                                                    {room.room_type_code}
                                                </span>
                                                {roomOos && (
                                                    <span className="text-[11px] px-1.5 py-0.5 rounded border border-amber-200 bg-amber-50 text-amber-800" title={t('tape_page.oos_hint')}>
                                                        {t('tape_page.oos')}
                                                    </span>
                                                )}
                                            </div>
                                        </td>
                                        {renderedCells}
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>

                <div className="flex flex-wrap gap-x-4 gap-y-1 text-[12px] text-zinc-500">
                    <span>{t('tape_page.hint')}</span>
                    <span className="flex items-center gap-3">
                        {['inspected', 'clean', 'dirty'].map((s) => (
                            <span key={s} className="flex items-center gap-1"><span className={`w-2 h-2 rounded-full ${HK_DOT[s]}`} /> {t(`front_desk.hk.${s}`)}</span>
                        ))}
                    </span>
                </div>

                {showOps && (
                    <div className={`grid grid-cols-1 ${canOpenFolios ? 'md:grid-cols-3' : 'md:grid-cols-2'} gap-3.5 text-xs`}>
                        <div className="bg-white rounded-lg border border-line p-4">
                            <h3 className="text-[12px] font-medium uppercase tracking-wider text-zinc-600 mb-2.5">
                                {t('tape_page.open_tickets')} ({openTickets.length})
                            </h3>
                            <ul className="space-y-1.5">
                                {openTickets.length === 0 ? <li className="text-zinc-500">{t('tape_page.no_tickets')}</li> : openTickets.map((ticket) => (
                                    <li key={ticket.id} className="flex justify-between items-center gap-2 border-b border-line-soft pb-1.5">
                                        <span className="text-zinc-800">{ticket.title}</span>
                                        <span className="text-[11px] uppercase font-medium text-rose-700 shrink-0">{t(`maintenance.priority_${ticket.priority}`)}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                        {canOpenFolios && (
                            <div className="bg-white rounded-lg border border-line p-4">
                                <h3 className="text-[12px] font-medium uppercase tracking-wider text-zinc-600 mb-2.5">
                                    {t('tape_page.recent_links')} ({recentPayments.length})
                                </h3>
                                <ul className="space-y-1.5">
                                    {recentPayments.length === 0 ? <li className="text-zinc-500">{t('tape_page.no_payments')}</li> : recentPayments.slice(0, 5).map((p) => (
                                        <li key={p.id} className="flex justify-between items-center gap-2 border-b border-line-soft pb-1.5">
                                            <span className="text-zinc-700">
                                                <span className="uppercase">{p.provider}</span> · <span className="tabular-nums">{formatMoney(p.amount_minor, p.currency)}</span>
                                            </span>
                                            <span className={`text-[12px] font-medium ${p.status === 'paid' ? 'text-emerald-700' : 'text-amber-700'}`}>
                                                {statusLabel('payment', p.status, locale)}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        <div className="bg-white rounded-lg border border-line p-4">
                            <h3 className="text-[12px] font-medium uppercase tracking-wider text-zinc-600 mb-2.5">
                                {t('tape_page.channels')} ({channels.length})
                            </h3>
                            <ul className="space-y-1.5">
                                {channels.length === 0 ? <li className="text-zinc-500">{t('tape_page.no_channels')}</li> : channels.map((c) => (
                                    <li key={c.id} className="flex justify-between items-center gap-2 border-b border-line-soft pb-1.5">
                                        <span className="text-zinc-800">{c.name}</span>
                                        <span className={`font-medium ${c.is_active ? 'text-emerald-700' : 'text-zinc-500'}`}>
                                            {t(c.is_active ? 'tape_page.channel_active' : 'tape_page.channel_paused')}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </div>
                )}
            </div>

            {selectedRes && (
                <div className="fixed inset-0 z-50 flex justify-end bg-zinc-950/40" onClick={(e) => { if (e.target === e.currentTarget) setSelectedRes(null); }}>
                    <div role="dialog" aria-modal="true" aria-label={selectedRes.guest_name} className="w-full max-w-md bg-white h-full border-l border-line shadow-xl flex flex-col justify-between p-6 overflow-y-auto">
                        <div className="space-y-5">
                            <div className="flex items-start justify-between border-b border-line-soft pb-4">
                                <div>
                                    <ReservationStatus status={selectedRes.status} />
                                    <h2 className="text-base font-medium text-zinc-900 mt-1.5">{selectedRes.guest_name}</h2>
                                    <Link href={`/reservations/${selectedRes.reservation_id}`} className="text-xs text-zinc-600 underline underline-offset-2 hover:text-zinc-900">
                                        {selectedRes.confirmation_code}
                                    </Link>
                                </div>
                                <CloseButton onClick={() => setSelectedRes(null)} />
                            </div>

                            <div className="grid grid-cols-2 gap-3 text-xs bg-surface-muted p-3.5 rounded-lg border border-line-soft">
                                <div>
                                    <div className="text-[12px] text-zinc-500">{t('tape_page.room')}</div>
                                    <div className="font-medium text-zinc-900 mt-0.5">
                                        {selectedRes.room_number
                                            ? <><span className="font-semibold">{selectedRes.room_number}</span> ({selectedRes.room_type_name})</>
                                            : <span className="text-amber-800">{t('reservation_detail.unassigned')} ({selectedRes.room_type_name})</span>}
                                    </div>
                                </div>
                                {selectedRes.estimated_total_minor !== undefined && (
                                    <div>
                                        <div className="text-[12px] text-zinc-500">{t('tape_page.est_total')}</div>
                                        <div className="font-semibold text-zinc-900 mt-0.5 tabular-nums">
                                            {formatMoney(selectedRes.estimated_total_minor, property.currency_code)}
                                        </div>
                                    </div>
                                )}
                                <div>
                                    <div className="text-[12px] text-zinc-500">{t('tape_page.arrival')}</div>
                                    <div className="font-medium text-zinc-900 mt-0.5 tabular-nums">{formatDate(selectedRes.check_in_date, locale, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })}</div>
                                </div>
                                <div>
                                    <div className="text-[12px] text-zinc-500">{t('tape_page.departure')}</div>
                                    <div className="font-medium text-zinc-900 mt-0.5 tabular-nums">{formatDate(selectedRes.check_out_date, locale, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })}</div>
                                </div>
                            </div>

                            <div className="space-y-2 text-xs">
                                <label htmlFor="tape-move-room" className="block text-[12px] font-medium uppercase tracking-wider text-zinc-600">
                                    {selectedRes.unassigned ? t('tape_page.assign_room') : t('tape_page.move_room')}
                                </label>
                                <div className="flex gap-2">
                                    <select id="tape-move-room" value={drawerMoveRoomId} onChange={(e) => setDrawerMoveRoomId(e.target.value)} className={inputCls}>
                                        {selectedRes.unassigned && <option value="">{t('tape_page.pick_room')}</option>}
                                        {moveOptions.map((r) => (
                                            <option key={r.room_id} value={r.room_id}>
                                                {r.room_number} · {r.room_type_name}
                                            </option>
                                        ))}
                                    </select>
                                    <button
                                        type="button"
                                        disabled={busy || !drawerMoveRoomId || Number(drawerMoveRoomId) === selectedRes.room_id}
                                        onClick={() => moveTo(selectedRes.reservation_room_id, Number(drawerMoveRoomId), () => setSelectedRes(null))}
                                        className="px-3.5 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 shrink-0 disabled:opacity-50"
                                    >
                                        {selectedRes.unassigned ? t('tape_page.assign') : t('tape_page.move')}
                                    </button>
                                </div>
                                <p className="text-[12px] text-zinc-500">{t('tape_page.move_rules')}</p>
                            </div>

                            <div className="space-y-2 pt-3 border-t border-line-soft text-xs">
                                <div className="text-[12px] font-medium uppercase tracking-wider text-zinc-600">{t('tape_page.fd_actions')}</div>
                                <div className="grid grid-cols-2 gap-2">
                                    {selectedRes.status === 'confirmed' && selectedRes.room_number && selectedRes.check_in_date <= businessDate && (
                                        <button
                                            type="button"
                                            onClick={() => frontDeskAction('check-in', t('front_desk.confirm_check_in').replace(':guest', selectedRes.guest_name).replace(':rooms', selectedRes.room_number))}
                                            className="px-3 py-2 rounded-md bg-emerald-700 text-white font-medium hover:bg-emerald-800"
                                        >
                                            {t('tape_page.check_in')}
                                        </button>
                                    )}
                                    {selectedRes.status === 'checked_in' && (
                                        <Link
                                            href={`/reservations/${selectedRes.reservation_id}/check-out`}
                                            className="px-3 py-2 rounded-md bg-zinc-900 text-white text-center font-medium hover:bg-zinc-800"
                                        >
                                            {t('tape_page.check_out')}
                                        </Link>
                                    )}
                                    <Link
                                        href={`/reservations/${selectedRes.reservation_id}`}
                                        className="px-3 py-2 rounded-md border border-line-strong bg-white text-center font-medium text-zinc-800 hover:bg-surface-hover"
                                    >
                                        {t('tape_page.open_reservation')}
                                    </Link>
                                    {canOpenFolios && selectedRes.folio_id && (
                                        <Link
                                            href={`/folios/${selectedRes.folio_id}`}
                                            className="px-3 py-2 rounded-md border border-line-strong bg-white text-center font-medium text-zinc-800 hover:bg-surface-hover"
                                        >
                                            {t('tape_page.open_folio')}
                                        </Link>
                                    )}
                                </div>
                            </div>
                        </div>

                        <button
                            type="button"
                            onClick={() => setSelectedRes(null)}
                            className="w-full py-2 rounded-md border border-line-strong bg-surface-muted text-zinc-700 text-xs font-medium hover:bg-surface-hover"
                        >
                            {t('tape_page.close_drawer')}
                        </button>
                    </div>
                </div>
            )}

            {quickBookModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-zinc-950/40 p-4" onClick={(e) => { if (e.target === e.currentTarget) setQuickBookModal(null); }}>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            qbForm.post('/tape-chart/quick-book', { preserveScroll: true, onSuccess: () => setQuickBookModal(null) });
                        }}
                        className="w-full max-w-md bg-white rounded-lg border border-line shadow-xl p-6 space-y-4 text-xs"
                    >
                        <div className="flex justify-between items-start border-b border-line-soft pb-3">
                            <div>
                                <h3 className="text-sm font-medium text-zinc-900">
                                    {t('tape_page.quick_booking')} <span className="tabular-nums">{quickBookModal.room.room_number}</span>
                                </h3>
                                <p className="text-zinc-500 mt-0.5 tabular-nums">
                                    {formatStay(qbForm.data.check_in_date, qbForm.data.check_out_date, locale)}
                                </p>
                            </div>
                            <CloseButton onClick={() => setQuickBookModal(null)} />
                        </div>

                        <FormErrors errors={qbForm.errors} />

                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label htmlFor="qb-first" className="block text-[12px] font-medium text-zinc-600 mb-1">{t('tape_page.first_name')}</label>
                                <input id="qb-first" type="text" required value={qbForm.data.first_name} onChange={(e) => qbForm.setData('first_name', e.target.value)} className={inputCls} />
                            </div>
                            <div>
                                <label htmlFor="qb-last" className="block text-[12px] font-medium text-zinc-600 mb-1">{t('tape_page.last_name')}</label>
                                <input id="qb-last" type="text" required value={qbForm.data.last_name} onChange={(e) => qbForm.setData('last_name', e.target.value)} className={inputCls} />
                            </div>
                            <div className="col-span-2">
                                <label htmlFor="qb-email" className="block text-[12px] font-medium text-zinc-600 mb-1">{t('tape_page.guest_email')}</label>
                                <input id="qb-email" type="email" value={qbForm.data.email} onChange={(e) => qbForm.setData('email', e.target.value)} className={inputCls} />
                            </div>
                        </div>

                        <div className="flex justify-end gap-2 pt-2">
                            <button type="button" onClick={() => setQuickBookModal(null)} className="px-3.5 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-surface-hover">
                                {t('tape_page.cancel')}
                            </button>
                            <button type="submit" disabled={qbForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                                {t('tape_page.confirm_booking')}
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </AppLayout>
    );
}
