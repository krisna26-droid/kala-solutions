import React, { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';

const STATUS_COLORS = {
    confirmed: 'bg-sky-600 hover:bg-sky-700 text-white border-sky-700',
    checked_in: 'bg-emerald-600 hover:bg-emerald-700 text-white border-emerald-700',
    checked_out: 'bg-slate-500 hover:bg-slate-600 text-white border-slate-600',
    cancelled: 'bg-rose-400 text-white border-rose-500',
};

const HK_DOT = {
    inspected: 'bg-emerald-500',
    clean: 'bg-sky-500',
    dirty: 'bg-amber-500',
    ooo: 'bg-rose-600',
};

function addDays(dateStr, delta) {
    const d = new Date(`${dateStr}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + delta);
    return d.toISOString().slice(0, 10);
}

export default function TapeChart({ property, matrix, openTickets, recentPayments, channels }) {
    const [draggedResRoomId, setDraggedResRoomId] = useState(null);
    const [dropTargetRoomId, setDropTargetRoomId] = useState(null);

    // Click-and-drag selection for Quick Booking
    const [selecting, setSelecting] = useState(null); // { room, startDate, endDate }
    const [quickBookModal, setQuickBookModal] = useState(null); // { room, checkIn, checkOut }

    // Slide-over Reservation Drawer
    const [selectedRes, setSelectedRes] = useState(null);
    const [drawerMoveRoomId, setDrawerMoveRoomId] = useState('');

    // Collapsible Ops Hub
    const [showOps, setShowOps] = useState(false);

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

    return (
        <AppLayout title={`Interactive Tape Chart ? ${property.code}`}>
            <div className="space-y-4 select-none" onMouseUp={handleMouseUp}>
                {/* Cloudbeds-style Toolbar */}
                <div className="bg-white rounded-xl border border-slate-200 px-4 py-3 shadow-sm flex flex-wrap items-center justify-between gap-3 text-xs">
                    <div className="flex items-center gap-2">
                        <button
                            type="button"
                            onClick={() => navigateDates(addDays(matrix.start_date, -7))}
                            className="px-2.5 py-1.5 rounded-lg border border-slate-300 hover:bg-slate-50 font-semibold"
                        >
                            ? 7d
                        </button>
                        <button
                            type="button"
                            onClick={() => navigateDates(property.current_business_date || matrix.start_date)}
                            className="px-3 py-1.5 rounded-lg bg-[#0f2942] text-white font-semibold hover:bg-slate-800"
                        >
                            Today ({property.current_business_date})
                        </button>
                        <button
                            type="button"
                            onClick={() => navigateDates(addDays(matrix.start_date, 7))}
                            className="px-2.5 py-1.5 rounded-lg border border-slate-300 hover:bg-slate-50 font-semibold"
                        >
                            7d ?
                        </button>
                        <select
                            value={matrix.days}
                            onChange={(e) => navigateDates(matrix.start_date, Number(e.target.value))}
                            className="rounded-lg border border-slate-300 px-2.5 py-1.5 bg-white font-medium"
                        >
                            <option value={14}>14 Days</option>
                            <option value={30}>30 Days</option>
                        </select>
                    </div>

                    <div className="flex flex-wrap items-center gap-3 text-[11px] text-slate-600">
                        <span className="flex items-center gap-1"><span className="w-2.5 h-2.5 rounded bg-sky-600 inline-block" /> Confirmed</span>
                        <span className="flex items-center gap-1"><span className="w-2.5 h-2.5 rounded bg-emerald-600 inline-block" /> In-House</span>
                        <span className="flex items-center gap-1"><span className="w-2.5 h-2.5 rounded bg-rose-600 inline-block" /> OOO</span>
                        <span className="text-slate-400 hidden md:inline">? Drag booking to move room ? Drag empty cells to quick-book</span>
                        <button
                            type="button"
                            onClick={() => setShowOps((v) => !v)}
                            className="px-3 py-1.5 rounded-lg border border-teal-300 bg-teal-50 text-teal-800 font-semibold hover:bg-teal-100"
                        >
                            {showOps ? 'Hide Ops Hub' : `Ops Hub (${openTickets.length} OOO)`}
                        </button>
                    </div>
                </div>

                {/* Tape Chart Grid */}
                <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-x-auto">
                    <table className="w-full border-collapse text-xs">
                        <thead>
                            <tr className="bg-slate-50 border-b border-slate-200">
                                <th className="sticky left-0 z-20 bg-slate-50 px-3 py-2.5 text-left font-bold text-slate-700 border-r border-slate-200 min-w-[160px]">
                                    Room ({matrix.room_count})
                                </th>
                                {matrix.dates.map((d) => {
                                    const isToday = d === property.current_business_date;
                                    return (
                                        <th
                                            key={d}
                                            className={`px-1.5 py-2 text-center font-semibold border-r border-slate-200 min-w-[78px] ${
                                                isToday ? 'bg-teal-50 text-teal-800' : 'text-slate-600'
                                            }`}
                                        >
                                            <div className="text-[10px] uppercase">{d.slice(5)}</div>
                                        </th>
                                    );
                                })}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-200">
                            {matrix.rooms.map((room) => {
                                const isDropTarget = dropTargetRoomId === room.room_id;
                                // Build spanned cells for this room row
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
                                            <td key={date} colSpan={span} className="p-1 border-r border-slate-200 align-middle">
                                                <div
                                                    draggable
                                                    onDragStart={() => setDraggedResRoomId(cell.reservation_room_id)}
                                                    onDragEnd={() => {
                                                        setDraggedResRoomId(null);
                                                        setDropTargetRoomId(null);
                                                    }}
                                                    onClick={() => openDrawer(cell.reservation_room_id, room)}
                                                    title="Click for details ? Drag to move room"
                                                    className={`cursor-grab active:cursor-grabbing rounded-md border px-2 py-1.5 text-[11px] font-semibold truncate shadow-sm transition ${colorClass}`}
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
                                            <td key={date} className="p-1 border-r border-slate-200 bg-rose-50 text-center">
                                                <span className="inline-block w-full rounded bg-rose-600 text-white text-[10px] font-bold py-1">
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
                                                className={`border-r border-slate-100 h-10 cursor-crosshair transition ${
                                                    selected ? 'bg-teal-200/70' : 'hover:bg-slate-50'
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
                                        className={isDropTarget ? 'bg-indigo-50 ring-2 ring-inset ring-indigo-400' : ''}
                                    >
                                        <td className="sticky left-0 z-10 bg-white px-3 py-2 border-r border-slate-200">
                                            <div className="flex items-center gap-2">
                                                <span
                                                    className={`w-2 h-2 rounded-full ${HK_DOT[room.housekeeping_status] || 'bg-slate-400'}`}
                                                    title={`Housekeeping: ${room.housekeeping_status}`}
                                                />
                                                <span className="font-mono font-bold text-slate-800">{room.room_number}</span>
                                                <span className="text-[10px] px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 font-semibold">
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

                {/* Collapsible Ops Hub (OOO Tickets, Payments, Channels) */}
                {showOps && (
                    <div className="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs">
                        <div className="bg-white rounded-xl border border-slate-200 p-4 shadow-sm">
                            <h3 className="font-bold text-slate-800 mb-2">Open Maintenance / OOO ({openTickets.length})</h3>
                            <ul className="space-y-1.5">
                                {openTickets.length === 0 ? <li className="text-slate-400">No open tickets.</li> : openTickets.map((t) => (
                                    <li key={t.id} className="flex justify-between items-center border-b border-slate-100 pb-1">
                                        <span>{t.title}</span>
                                        <span className="text-[10px] uppercase font-bold text-rose-600">{t.priority}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4 shadow-sm">
                            <h3 className="font-bold text-slate-800 mb-2">Recent Payment Links ({recentPayments.length})</h3>
                            <ul className="space-y-1.5">
                                {recentPayments.length === 0 ? <li className="text-slate-400">No payments yet.</li> : recentPayments.slice(0, 5).map((p) => (
                                    <li key={p.id} className="flex justify-between items-center border-b border-slate-100 pb-1">
                                        <span className="font-mono">{p.provider}</span>
                                        <span className="font-semibold">{p.status}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <div className="bg-white rounded-xl border border-slate-200 p-4 shadow-sm">
                            <h3 className="font-bold text-slate-800 mb-2">Connected OTA Channels ({channels.length})</h3>
                            <ul className="space-y-1.5">
                                {channels.length === 0 ? <li className="text-slate-400">No channels connected.</li> : channels.map((c) => (
                                    <li key={c.id} className="flex justify-between items-center border-b border-slate-100 pb-1">
                                        <span>{c.name}</span>
                                        <span className="text-emerald-600 font-semibold">{c.is_active ? 'Active' : 'Paused'}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </div>
                )}
            </div>

            {/* Slide-over Reservation Drawer */}
            {selectedRes && (
                <div className="fixed inset-0 z-50 flex justify-end bg-slate-900/40">
                    <div className="w-full max-w-md bg-white h-full shadow-2xl flex flex-col justify-between p-6 overflow-y-auto">
                        <div className="space-y-5">
                            <div className="flex items-start justify-between border-b border-slate-200 pb-4">
                                <div>
                                    <span className="text-[10px] font-bold uppercase tracking-wider px-2 py-0.5 rounded bg-sky-100 text-sky-800">
                                        {selectedRes.status}
                                    </span>
                                    <h2 className="text-lg font-bold text-slate-900 mt-1">{selectedRes.guest_name}</h2>
                                    <p className="text-xs font-mono text-slate-500">{selectedRes.confirmation_code}</p>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setSelectedRes(null)}
                                    className="text-slate-400 hover:text-slate-700 text-lg font-bold px-2"
                                >
                                    ?
                                </button>
                            </div>

                            <div className="grid grid-cols-2 gap-3 text-xs bg-slate-50 p-3.5 rounded-lg border border-slate-200">
                                <div>
                                    <div className="text-slate-400">Room</div>
                                    <div className="font-bold text-slate-800">{selectedRes.room_number} ({selectedRes.room_type_name})</div>
                                </div>
                                <div>
                                    <div className="text-slate-400">Est. Total</div>
                                    <div className="font-bold text-slate-800">
                                        {property.currency_code} {Number(selectedRes.estimated_total_minor || 0).toLocaleString('id-ID')}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-slate-400">Check-in</div>
                                    <div className="font-semibold text-slate-800">{selectedRes.check_in_date}</div>
                                </div>
                                <div>
                                    <div className="text-slate-400">Check-out</div>
                                    <div className="font-semibold text-slate-800">{selectedRes.check_out_date}</div>
                                </div>
                            </div>

                            {/* Quick Move Room */}
                            <div className="space-y-2 text-xs">
                                <label className="block font-semibold text-slate-700">Move to Another Room</label>
                                <div className="flex gap-2">
                                    <select
                                        value={drawerMoveRoomId}
                                        onChange={(e) => setDrawerMoveRoomId(e.target.value)}
                                        className="flex-1 rounded-lg border border-slate-300 px-3 py-2 bg-white"
                                    >
                                        {matrix.rooms.map((r) => (
                                            <option key={r.room_id} value={r.room_id}>
                                                Room {r.room_number} ? {r.room_type_code}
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
                                        className="px-4 py-2 rounded-lg bg-[#0f2942] text-white font-semibold hover:bg-slate-800"
                                    >
                                        Move
                                    </button>
                                </div>
                            </div>

                            {/* Front Desk Actions */}
                            <div className="space-y-2 pt-2 border-t border-slate-200 text-xs">
                                <div className="font-semibold text-slate-700">Front Desk Actions</div>
                                <div className="grid grid-cols-2 gap-2">
                                    {selectedRes.status === 'confirmed' && (
                                        <button
                                            type="button"
                                            onClick={() => router.post(`/reservations/${selectedRes.reservation_id}/check-in`, {}, { onSuccess: () => setSelectedRes(null) })}
                                            className="px-3 py-2 rounded-lg bg-emerald-600 text-white font-semibold hover:bg-emerald-700"
                                        >
                                            Check-In Guest
                                        </button>
                                    )}
                                    {selectedRes.status === 'checked_in' && (
                                        <button
                                            type="button"
                                            onClick={() => router.post(`/reservations/${selectedRes.reservation_id}/check-out`, {}, { onSuccess: () => setSelectedRes(null) })}
                                            className="px-3 py-2 rounded-lg bg-amber-600 text-white font-semibold hover:bg-amber-700"
                                        >
                                            Check-Out Guest
                                        </button>
                                    )}
                                    {selectedRes.folio_id && (
                                        <Link
                                            href={`/folios/${selectedRes.folio_id}`}
                                            className="px-3 py-2 rounded-lg border border-slate-300 text-center font-semibold text-slate-700 hover:bg-slate-50"
                                        >
                                            Open Folio / Billing
                                        </Link>
                                    )}
                                </div>
                            </div>
                        </div>

                        <button
                            type="button"
                            onClick={() => setSelectedRes(null)}
                            className="w-full py-2 rounded-lg bg-slate-100 text-slate-700 text-xs font-semibold hover:bg-slate-200"
                        >
                            Close Drawer
                        </button>
                    </div>
                </div>
            )}

            {/* Quick Booking Modal */}
            {quickBookModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            qbForm.post('/tape-chart/quick-book', {
                                preserveScroll: true,
                                onSuccess: () => setQuickBookModal(null),
                            });
                        }}
                        className="w-full max-w-md bg-white rounded-xl shadow-2xl p-6 space-y-4 text-xs"
                    >
                        <div className="flex justify-between items-center border-b border-slate-200 pb-3">
                            <div>
                                <h3 className="text-sm font-bold text-slate-900">Quick Booking ? Room {quickBookModal.room.room_number}</h3>
                                <p className="text-slate-500">{qbForm.data.check_in_date} ? {qbForm.data.check_out_date}</p>
                            </div>
                            <button type="button" onClick={() => setQuickBookModal(null)} className="text-slate-400 hover:text-slate-700 text-lg font-bold">?</button>
                        </div>

                        <div className="grid grid-cols-2 gap-3">
                            <div>
                                <label className="block font-medium text-slate-600 mb-1">First Name *</label>
                                <input
                                    type="text"
                                    required
                                    value={qbForm.data.first_name}
                                    onChange={(e) => qbForm.setData('first_name', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2"
                                />
                            </div>
                            <div>
                                <label className="block font-medium text-slate-600 mb-1">Last Name *</label>
                                <input
                                    type="text"
                                    required
                                    value={qbForm.data.last_name}
                                    onChange={(e) => qbForm.setData('last_name', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2"
                                />
                            </div>
                            <div className="col-span-2">
                                <label className="block font-medium text-slate-600 mb-1">Guest Email</label>
                                <input
                                    type="email"
                                    value={qbForm.data.email}
                                    onChange={(e) => qbForm.setData('email', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2"
                                />
                            </div>
                        </div>

                        <div className="flex justify-end gap-2 pt-2">
                            <button type="button" onClick={() => setQuickBookModal(null)} className="px-4 py-2 rounded-lg border border-slate-300 font-semibold">
                                Cancel
                            </button>
                            <button type="submit" disabled={qbForm.processing} className="px-4 py-2 rounded-lg bg-teal-600 text-white font-semibold hover:bg-teal-700">
                                Confirm Booking
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </AppLayout>
    );
}