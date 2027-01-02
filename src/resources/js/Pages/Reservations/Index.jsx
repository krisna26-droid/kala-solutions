import React, { useEffect, useRef, useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { BadgeCheck, CalendarX2, ChevronLeft, ChevronRight, LogIn, LogOut, Plus, ReceiptText, Search, TriangleAlert, X } from 'lucide-react';
import Avatar from '../../Components/ui/Avatar';
import EmptyState from '../../Components/ui/EmptyState';
import Pill from '../../Components/ui/Pill';
import { formatStay } from '../../lib/dates';
import FormErrors from '../../Components/FormErrors';
import { GuestAlert, GuestBadges } from '../../Components/GuestFlags';
import ReservationStatus from '../../Components/ReservationStatus';
import Drawer from '../../Components/Drawer';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, sourceLabel, useI18n } from '../../i18n';

const inputCls =
    'w-full px-3 py-2 rounded-lg border border-line-strong bg-white text-[13px] text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[12px] text-zinc-500 mb-1';
// Filter controls take their own width.
const filterCls = inputCls.replace('w-full ', '').replace('py-2', 'py-1.5');

const STATUS_TABS = [
    ['all', 'reservations.all'],
    ['confirmed', 'reservations.confirmed'],
    ['checked_in', 'reservations.in_house'],
    ['checked_out', 'reservations.checked_out'],
    ['cancelled', 'reservations.cancelled'],
    ['no_show', 'reservations.no_show'],
];

/** Room numbers of the booking as small tags; a line still waiting for a room says so. */
function RoomCell({ row, t }) {
    const rooms = Array.isArray(row.rooms) ? row.rooms : [row.room_number ?? null];
    const shown = rooms.slice(0, 3);
    return (
        <div className="space-y-1">
            <div className="flex flex-wrap items-center gap-1">
                {shown.map((number, i) => (number
                    ? <span key={`${number}-${i}`} className="rounded-md bg-zinc-100 px-1.5 py-0.5 text-[12px] font-semibold text-zinc-800 tabular-nums">{number}</span>
                    : <Pill key={`u-${i}`} tone="warning">{t('reservations_v2.no_room')}</Pill>))}
                {rooms.length > shown.length && <span className="text-[12px] text-zinc-500">+{rooms.length - shown.length}</span>}
            </div>
            <div className="text-[12px] text-zinc-500 truncate max-w-[12rem]">{row.room_type}</div>
        </div>
    );
}

/** What the guest owes (red), has paid beyond the bill (blue), or nothing open. */
function BalanceCell({ amount, t }) {
    if (amount > 0) {
        return (
            <>
                <div className="font-semibold text-rose-700 tabular-nums">{formatMoney(amount)}</div>
                <div className="text-[12px] text-rose-700/80">{t('front_desk.owed')}</div>
            </>
        );
    }
    if (amount < 0) {
        return (
            <>
                <div className="font-semibold text-sky-800 tabular-nums">{formatMoney(-amount)}</div>
                <div className="text-[12px] text-sky-800/80">{t('front_desk.credit')}</div>
            </>
        );
    }
    return <div className="text-zinc-400 tabular-nums">{formatMoney(0)}</div>;
}

/**
 * C5.3a: finds a returning guest so the booking goes on their existing profile (and their VIP or
 * blacklist note shows before the booking is made). Searches after two characters, debounced.
 */
