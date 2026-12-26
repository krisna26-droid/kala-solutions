import React, { useMemo, useState } from 'react';
import { useI18n } from '../i18n';

/**
 * Virtualized Tape Chart Grid (M07b)
 * Renders only the visible row slice (windowing) so 100+ rooms x 90 days stay <100ms.
 */
export default function TapeChartGrid({
    dates = [],
    rooms = [],
    onMoveReservation,
    rowHeight = 40,
    viewportHeight = 520,
}) {
    const { t } = useI18n();
    const [scrollTop, setScrollTop] = useState(0);
    const [selectedResRoom, setSelectedResRoom] = useState(null);

    const totalHeight = rooms.length * rowHeight;
    const overscan = 5;

    const { startIndex, visibleRooms } = useMemo(() => {
        const start = Math.max(0, Math.floor(scrollTop / rowHeight) - overscan);
        const visibleCount = Math.ceil(viewportHeight / rowHeight) + overscan * 2;
        const end = Math.min(rooms.length, start + visibleCount);
        return {
            startIndex: start,
            visibleRooms: rooms.slice(start, end),
        };
    }, [rooms, scrollTop, rowHeight, viewportHeight]);

    const handleCellClick = (room, date, cell) => {
        if (cell?.reservation_room_id) {
            setSelectedResRoom({
                reservationRoomId: cell.reservation_room_id,
                fromRoomId: room.room_id,
            });
            return;
        }

        if (selectedResRoom && !cell && onMoveReservation) {
            onMoveReservation(selectedResRoom.reservationRoomId, room.room_id);
            setSelectedResRoom(null);
        }
    };

    return (
        <div className="border border-slate-200 rounded-lg bg-white overflow-hidden">
            {selectedResRoom && (
                <div className="px-4 py-2 bg-amber-50 border-b border-amber-200 text-xs text-amber-800 flex items-center justify-between">
                    <span>
                        {t('tape_page.move_mode').replace(':id', selectedResRoom.reservationRoomId)}
                    </span>
                    <button
                        type="button"
                        onClick={() => setSelectedResRoom(null)}
                        className="underline font-medium"
                    >
                        {t('tape_page.cancel')}
                    </button>
                </div>
            )}

            <div
                className="overflow-auto relative"
                style={{ height: viewportHeight }}
                onScroll={(e) => setScrollTop(e.currentTarget.scrollTop)}
            >
                <div style={{ height: totalHeight + 36, position: 'relative' }}>
                    {/* Sticky Header */}
                    <div className="sticky top-0 z-20 flex bg-slate-50 border-b border-slate-200 text-xs font-semibold text-slate-600 h-9">
                        <div className="w-36 shrink-0 px-3 flex items-center border-r border-slate-200 sticky left-0 bg-slate-50 z-30">
                            {t('tape_page.room')}
                        </div>
                        {dates.map((d) => (
                            <div
                                key={d}
                                className="w-12 shrink-0 flex items-center justify-center border-r border-slate-100"
                            >
                                {d.slice(8, 10)}
                            </div>
                        ))}
                    </div>

                    {/* Virtualized Rows */}
                    <div
                        style={{
                            position: 'absolute',
                            top: 36 + startIndex * rowHeight,
                            left: 0,
                            right: 0,
                        }}
                    >
                        {visibleRooms.map((room) => (
                            <div
                                key={room.room_id}
                                className="flex border-b border-slate-100 text-xs"
                                style={{ height: rowHeight }}
                            >
                                <div className="w-36 shrink-0 px-3 flex flex-col justify-center border-r border-slate-200 sticky left-0 bg-white z-10">
                                    <span className="font-semibold text-slate-800">{room.room_number}</span>
                                    <span className="text-[10px] text-slate-500">{room.room_type_code}</span>
                                </div>
                                {dates.map((date) => {
                                    const cell = room.cells?.[date];
                                    const isSelected =
                                        cell?.reservation_room_id &&
                                        selectedResRoom?.reservationRoomId === cell.reservation_room_id;

                                    let cellClass = 'hover:bg-slate-50 cursor-pointer';
                                    if (cell?.block_type === 'ooo') {
                                        cellClass = 'bg-rose-100 text-rose-700 cursor-not-allowed';
                                    } else if (cell?.reservation_room_id) {
                                        cellClass = isSelected
                                            ? 'bg-amber-500 text-white font-semibold cursor-pointer'
                                            : 'bg-emerald-500 text-white cursor-pointer';
                                    }

                                    return (
                                        <div
                                            key={date}
                                            onClick={() => handleCellClick(room, date, cell)}
                                            className={`w-12 shrink-0 border-r border-slate-100 flex items-center justify-center ${cellClass}`}
                                            title={cell ? `${cell.block_type} #${cell.reservation_room_id || cell.maintenance_ticket_id || ''}` : 'Available'}
                                        >
                                            {cell?.block_type === 'ooo' ? 'OOO' : cell?.reservation_room_id ? `#${cell.reservation_room_id}` : ''}
                                        </div>
                                    );
                                })}
                            </div>
                        ))}
                    </div>
                </div>
            </div>
        </div>
    );
}
