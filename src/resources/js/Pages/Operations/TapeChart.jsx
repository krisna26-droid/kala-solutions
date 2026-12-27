import React, { useEffect, useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import CloseButton from '../../Components/CloseButton';
import Modal from '../../Components/Modal';
import FormErrors from '../../Components/FormErrors';
import { useTapeChartRealtime } from '../../hooks/useTapeChartRealtime';
import { formatMoney, statusLabel, useI18n } from '../../i18n';

const STATUS_COLORS = {
    confirmed: 'bg-sky-600 hover:bg-sky-700 text-white border-sky-700/80',
    checked_in: 'bg-emerald-600 hover:bg-emerald-700 text-white border-emerald-700/80',
    checked_out: 'bg-zinc-500 hover:bg-zinc-600 text-white border-zinc-600/80',
    cancelled: 'bg-rose-400 text-white border-rose-500',
};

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

export default function TapeChart({ property, matrix, openTickets, recentPayments, channels }) {
    const { t } = useI18n();
    const [draggedResRoomId, setDraggedResRoomId] = useState(null);
    const [dropTargetRoomId, setDropTargetRoomId] = useState(null);

    const [selecting, setSelecting] = useState(null);
    const [quickBookModal, setQuickBookModal] = useState(null);

    const [selectedRes, setSelectedRes] = useState(null);
    const [drawerMoveRoomId, setDrawerMoveRoomId] = useState('');

    const [showOps, setShowOps] = useState(false);

    useTapeChartRealtime(property?.id, () => {
        router.reload({ only: ['matrix', 'openTickets'], preserveScroll: true });
    });

    useEffect(() => {
        if (!selectedRes && !quickBookModal) return undefined;
        const onKeyDown = (e) => { if (e.key === 'Escape') { setSelectedRes(null); setQuickBookModal(null); } };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [selectedRes, quickBookModal]);

    const qbForm = useForm({
        first_name: '',
        last_name: '',
        email: '',
        room_id: '',
        check_in_date: '',
        check_out_date: '',
    });

    const navigateDates = (newStart, newDays = matrix.days) => {
        router.get('/tape-chart', { start_date: newStart, days: newDays }, { preserveScroll: true });
    };

    const handleDropOnRoom = (targetRoomId) => {
        setDropTargetRoomId(null);
        if (!draggedResRoomId) return;
        router.post('/tape-chart/move', {
            reservation_room_id: draggedResRoomId,
            target_room_id: targetRoomId,
        }, {
            preserveScroll: true,
            onFinish: () => setDraggedResRoomId(null),
        });
    };

    const openQuickBooking = (room, d1, d2) => {
        const [start, end] = d1 <= d2 ? [d1, d2] : [d2, d1];
        const checkOut = addDays(end, 1);
        qbForm.setData({
            first_name: '',
            last_name: '',
            email: '',
            room_id: room.room_id,
            check_in_date: start,
            check_out_date: checkOut,
        });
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

    const inputCls =
        'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

    return (
        <AppLayout title={`Tape Chart - ${property.code}`}>
            <div className="space-y-4 select-none" onMouseUp={handleMouseUp}>
                {/* Toolbar */}
                <div className="bg-white rounded-lg border border-line px-4 py-2.5 flex flex-wrap items-center justify-between gap-3 text-xs">
                    <div className="flex items-center gap-1.5">
                        <button
                            type="button"
                            onClick={() => navigateDates(addDays(matrix.start_date, -7))}
                            className="px-2.5 py-1.5 rounded-md border border-line-strong bg-white hover:bg-zinc-50 font-mono font-medium text-zinc-700"
                        >
                            &larr; 7d
                        </button>
                        <button
                            type="button"
                            onClick={() => navigateDates(property.current_business_date || matrix.start_date)}
                            className="px-3 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 font-mono"
                        >
                            {t('tape_page.today')} ({property.current_business_date})
                        </button>
                        <button
                            type="button"
                            onClick={() => navigateDates(addDays(matrix.start_date, 7))}
                            className="px-2.5 py-1.5 rounded-md border border-line-strong bg-white hover:bg-zinc-50 font-mono font-medium text-zinc-700"
                        >
                            7d &rarr;
                        </button>
                        <select
                            value={matrix.days}
                            onChange={(e) => navigateDates(matrix.start_date, Number(e.target.value))}
                            className="rounded-md border border-line-strong px-2.5 py-1.5 bg-white font-medium text-zinc-700"
                        >
                            <option value={14}>{t('tape_page.days_14')}</option>
                            <option value={30}>{t('tape_page.days_30')}</option>
                        </select>
                    </div>

                    <div className="flex flex-wrap items-center gap-3 text-[11px] text-zinc-600">
                        <span className="flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm bg-sky-600 inline-block" /> {t('tape_page.confirmed')}</span>
                        <span className="flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm bg-emerald-600 inline-block" /> {t('tape_page.in_house')}</span>
                        <span className="flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-sm bg-rose-600 inline-block" /> OOO</span>
                        <span className="text-zinc-400 hidden xl:inline">Drag booking to move room &middot; Drag empty cells to quick-book</span>
                        <button
                            type="button"
                            onClick={() => setShowOps((v) => !v)}
                            className="px-2.5 py-1.5 rounded-md border border-line-strong bg-surface-muted text-zinc-800 font-medium hover:bg-zinc-100"
                        >
                            {showOps ? 'Hide Ops Hub' : `Ops Hub (${openTickets.length} OOO)`}
                        </button>
                    </div>
                </div>

                {/* Tape Chart Grid */}
                <div className="bg-white rounded-lg border border-line overflow-x-auto">
                    <table className="w-full border-collapse text-xs">
                        <thead>
                            <tr className="bg-surface-muted border-b border-line-soft">
                                <th className="sticky left-0 z-20 bg-surface-muted px-3 py-2.5 text-left text-[11px] font-semibold text-zinc-600 border-r border-line-soft min-w-[165px]">
                                    {t('tape_page.room_count')} ({matrix.room_count})
                                </th>
                                {matrix.dates.map((d) => {
                                    const isToday = d === property.current_business_date;
                                    return (
                                        <th
                                            key={d}
                                            className={`px-1.5 py-2 text-center font-mono text-[11px] font-medium border-r border-line-soft min-w-[78px] tabular-nums ${
                                                isToday ? 'bg-emerald-50 text-emerald-800 font-semibold' : 'text-zinc-500'
                                            }`}
                                        >
                                            {d.slice(5)}
                                        </th>
                                    );
                                })}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line-soft">
                            {matrix.rooms.map((room) => {
                                const isDropTarget = dropTargetRoomId === room.room_id;
                                const renderedCells = [];
                                let i = 0;
                                while (i < matrix.dates.length) {
                                    const date = matrix.dates[i];
                                    const cell = room.cells?.[date];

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

                                        renderedCells.push(
                                            <td key={date} colSpan={span} className="p-1 border-r border-line-soft align-middle">
                                                <div
                                                    draggable
                                                    onDragStart={() => setDraggedResRoomId(cell.reservation_room_id)}
                                                    onDragEnd={() => {
                                                        setDraggedResRoomId(null);
                                                        setDropTargetRoomId(null);
                                                    }}
                                                    onClick={() => openDrawer(cell.reservation_room_id, room)}
                                                    title={t('tape_page.cell_title')}
                                                    className={`cursor-grab active:cursor-grabbing rounded border px-2 py-1 text-[11px] font-medium truncate transition ${colorClass}`}
                                                >
                                                    <span>{res?.guest_name || `#${cell.reservation_room_id}`}</span>
                                                    {res?.confirmation_code && (
                                                        <span className="ml-1.5 opacity-80 font-mono text-[10px]">{res.confirmation_code}</span>
                                                    )}
                                                </div>
                                            </td>
                                        );
                                        i += span;
                                    } else if (cell && cell.block_type === 'ooo') {
                                        renderedCells.push(
                                            <td key={date} className="p-1 border-r border-line-soft bg-rose-50/70 text-center">
                                                <span className="inline-block w-full rounded bg-rose-600 text-white font-mono text-[10px] font-semibold py-1">
                                                    OOO
                                                </span>
                                            </td>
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
                                                    selected ? 'bg-emerald-200/70' : 'hover:bg-surface-muted'
                                                }`}
                                            />
                                        );
                                        i++;
                                    }
                                }

                                return (
                                    <tr
                                        key={room.room_id}
                                        onDragOver={(e) => {
                                            e.preventDefault();
                                            setDropTargetRoomId(room.room_id);
                                        }}
                                        onDragLeave={() => setDropTargetRoomId(null)}
                                        onDrop={(e) => {
                                            e.preventDefault();
                                            handleDropOnRoom(room.room_id);
                                        }}
                                        className={isDropTarget ? 'bg-emerald-50 ring-1 ring-inset ring-emerald-400' : ''}
                                    >
                                        <td className="sticky left-0 z-10 bg-white px-3 py-2 border-r border-line-soft">
                                            <div className="flex items-center gap-2">
                                                <span
                                                    className={`w-2 h-2 rounded-full ${HK_DOT[room.housekeeping_status] || 'bg-zinc-400'}`}
                                                    title={`Housekeeping: ${room.housekeeping_status}`}
                                                />
                                                <span className="font-mono font-semibold text-zinc-900">{room.room_number}</span>
                                                <span className="font-mono text-[10px] px-1.5 py-0.5 rounded bg-surface-muted border border-line text-zinc-600">
                                                    {room.room_type_code}
                                                </span>
                                            </div>
                                        </td>
                                        {renderedCells}
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>

                {/* Collapsible Ops Hub */}
                {showOps && (
                    <div className="grid grid-cols-1 md:grid-cols-3 gap-3.5 text-xs">
                        <div className="bg-white rounded-lg border border-line p-4">
                            <h3 className="text-[11px] font-semibold uppercase tracking-wider text-zinc-600 mb-2.5">
                                {t('tape_page.open_tickets')} ({openTickets.length})
                            </h3>
                            <ul className="space-y-1.5">
                                {openTickets.length === 0 ? <li className="text-zinc-400">{t('tape_page.no_tickets')}</li> : openTickets.map((ticket) => (
                                    <li key={ticket.id} className="flex justify-between items-center border-b border-line-soft pb-1.5">
                                        <span className="text-zinc-800">{ticket.title}</span>
                                        <span className="font-mono text-[10px] uppercase font-semibold text-rose-700">{t(`maintenance.priority_${ticket.priority}`)}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <div className="bg-white rounded-lg border border-line p-4">
                            <h3 className="text-[11px] font-semibold uppercase tracking-wider text-zinc-600 mb-2.5">
                                {t('tape_page.recent_links')} ({recentPayments.length})
                            </h3>
                            <ul className="space-y-1.5">
                                {recentPayments.length === 0 ? <li className="text-zinc-400">{t('tape_page.no_payments')}</li> : recentPayments.slice(0, 5).map((p) => (
                                    <li key={p.id} className="flex justify-between items-center border-b border-line-soft pb-1.5">
                                        <span className="font-mono uppercase text-zinc-700">{p.provider}</span>
                                        <span className={`font-mono text-[11px] uppercase font-medium ${p.status === 'paid' ? 'text-emerald-700' : 'text-amber-700'}`}>
                                            {statusLabel('payment', p.status)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <div className="bg-white rounded-lg border border-line p-4">
                            <h3 className="text-[11px] font-semibold uppercase tracking-wider text-zinc-600 mb-2.5">
                                {t('tape_page.channels')} ({channels.length})
                            </h3>
                            <ul className="space-y-1.5">
                                {channels.length === 0 ? <li className="text-zinc-400">{t('tape_page.no_channels')}</li> : channels.map((c) => (
                                    <li key={c.id} className="flex justify-between items-center border-b border-line-soft pb-1.5">
                                        <span className="text-zinc-800">{c.name}</span>
                                        <span className="text-emerald-700 font-medium">{c.is_active ? 'Active' : 'Paused'}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </div>
                )}
            </div>

            {/* Slide-over Reservation Drawer */}
            {selectedRes && (
                <div className="fixed inset-0 z-50 flex justify-end bg-zinc-950/40 backdrop-blur-[1px]" onClick={(e) => { if (e.target === e.currentTarget) setSelectedRes(null); }}>
                    <div className="w-full max-w-md bg-white h-full border-l border-line shadow-xl flex flex-col justify-between p-6 overflow-y-auto">
                        <div className="space-y-5">
                            <div className="flex items-start justify-between border-b border-line-soft pb-4">
                                <div>
                                    <span className="inline-block font-mono text-[10px] font-semibold uppercase tracking-wider px-2 py-0.5 rounded-md border border-sky-200 bg-sky-50 text-sky-800">
                                        {selectedRes.status}
                                    </span>
                                    <h2 className="text-base font-semibold text-zinc-900 mt-1.5">{selectedRes.guest_name}</h2>
                                    <p className="text-xs font-mono text-zinc-500">{selectedRes.confirmation_code}</p>
                                </div>
                                <CloseButton onClick={() => setSelectedRes(null)} />
                            </div>

                            <div className="grid grid-cols-2 gap-3 text-xs bg-surface-muted p-3.5 rounded-lg border border-line-soft">
                                <div>
                                    <div className="text-[11px] text-zinc-400">{t('tape_page.room')}</div>
                                    <div className="font-medium text-zinc-900 mt-0.5">
                                        <span className="font-mono font-semibold">{selectedRes.room_number}</span> ({selectedRes.room_type_name})
                                    </div>
                                </div>
                                <div>
                                    <div className="text-[11px] text-zinc-400">{t('tape_page.est_total')}</div>
                                    <div className="font-mono font-semibold text-zinc-900 mt-0.5 tabular-nums">
                                        {formatMoney(selectedRes.estimated_total_minor, property.currency_code)}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-[11px] text-zinc-400">Check-in</div>
                                    <div className="font-mono text-zinc-800 mt-0.5 tabular-nums">{selectedRes.check_in_date}</div>
                                </div>
                                <div>
                                    <div className="text-[11px] text-zinc-400">Check-out</div>
                                    <div className="font-mono text-zinc-800 mt-0.5 tabular-nums">{selectedRes.check_out_date}</div>
                                </div>
                            </div>

                            <div className="space-y-2 text-xs">
                                <label className="block text-[11px] font-semibold uppercase tracking-wider text-zinc-600">
                                    {t('tape_page.move_room')}
                                </label>
                                <div className="flex gap-2">
                                    <select value={drawerMoveRoomId} onChange={(e) => setDrawerMoveRoomId(e.target.value)} className={inputCls}>
                                        {matrix.rooms.map((r) => (
                                            <option key={r.room_id} value={r.room_id}>
                                                {t('tape_page.room')} {r.room_number} - {r.room_type_code}
                                            </option>
                                        ))}
                                    </select>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            router.post('/tape-chart/move', {
                                                reservation_room_id: selectedRes.reservation_room_id,
                                                target_room_id: Number(drawerMoveRoomId),
                                            }, {
                                                preserveScroll: true,
                                                onSuccess: () => setSelectedRes(null),
                                            });
                                        }}
                                        className="px-3.5 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 shrink-0"
                                    >
                                        {t('tape_page.move')}
                                    </button>
                                </div>
                            </div>

                            <div className="space-y-2 pt-3 border-t border-line-soft text-xs">
                                <div className="text-[11px] font-semibold uppercase tracking-wider text-zinc-600">{t('tape_page.fd_actions')}</div>
                                <div className="grid grid-cols-2 gap-2">
                                    {selectedRes.status === 'confirmed' && (
                                        <button
                                            type="button"
                                            onClick={() => router.post(`/reservations/${selectedRes.reservation_id}/check-in`, {}, { onSuccess: () => setSelectedRes(null) })}
                                            className="px-3 py-2 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800"
                                        >
                                            {t('tape_page.check_in')}
                                        </button>
                                    )}
                                    {selectedRes.status === 'checked_in' && (
                                        <button
                                            type="button"
                                            onClick={() => router.post(`/reservations/${selectedRes.reservation_id}/check-out`, {}, { onSuccess: () => setSelectedRes(null) })}
                                            className="px-3 py-2 rounded-md bg-amber-600 text-white font-medium hover:bg-amber-700"
                                        >
                                            {t('tape_page.check_out')}
                                        </button>
                                    )}
                                    {selectedRes.folio_id && (
                                        <Link
                                            href={`/folios/${selectedRes.folio_id}`}
                                            className="px-3 py-2 rounded-md border border-line-strong bg-white text-center font-medium text-zinc-800 hover:bg-zinc-50"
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
                            className="w-full py-2 rounded-md border border-line-strong bg-surface-muted text-zinc-700 text-xs font-medium hover:bg-zinc-100"
                        >
                            {t('tape_page.close_drawer')}
                        </button>
                    </div>
                </div>
            )}

            {/* Quick Booking Modal */}
            {quickBookModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-zinc-950/40 backdrop-blur-[1px] p-4" onClick={(e) => { if (e.target === e.currentTarget) setQuickBookModal(null); }}>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            qbForm.post('/tape-chart/quick-book', {
                                preserveScroll: true,
                                onSuccess: () => setQuickBookModal(null),
                            });
                        }}
                        className="w-full max-w-md bg-white rounded-lg border border-line shadow-xl p-6 space-y-4 text-xs"
                    >
                        <div className="flex justify-between items-start border-b border-line-soft pb-3">
                            <div>
                                <h3 className="text-sm font-semibold text-zinc-900">
                                    {t('tape_page.quick_booking')} <span className="font-mono">{quickBookModal.room.room_number}</span>
                                </h3>
                                <p className="text-zinc-500 font-mono mt-0.5 tabular-nums">
                                    {qbForm.data.check_in_date} &rarr; {qbForm.data.check_out_date}
                                </p>
                            </div>
                            <CloseButton onClick={() => setQuickBookModal(null)} />
                        </div>

                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('tape_page.first_name')}</label>
                                <input type="text" required value={qbForm.data.first_name} onChange={(e) => qbForm.setData('first_name', e.target.value)} className={inputCls} />
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('tape_page.last_name')}</label>
                                <input type="text" required value={qbForm.data.last_name} onChange={(e) => qbForm.setData('last_name', e.target.value)} className={inputCls} />
                            </div>
                            <div className="col-span-2">
                                <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('tape_page.guest_email')}</label>
                                <input type="email" value={qbForm.data.email} onChange={(e) => qbForm.setData('email', e.target.value)} className={inputCls} />
                            </div>
                        </div>

                        <div className="flex justify-end gap-2 pt-2">
                            <button type="button" onClick={() => setQuickBookModal(null)} className="px-3.5 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50">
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