function ReturningGuestPicker({ chosen, onChoose, t }) {
    const [q, setQ] = useState('');
    const [matches, setMatches] = useState([]);
    const [searching, setSearching] = useState(false);

    useEffect(() => {
        const term = q.trim();
        if (chosen || term.length < 2) {
            setMatches([]);
            return undefined;
        }
        const controller = new AbortController();
        const timer = setTimeout(() => {
            setSearching(true);
            fetch(`/reservations/guest-lookup?q=${encodeURIComponent(term)}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: controller.signal,
            })
                .then((r) => (r.ok ? r.json() : { guests: [] }))
                .then((body) => setMatches(body.guests || []))
                .catch(() => {})
                .finally(() => setSearching(false));
        }, 250);
        return () => { clearTimeout(timer); controller.abort(); };
    }, [q, chosen]);

    if (chosen) {
        return (
            <div className="rounded-md border border-line-soft bg-surface-muted p-2.5 space-y-2">
                <div className="flex items-start justify-between gap-2">
                    <div>
                        <div className="text-[12px] text-zinc-500">{t('new_booking.returning_guest')}</div>
                        <div className="flex flex-wrap items-center gap-1.5 text-xs font-semibold text-zinc-900">
                            {chosen.full_name}<GuestBadges guest={chosen} t={t} />
                        </div>
                        <div className="text-[12px] text-zinc-500">{[chosen.email, chosen.phone].filter(Boolean).join(' · ') || '-'}</div>
                    </div>
                    <button type="button" onClick={() => { onChoose(null); setQ(''); }} className="text-[12px] text-zinc-600 underline hover:text-zinc-900">
                        {t('new_booking.change_guest')}
                    </button>
                </div>
                <GuestAlert guest={chosen} t={t} />
            </div>
        );
    }

    return (
        <div className="space-y-1">
            <label htmlFor="nb_find" className={labelCls}>{t('new_booking.find_guest')}</label>
            <input id="nb_find" type="search" value={q} onChange={(e) => setQ(e.target.value)} autoComplete="off"
                placeholder={t('new_booking.find_guest_ph')} className={inputCls} />
            {searching && <p className="text-[12px] text-zinc-400">{t('new_booking.searching')}</p>}
            {matches.length > 0 && (
                <ul className="rounded-md border border-line-soft divide-y divide-line-soft bg-white">
                    {matches.map((g) => (
                        <li key={g.id}>
                            <button type="button" onClick={() => onChoose(g)} className="w-full text-left px-2.5 py-1.5 hover:bg-surface-muted">
                                <span className="flex flex-wrap items-center gap-1.5 text-xs font-medium text-zinc-900">{g.full_name}<GuestBadges guest={g} t={t} /></span>
                                <span className="block text-[12px] text-zinc-500">{[g.email, g.phone].filter(Boolean).join(' · ') || '-'}</span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {!searching && q.trim().length >= 2 && matches.length === 0 && (
                <p className="text-[12px] text-zinc-400">{t('new_booking.no_returning_guest')}</p>
            )}
        </div>
    );
}

/** One booking line: a room type, how many rooms, optional specific rooms and an optional group price. */
function BookingLine({ line, index, roomTypes, rooms, takenRoomIds = [], canSetRate, onChange, onRemove, removable, t }) {
    // Rooms taken on any night of the picked dates are not offered.
    const typeRooms = rooms.filter((r) => String(r.room_type_id) === String(line.room_type_id) && !takenRoomIds.includes(r.id));
    const toggleRoom = (id) => {
        const selected = line.room_ids.includes(id) ? line.room_ids.filter((x) => x !== id) : [...line.room_ids, id];
        onChange({ ...line, room_ids: selected.slice(0, Number(line.quantity) || 1) });
    };

    return (
        <div className="p-2.5 rounded-md border border-line-soft bg-surface-muted space-y-2">
            <div className="grid grid-cols-6 gap-2 items-end">
                <div className="col-span-3">
                    <label htmlFor={`line_type_${index}`} className={labelCls}>{t('new_booking.room_type')}</label>
                    <select id={`line_type_${index}`} value={line.room_type_id} className={inputCls}
                        onChange={(e) => onChange({ ...line, room_type_id: e.target.value, room_ids: [] })}>
                        {roomTypes.map((rt) => (
                            <option key={rt.id} value={rt.id}>{rt.name}</option>
                        ))}
                    </select>
                </div>
                <div className="col-span-1">
                    <label htmlFor={`line_qty_${index}`} className={labelCls}>{t('new_booking.quantity')}</label>
                    <input id={`line_qty_${index}`} type="number" min="1" max="50" value={line.quantity} className={`${inputCls} font-mono`}
                        onChange={(e) => onChange({ ...line, quantity: e.target.value, room_ids: line.room_ids.slice(0, Number(e.target.value) || 1) })} />
                </div>
                {canSetRate ? (
                    <div className="col-span-2">
                        <label htmlFor={`line_rate_${index}`} className={labelCls}>{t('new_booking.group_rate')}</label>
                        <input id={`line_rate_${index}`} type="number" min="0" value={line.rate_minor} placeholder={t('new_booking.daily_rate')}
                            className={`${inputCls} font-mono`} onChange={(e) => onChange({ ...line, rate_minor: e.target.value })} />
                    </div>
                ) : (
                    <div className="col-span-2" />
                )}
            </div>
            {typeRooms.length > 0 && (
                <div>
                    <div className={labelCls}>{t('new_booking.assign_rooms')}</div>
                    <div className="flex flex-wrap gap-1.5">
                        {typeRooms.map((room) => {
                            const active = line.room_ids.includes(room.id);
                            return (
                                <button key={room.id} type="button" onClick={() => toggleRoom(room.id)} aria-pressed={active}
                                    className={`px-2 py-0.5 rounded border font-mono text-[12px] ${active ? 'bg-zinc-900 text-white border-zinc-900' : 'bg-white text-zinc-700 border-line-strong hover:bg-zinc-50'}`}>
                                    {room.room_number}
                                </button>
                            );
                        })}
                    </div>
                </div>
            )}
            {removable && (
                <button type="button" onClick={onRemove} className="text-[12px] text-rose-700 hover:underline">{t('new_booking.remove_line')}</button>
            )}
        </div>
    );
}

export default function ReservationsIndex({
    reservations,
    rooms,
    roomTypes = [],
    sourceOptions = [],
    filterSources = [],
    segmentOptions = [],
    allotmentOptions = [],
    canSetRoomRate = false,
    canOpenFolios = false,
    pagination = { current_page: 1, last_page: 1, total: 0 },
    statusCounts = {},
    filters = { status: 'all', q: '' },
}) {
    const { t, locale } = useI18n();
    // Filtering, search and paging run on the server, so the list stays fast as bookings pile up.
    const [query, setQuery] = useState(filters.q ?? '');
    const statusFilter = filters.status ?? 'all';
    // Every filter in the address, so a filtered list can be refreshed, bookmarked or shared.
    const current = {
        status: statusFilter === 'all' ? undefined : statusFilter,
        q: query.trim() || undefined,
        source: filters.source || undefined,
        room_type_id: filters.room_type_id || undefined,
        date_type: filters.date_type || undefined,
        from: filters.date_type ? filters.from || undefined : undefined,
        to: filters.date_type ? filters.to || undefined : undefined,
    };
    const visit = (params) => router.get('/reservations', params, { preserveState: true, preserveScroll: true, replace: true });
    const applyFilter = (changes) => visit({ ...current, ...changes, page: undefined });
    const setStatusFilter = (status) => applyFilter({ status: status === 'all' ? undefined : status });
    const goToPage = (page) => visit({ ...current, page });
    const hasFilters = Boolean(current.status || current.q || current.source || current.room_type_id || current.date_type);
    const resetFilters = () => { setQuery(''); visit({}); };

    // The new booking opens beside the list; ?new=1 (from the dashboard) opens it straight away.
    const [creating, setCreating] = useState(() => typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('new') === '1');
    const firstSearch = useRef(true);
    useEffect(() => {
        if (firstSearch.current) {
            firstSearch.current = false;
            return undefined;
        }
        const timer = setTimeout(() => setStatusFilter(statusFilter), 300);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [query]);

    const { activeProperty } = usePage().props;
    const defaultIn = activeProperty?.current_business_date || new Date().toISOString().slice(0, 10);
    const defaultOut = (() => { const d = new Date(`${defaultIn}T00:00:00Z`); d.setUTCDate(d.getUTCDate() + 2); return d.toISOString().slice(0, 10); })();
    const emptyLine = () => ({ room_type_id: roomTypes[0]?.id ?? '', quantity: 1, room_ids: [], rate_minor: '' });

    const [returningGuest, setReturningGuest] = useState(null);
    const { data, setData, post, processing, reset, errors, transform } = useForm({
        guest_id: '',
        first_name: '',
        last_name: '',
        email: '',
        phone: '',
        doc_type: 'PASSPORT',
        issuing_country: 'ID',
        id_number: '',
        check_in_date: defaultIn,
        check_out_date: defaultOut,
        adults: 2,
        children: 0,
        source: 'direct',
        market_segment_id: '',
        allotment_id: '',
        group_name: '',
        notes: '',
        lines: [emptyLine()],
    });

    const filtered = reservations;

    // Rooms taken on any night of the picked dates; a room picked before the dates changed and
    // now taken is unpicked so the form never sends it.
    const [takenRoomIds, setTakenRoomIds] = useState([]);
    useEffect(() => {
        if (!data.check_in_date || !data.check_out_date || data.check_out_date <= data.check_in_date) {
            setTakenRoomIds([]);
            return undefined;
        }
        const controller = new AbortController();
        const query = new URLSearchParams({ check_in_date: data.check_in_date, check_out_date: data.check_out_date });
        fetch(`/reservations/taken-rooms?${query}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            signal: controller.signal,
        })
            .then((r) => (r.ok ? r.json() : { room_ids: [] }))
            .then((body) => {
                const taken = (body.room_ids || []).map(Number);
                setTakenRoomIds(taken);
                if (data.lines.some((l) => l.room_ids.some((id) => taken.includes(Number(id))))) {
                    setData('lines', data.lines.map((l) => ({ ...l, room_ids: l.room_ids.filter((id) => !taken.includes(Number(id))) })));
                }
            })
            .catch(() => {});
        return () => controller.abort();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data.check_in_date, data.check_out_date]);

    const roomCount = data.lines.reduce((sum, line) => sum + (Number(line.quantity) || 0), 0);
    const capacity = data.lines.reduce((sum, line) => {
        const type = roomTypes.find((rt) => String(rt.id) === String(line.room_type_id));
        return sum + (Number(line.quantity) || 0) * (Number(type?.max_occupancy) || 0);
    }, 0);

    const updateLine = (index, line) => setData('lines', data.lines.map((l, i) => (i === index ? line : l)));

    const submit = (e) => {
        e.preventDefault();
        transform((d) => ({
            ...d,
            guest_id: d.guest_id || null,
            lines: d.lines.map((l) => ({
                room_type_id: l.room_type_id,
                quantity: l.quantity,
                room_ids: l.room_ids,
                rate_minor: canSetRoomRate && l.rate_minor !== '' ? l.rate_minor : null,
            })),
        }));
        post('/reservations', { onSuccess: () => { reset(); setReturningGuest(null); setCreating(false); } });
    };

    return (
        <AppLayout title={t('reservations.title')}>
            <div className="space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="text-[13px] text-zinc-500">{t('reservations_v2.intro')}</p>
                    <button
                        type="button"
                        onClick={() => setCreating(true)}
                        className="inline-flex items-center gap-1.5 rounded-lg bg-zinc-900 px-3.5 py-2 text-[13px] font-medium text-white hover:bg-zinc-800"
                    >
                        <Plus aria-hidden="true" className="w-4 h-4" /> {t('reservations.new_booking')}
                    </button>
                </div>

                <Drawer open={creating} onClose={() => setCreating(false)} title={t('reservations.new_booking')} subtitle={t('new_booking.subtitle')}>
                    <form onSubmit={submit} className="space-y-3 text-xs">
                        <FormErrors errors={errors} />
                        <ReturningGuestPicker
                            chosen={returningGuest}
                            onChoose={(g) => { setReturningGuest(g); setData('guest_id', g ? g.id : ''); }}
                            t={t}
                        />
                        {!returningGuest && (<>
                        <div className="grid grid-cols-2 gap-2">
                            <div>
                                <label htmlFor="nb_first" className={labelCls}>{t('new_booking.first_name')}</label>
                                <input id="nb_first" placeholder="Putu" value={data.first_name} onChange={(e) => setData('first_name', e.target.value)} className={inputCls} required maxLength={100} />
                            </div>
                            <div>
                                <label htmlFor="nb_last" className={labelCls}>{t('new_booking.last_name')}</label>
                                <input id="nb_last" placeholder="Mahendra" value={data.last_name} onChange={(e) => setData('last_name', e.target.value)} className={inputCls} required maxLength={100} />
                            </div>
                        </div>
                        <div className="grid grid-cols-2 gap-2">
                            <div>
                                <label htmlFor="nb_email" className={labelCls}>{t('new_booking.email')}</label>
                                <input id="nb_email" type="email" value={data.email} onChange={(e) => setData('email', e.target.value)} className={inputCls} />
                            </div>
                            <div>
                                <label htmlFor="nb_phone" className={labelCls}>{t('new_booking.phone')}</label>
                                <input id="nb_phone" value={data.phone} onChange={(e) => setData('phone', e.target.value)} className={inputCls} maxLength={40} />
                            </div>
                        </div>
                        <div className="grid grid-cols-3 gap-2">
                            <div>
                                <label htmlFor="nb_doc" className={labelCls}>{t('new_booking.id_type')}</label>
                                <select id="nb_doc" value={data.doc_type} onChange={(e) => setData('doc_type', e.target.value)} className={inputCls}>
                                    <option value="PASSPORT">PASSPORT</option>
                                    <option value="KTP">KTP</option>
                                </select>
                            </div>
                            <div>
                                <label htmlFor="nb_country" className={labelCls}>ISO2</label>
                                <input id="nb_country" placeholder="ID" maxLength={2} value={data.issuing_country} onChange={(e) => setData('issuing_country', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                            </div>
                            <div>
                                <label htmlFor="nb_idnum" className={labelCls}>{t('new_booking.id_number')}</label>
                                <input id="nb_idnum" value={data.id_number} onChange={(e) => setData('id_number', e.target.value)} className={`${inputCls} font-mono`} />
                            </div>
                        </div>
                        </>)}
                        <div className="grid grid-cols-2 gap-2">
                            <div>
                                <label htmlFor="nb_in" className={labelCls}>Check-in</label>
                                <input id="nb_in" type="date" value={data.check_in_date} onChange={(e) => setData('check_in_date', e.target.value)} className={`${inputCls} font-mono`} required />
                            </div>
                            <div>
                                <label htmlFor="nb_out" className={labelCls}>Check-out</label>
                                <input id="nb_out" type="date" value={data.check_out_date} onChange={(e) => setData('check_out_date', e.target.value)} className={`${inputCls} font-mono`} required />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <div className="flex items-center justify-between">
                                <span className={labelCls}>{t('new_booking.rooms')}</span>
                                <span className="text-[12px] text-zinc-500">{t('new_booking.summary').replace(':rooms', roomCount).replace(':capacity', capacity)}</span>
                            </div>
                            {data.lines.map((line, index) => (
                                <BookingLine
                                    key={index}
                                    line={line}
                                    index={index}
                                    roomTypes={roomTypes}
                                    rooms={rooms}
                                    takenRoomIds={takenRoomIds}
                                    canSetRate={canSetRoomRate}
                                    removable={data.lines.length > 1}
                                    onChange={(next) => updateLine(index, next)}
                                    onRemove={() => setData('lines', data.lines.filter((_, i) => i !== index))}
                                    t={t}
                                />
                            ))}
                            <button type="button" onClick={() => setData('lines', [...data.lines, emptyLine()])}
                                className="text-[12px] text-zinc-700 hover:text-zinc-900 underline underline-offset-2">
                                + {t('new_booking.add_line')}
                            </button>
                        </div>

                        <div className="grid grid-cols-3 gap-2">
                            <div>
                                <label htmlFor="nb_adults" className={labelCls}>{t('reservation_detail.adults')}</label>
                                <input id="nb_adults" type="number" min="1" value={data.adults} onChange={(e) => setData('adults', e.target.value)} className={`${inputCls} font-mono`} required />
                            </div>
                            <div>
                                <label htmlFor="nb_children" className={labelCls}>{t('reservation_detail.children')}</label>
                                <input id="nb_children" type="number" min="0" value={data.children} onChange={(e) => setData('children', e.target.value)} className={`${inputCls} font-mono`} required />
                            </div>
                            <div>
                                <label htmlFor="nb_source" className={labelCls}>{t('reservation_detail.source')}</label>
                                <select id="nb_source" value={data.source} onChange={(e) => setData('source', e.target.value)} className={inputCls}>
                                    {sourceOptions.map((option) => (
                                        <option key={option} value={option}>{t(`reservation_detail.sources.${option}`)}</option>
                                    ))}
                                </select>
                            </div>
                        </div>
                        {allotmentOptions.length > 0 && (
                            <div>
                                <label htmlFor="nb_allotment" className={labelCls}>{t('reservation_detail.allotment')}</label>
                                <select id="nb_allotment" value={data.allotment_id} onChange={(e) => setData('allotment_id', e.target.value)} className={inputCls}>
                                    <option value="">{t('reservation_detail.no_allotment')}</option>
                                    {allotmentOptions.map((allotment) => (
                                        <option key={allotment.id} value={allotment.id}>
                                            {allotment.code} · {allotment.name} ({roomTypes.find((type) => type.id === allotment.room_type_id)?.name ?? ''}, {allotment.start_date} → {allotment.end_date})
                                        </option>
                                    ))}
                                </select>
                                <p className="mt-1 text-[12px] text-zinc-500">{t('reservation_detail.allotment_hint')}</p>
                            </div>
                        )}
                        {segmentOptions.length > 0 && (
                            <div>
                                <label htmlFor="nb_segment" className={labelCls}>{t('reservation_detail.segment')}</label>
                                <select id="nb_segment" value={data.market_segment_id} onChange={(e) => setData('market_segment_id', e.target.value)} className={inputCls}>
                                    <option value="">{t('reservation_detail.no_segment')}</option>
                                    {segmentOptions.map((segment) => (
                                        <option key={segment.id} value={segment.id}>{segment.name} ({segment.code})</option>
                                    ))}
                                </select>
                            </div>
                        )}
                        <div>
                            <label htmlFor="nb_group" className={labelCls}>{t('reservation_detail.group_name')}</label>
                            <input id="nb_group" value={data.group_name} onChange={(e) => setData('group_name', e.target.value)} className={inputCls}
                                placeholder={t('reservation_detail.group_name_placeholder')} maxLength={120} />
                        </div>
                        <div>
                            <label htmlFor="nb_notes" className={labelCls}>{t('reservation_detail.notes')}</label>
                            <textarea id="nb_notes" rows={2} value={data.notes} onChange={(e) => setData('notes', e.target.value)} className={inputCls} maxLength={2000} />
                        </div>
                        <button
                            type="submit"
                            disabled={processing || roomCount === 0}
                            className="w-full py-2.5 rounded-lg bg-zinc-900 hover:bg-zinc-800 text-white text-[13px] font-medium transition-colors disabled:opacity-50"
                        >
                            {t('reservations.create')}
                        </button>
                    </form>
                </Drawer>

                <section className="bg-white rounded-card border border-line" aria-label={t('reservations_v2.list_label')}>
                    <div className="px-4 sm:px-5 pt-3 pb-3 border-b border-line-soft space-y-3">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div role="tablist" aria-label={t('reservations.col_status')} className="-mx-1 flex gap-1 overflow-x-auto px-1">
                                {STATUS_TABS.map(([value, key]) => {
                                    const active = statusFilter === value;
                                    return (
                                        <button
                                            key={value}
                                            type="button"
                                            role="tab"
                                            aria-selected={active}
                                            onClick={() => setStatusFilter(value)}
                                            className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-lg px-3 py-1.5 text-[13px] font-medium transition-colors ${
                                                active ? 'bg-zinc-900 text-white' : 'text-zinc-600 hover:bg-surface-hover hover:text-zinc-900'
                                            }`}
                                        >
                                            {t(key)}
                                            <span className={`tabular-nums text-[12px] ${active ? 'text-zinc-300' : 'text-zinc-400'}`}>{statusCounts[value] ?? 0}</span>
                                        </button>
                                    );
                                })}
                            </div>
                            <label className="relative w-full sm:w-72">
                                <span className="sr-only">{t('reservations.search')}</span>
                                <Search aria-hidden="true" className="w-4 h-4 text-zinc-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                                <input
                                    type="search"
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                    placeholder={t('reservations.search')}
                                    className="w-full rounded-lg border border-line-strong bg-white pl-9 pr-3 py-2 text-[13px] placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900"
                                />
                            </label>
                        </div>
                        <div className="flex flex-wrap items-end gap-2.5">
                            <label className="flex flex-col gap-1">
                                <span className="text-[12px] text-zinc-500">{t('reservations.filter_source')}</span>
                                <select value={filters.source ?? ''} onChange={(e) => applyFilter({ source: e.target.value || undefined })} className={`${filterCls} w-40`}>
                                    <option value="">{t('reservations.filter_any')}</option>
                                    {[...filterSources]
                                        .sort((a, b) => sourceLabel(a, locale).localeCompare(sourceLabel(b, locale)))
                                        .map((source) => <option key={source} value={source}>{sourceLabel(source, locale)}</option>)}
                                </select>
                            </label>
                            <label className="flex flex-col gap-1">
                                <span className="text-[12px] text-zinc-500">{t('reservations.filter_room_type')}</span>
                                <select value={filters.room_type_id ?? ''} onChange={(e) => applyFilter({ room_type_id: e.target.value || undefined })} className={`${filterCls} w-44`}>
                                    <option value="">{t('reservations.filter_any')}</option>
                                    {roomTypes.map((type) => <option key={type.id} value={type.id}>{type.name}</option>)}
                                </select>
                            </label>
                            <label className="flex flex-col gap-1">
                                <span className="text-[12px] text-zinc-500">{t('reservations.filter_dates')}</span>
                                <select value={filters.date_type ?? ''} onChange={(e) => applyFilter({ date_type: e.target.value || undefined })} className={`${filterCls} w-36`}>
                                    <option value="">{t('reservations.filter_any')}</option>
                                    <option value="arrival">{t('reservations.date_arrival')}</option>
                                    <option value="departure">{t('reservations.date_departure')}</option>
                                    <option value="stay">{t('reservations.date_stay')}</option>
                                </select>
                            </label>
                            {filters.date_type && (
                                <>
                                    <label className="flex flex-col gap-1">
                                        <span className="text-[12px] text-zinc-500">{t('reservations.date_from')}</span>
                                        <input type="date" value={filters.from ?? ''} max={filters.to || undefined}
                                            onChange={(e) => applyFilter({ from: e.target.value || undefined })} className={`${filterCls} w-40 tabular-nums`} />
                                    </label>
                                    <label className="flex flex-col gap-1">
                                        <span className="text-[12px] text-zinc-500">{t('reservations.date_to')}</span>
                                        <input type="date" value={filters.to ?? ''} min={filters.from || undefined}
                                            onChange={(e) => applyFilter({ to: e.target.value || undefined })} className={`${filterCls} w-40 tabular-nums`} />
                                    </label>
                                </>
                            )}
                            {hasFilters && (
                                <button type="button" onClick={resetFilters}
                                    className="mb-0.5 inline-flex items-center gap-1 rounded-lg px-2.5 py-1.5 text-[13px] text-zinc-600 hover:bg-surface-hover hover:text-zinc-900">
                                    <X aria-hidden="true" className="w-3.5 h-3.5" /> {t('reservations.filter_reset')}
                                </button>
                            )}
                        </div>
                    </div>

                    {filtered.length === 0 ? (
                        <EmptyState
                            icon={hasFilters ? Search : CalendarX2}
                            title={hasFilters ? t('reservations_page.no_match') : t('reservations_v2.empty')}
                            hint={hasFilters ? undefined : t('reservations_v2.empty_hint')}
                        >
                            {hasFilters && (
                                <button type="button" onClick={resetFilters}
                                    className="rounded-lg border border-line-strong bg-white px-3 py-1.5 text-[13px] font-medium text-zinc-800 hover:bg-surface-hover">
                                    {t('reservations.filter_reset')}
                                </button>
                            )}
                        </EmptyState>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-[13px]">
                                <thead>
                                    <tr className="border-b border-line-soft text-left text-[12px] font-medium text-zinc-500">
                                        <th scope="col" className="px-4 sm:px-5 py-2.5 font-medium">{t('reservations_v2.col_guest')}</th>
                                        <th scope="col" className="px-4 py-2.5 font-medium">{t('reservations.col_dates')}</th>
                                        <th scope="col" className="px-4 py-2.5 font-medium">{t('reservations_v2.col_rooms')}</th>
                                        <th scope="col" className="px-4 py-2.5 font-medium">{t('reservations.filter_source')}</th>
                                        <th scope="col" className="px-4 py-2.5 font-medium">{t('reservations.col_status')}</th>
                                        <th scope="col" className="px-4 py-2.5 font-medium text-right">{t('reservations.col_balance')}</th>
                                        <th scope="col" className="px-4 sm:px-5 py-2.5 font-medium text-right"><span className="sr-only">{t('reservations.col_actions')}</span></th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-line-soft">
                                    {filtered.map((r) => (
                                        <tr key={r.id} className="align-top hover:bg-surface-muted/60 transition-colors">
                                            <td className="px-4 sm:px-5 py-3">
                                                <div className="flex items-start gap-3 min-w-[15rem]">
                                                    <Avatar name={r.guest_name} size="sm" />
                                                    <div className="min-w-0">
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <Link href={`/reservations/${r.id}`} className="font-semibold text-zinc-950 underline-offset-2 hover:underline">
                                                                {r.guest_name}
                                                            </Link>
                                                            {r.is_vip && <Pill tone="warning" icon={BadgeCheck}>{t('guests.vip')}</Pill>}
                                                            {r.is_blacklisted && <Pill tone="danger" icon={TriangleAlert}>{t('guests.blacklisted')}</Pill>}
                                                        </div>
                                                        <div className="mt-0.5 text-[12px] text-zinc-500">
                                                            <span className="tabular-nums">{r.confirmation_code}</span>
                                                            {r.group_name && <>{' · '}<span className="text-sky-800">{r.group_name}</span></>}
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                            <td className="px-4 py-3 whitespace-nowrap">
                                                <div className="text-zinc-800 tabular-nums">{formatStay(r.check_in_date, r.check_out_date, locale)}</div>
                                                <div className="text-[12px] text-zinc-500">
                                                    {t('reservations_v2.nights').replace(':count', r.nights ?? '')}
                                                </div>
                                            </td>
                                            <td className="px-4 py-3"><RoomCell row={r} t={t} /></td>
                                            <td className="px-4 py-3 whitespace-nowrap text-zinc-600">{sourceLabel(r.source, locale)}</td>
                                            <td className="px-4 py-3 whitespace-nowrap"><ReservationStatus status={r.status} /></td>
                                            <td className="px-4 py-3 text-right whitespace-nowrap"><BalanceCell amount={r.balance_minor} t={t} /></td>
                                            <td className="px-4 sm:px-5 py-3 text-right whitespace-nowrap">
                                                <div className="inline-flex items-center gap-1.5">
                                                    {r.can_check_in && (
                                                        <Link
                                                            href={`/reservations/${r.id}/check-in`}
                                                            className="inline-flex items-center gap-1.5 rounded-lg bg-emerald-700 px-3 py-1.5 text-[13px] font-medium text-white hover:bg-emerald-800"
                                                        >
                                                            <LogIn aria-hidden="true" className="w-4 h-4" /> {t('reservations.check_in')}
                                                        </Link>
                                                    )}
                                                    {r.status === 'checked_in' && (
                                                        <Link
                                                            href={`/reservations/${r.id}/check-out`}
                                                            className="inline-flex items-center gap-1.5 rounded-lg bg-zinc-900 px-3 py-1.5 text-[13px] font-medium text-white hover:bg-zinc-800"
                                                        >
                                                            <LogOut aria-hidden="true" className="w-4 h-4" /> {t('reservations.check_out')}
                                                        </Link>
                                                    )}
                                                    {/* No folio yet (nothing charged or paid): the detail page is where one starts.
                                                        Staff without folio access (front desk) are not sent to a page they cannot open. */}
                                                    {canOpenFolios && (
                                                        <Link
                                                            href={r.folio_id ? `/folios/${r.folio_id}` : `/reservations/${r.id}`}
                                                            title={t('reservations.folio')}
                                                            aria-label={`${t('reservations.folio')} ${r.confirmation_code}`}
                                                            className="inline-flex items-center justify-center rounded-lg border border-line-strong bg-white w-8 h-8 text-zinc-700 hover:bg-surface-hover"
                                                        >
                                                            <ReceiptText aria-hidden="true" className="w-4 h-4" />
                                                        </Link>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    {pagination.total > 0 && (
                        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line-soft px-4 sm:px-5 py-3 text-[13px] text-zinc-500">
                            <span className="tabular-nums">
                                {t('reservations_v2.showing')
                                    .replace(':from', (pagination.current_page - 1) * (pagination.per_page ?? 50) + 1)
                                    .replace(':to', (pagination.current_page - 1) * (pagination.per_page ?? 50) + filtered.length)
                                    .replace(':total', pagination.total)}
                            </span>
                            {pagination.last_page > 1 && (
                                <span className="inline-flex items-center gap-1.5">
                                    <button
                                        type="button"
                                        disabled={pagination.current_page <= 1}
                                        onClick={() => goToPage(pagination.current_page - 1)}
                                        className="inline-flex items-center gap-1 rounded-lg border border-line-strong bg-white px-2.5 py-1.5 text-zinc-700 hover:bg-surface-hover disabled:opacity-40"
                                    >
                                        <ChevronLeft aria-hidden="true" className="w-4 h-4" /> {t('reservations.prev_page')}
                                    </button>
                                    <span className="px-1 tabular-nums">{pagination.current_page} / {pagination.last_page}</span>
                                    <button
                                        type="button"
                                        disabled={pagination.current_page >= pagination.last_page}
                                        onClick={() => goToPage(pagination.current_page + 1)}
                                        className="inline-flex items-center gap-1 rounded-lg border border-line-strong bg-white px-2.5 py-1.5 text-zinc-700 hover:bg-surface-hover disabled:opacity-40"
                                    >
                                        {t('reservations.next_page')} <ChevronRight aria-hidden="true" className="w-4 h-4" />
                                    </button>
                                </span>
                            )}
                        </div>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
