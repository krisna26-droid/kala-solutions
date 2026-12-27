import React, { useEffect, useRef, useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import FormErrors from '../../Components/FormErrors';
import { GuestAlert, GuestBadges } from '../../Components/GuestFlags';
import ReservationStatus from '../../Components/ReservationStatus';
import Drawer from '../../Components/Drawer';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, sourceLabel, useI18n } from '../../i18n';

const inputCls =
    'w-full px-2.5 py-1.5 rounded-md border border-line-strong bg-white text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[11px] text-zinc-500 mb-1';
// Filter controls take their own width.
const filterCls = inputCls.replace('w-full ', '');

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
                        <div className="text-[11px] text-zinc-500">{t('new_booking.returning_guest')}</div>
                        <div className="flex flex-wrap items-center gap-1.5 text-xs font-semibold text-zinc-900">
                            {chosen.full_name}<GuestBadges guest={chosen} t={t} />
                        </div>
                        <div className="text-[11px] text-zinc-500">{[chosen.email, chosen.phone].filter(Boolean).join(' · ') || '-'}</div>
                    </div>
                    <button type="button" onClick={() => { onChoose(null); setQ(''); }} className="text-[11px] text-zinc-600 underline hover:text-zinc-900">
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
            {searching && <p className="text-[11px] text-zinc-400">{t('new_booking.searching')}</p>}
            {matches.length > 0 && (
                <ul className="rounded-md border border-line-soft divide-y divide-line-soft bg-white">
                    {matches.map((g) => (
                        <li key={g.id}>
                            <button type="button" onClick={() => onChoose(g)} className="w-full text-left px-2.5 py-1.5 hover:bg-surface-muted">
                                <span className="flex flex-wrap items-center gap-1.5 text-xs font-medium text-zinc-900">{g.full_name}<GuestBadges guest={g} t={t} /></span>
                                <span className="block text-[11px] text-zinc-500">{[g.email, g.phone].filter(Boolean).join(' · ') || '-'}</span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {!searching && q.trim().length >= 2 && matches.length === 0 && (
                <p className="text-[11px] text-zinc-400">{t('new_booking.no_returning_guest')}</p>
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
                                    className={`px-2 py-0.5 rounded border font-mono text-[11px] ${active ? 'bg-zinc-900 text-white border-zinc-900' : 'bg-white text-zinc-700 border-line-strong hover:bg-zinc-50'}`}>
                                    {room.room_number}
                                </button>
                            );
                        })}
                    </div>
                </div>
            )}
            {removable && (
                <button type="button" onClick={onRemove} className="text-[11px] text-rose-700 hover:underline">{t('new_booking.remove_line')}</button>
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
                    <p className="text-xs text-zinc-500">
                        {t('reservations.page_of')
                            .replace(':page', pagination.current_page)
                            .replace(':pages', pagination.last_page)
                            .replace(':total', pagination.total)}
                    </p>
                    <button
                        type="button"
                        onClick={() => setCreating(true)}
                        className="px-3.5 py-1.5 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-xs font-medium"
                    >
                        + {t('reservations.new_booking')}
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
                                <span className="text-[11px] text-zinc-500">{t('new_booking.summary').replace(':rooms', roomCount).replace(':capacity', capacity)}</span>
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
                                className="text-[11px] text-zinc-700 hover:text-zinc-900 underline underline-offset-2">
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
                                <p className="mt-1 text-[11px] text-zinc-500">{t('reservation_detail.allotment_hint')}</p>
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
                            className="w-full py-2 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-xs font-medium transition-colors disabled:opacity-50"
                        >
                            {t('reservations.create')}
                        </button>
                    </form>
                </Drawer>

                <div className="bg-white rounded-lg border border-line overflow-hidden">
                    <div className="px-4 py-3 border-b border-line-soft flex flex-wrap items-center justify-between gap-3">
                        <div className="flex flex-wrap items-center gap-1.5">
                            {[
                                ['all', t('reservations.all')],
                                ['checked_in', t('reservations.in_house')],
                                ['confirmed', t('reservations.confirmed')],
                                ['checked_out', t('reservations.checked_out')],
                                ['cancelled', t('reservations.cancelled')],
                                ['no_show', t('reservations.no_show')],
                            ].map(([val, lbl]) => (
                                <button
                                    key={val}
                                    type="button"
                                    onClick={() => setStatusFilter(val)}
                                    className={`px-2.5 py-1 rounded-md text-[11px] font-medium transition-colors ${
                                        statusFilter === val
                                            ? 'bg-zinc-900 text-white'
                                            : 'text-zinc-600 hover:bg-zinc-100'
                                    }`}
                                >
                                    {lbl}
                                </button>
                            ))}
                        </div>
                        <input
                            type="search"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder={t('reservations.search')}
                            aria-label={t('reservations.search')}
                            className="w-64 px-2.5 py-1 rounded-md border border-line-strong text-xs placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900"
                        />
                    </div>
                    <div className="px-4 py-2.5 border-b border-line-soft bg-surface-muted flex flex-wrap items-end gap-2.5 text-xs">
                        <label className="flex flex-col gap-1">
                            <span className="text-[11px] text-zinc-500">{t('reservations.filter_source')}</span>
                            <select value={filters.source ?? ''} onChange={(e) => applyFilter({ source: e.target.value || undefined })} className={`${filterCls} w-36`}>
                                <option value="">{t('reservations.filter_any')}</option>
                                {[...filterSources]
                                    .sort((a, b) => sourceLabel(a, locale).localeCompare(sourceLabel(b, locale)))
                                    .map((source) => <option key={source} value={source}>{sourceLabel(source, locale)}</option>)}
                            </select>
                        </label>
                        <label className="flex flex-col gap-1">
                            <span className="text-[11px] text-zinc-500">{t('reservations.filter_room_type')}</span>
                            <select value={filters.room_type_id ?? ''} onChange={(e) => applyFilter({ room_type_id: e.target.value || undefined })} className={`${filterCls} w-44`}>
                                <option value="">{t('reservations.filter_any')}</option>
                                {roomTypes.map((type) => <option key={type.id} value={type.id}>{type.name}</option>)}
                            </select>
                        </label>
                        <label className="flex flex-col gap-1">
                            <span className="text-[11px] text-zinc-500">{t('reservations.filter_dates')}</span>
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
                                    <span className="text-[11px] text-zinc-500">{t('reservations.date_from')}</span>
                                    <input type="date" value={filters.from ?? ''} max={filters.to || undefined}
                                        onChange={(e) => applyFilter({ from: e.target.value || undefined })} className={`${filterCls} w-36 font-mono`} />
                                </label>
                                <label className="flex flex-col gap-1">
                                    <span className="text-[11px] text-zinc-500">{t('reservations.date_to')}</span>
                                    <input type="date" value={filters.to ?? ''} min={filters.from || undefined}
                                        onChange={(e) => applyFilter({ to: e.target.value || undefined })} className={`${filterCls} w-36 font-mono`} />
                                </label>
                            </>
                        )}
                        {hasFilters && (
                            <button type="button" onClick={resetFilters} className="mb-1 text-[11px] text-zinc-600 underline underline-offset-2 hover:text-zinc-900">
                                {t('reservations.filter_reset')}
                            </button>
                        )}
                    </div>

                    <div className="overflow-x-auto">
                        <table className="w-full text-xs">
                            <thead>
                                <tr className="bg-surface-muted border-b border-line-soft text-left text-[11px] font-medium text-zinc-500">
                                    <th className="px-4 py-2.5">{t('reservations.col_code')}</th>
                                    <th className="px-4 py-2.5">{t('reservations.col_guest')}</th>
                                    <th className="px-4 py-2.5">{t('reservations.col_dates')}</th>
                                    <th className="px-4 py-2.5">{t('reservations.filter_source')}</th>
                                    <th className="px-4 py-2.5">{t('reservations.col_status')}</th>
                                    <th className="px-4 py-2.5 text-right">{t('reservations.col_balance')}</th>
                                    <th className="px-4 py-2.5 text-right">{t('reservations.col_actions')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-line-soft">
                                {filtered.length === 0 ? (
                                    <tr>
                                        <td colSpan="7" className="px-4 py-8 text-center text-zinc-500">
                                            {t('reservations_page.no_match')}
                                        </td>
                                    </tr>
                                ) : (
                                    filtered.map((r) => (
                                        <tr key={r.id} className="hover:bg-surface-muted transition-colors">
                                            <td className="px-4 py-2.5 font-mono text-[11px] font-medium whitespace-nowrap">
                                                <Link href={`/reservations/${r.id}`} className="text-zinc-800 underline-offset-2 hover:underline">
                                                    {r.confirmation_code}
                                                </Link>
                                            </td>
                                            <td className="px-4 py-2.5">
                                                <div className="font-medium text-zinc-900">
                                                    {r.guest_name}
                                                    {r.group_name && (
                                                        <span className="ml-1.5 px-1.5 py-0.5 rounded bg-indigo-50 text-indigo-700 border border-indigo-100 text-[10px] font-medium">
                                                            {r.group_name}
                                                        </span>
                                                    )}
                                                </div>
                                                <div className="text-[11px] text-zinc-500">
                                                    {r.room_number
                                                        ? <>{t('reservations.room_short')} <span className="font-mono text-zinc-700">{r.room_number}</span></>
                                                        : <span className="italic">{t('reservations.unassigned')}</span>} &middot; {r.room_type}
                                                    {r.rooms_count > 1 && <span className="ml-1 text-zinc-600">+{r.rooms_count - 1}</span>}
                                                </div>
                                            </td>
                                            <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-600 whitespace-nowrap tabular-nums">
                                                {r.check_in_date} &rarr; {r.check_out_date}
                                            </td>
                                            <td className="px-4 py-2.5 whitespace-nowrap text-zinc-600">{sourceLabel(r.source, locale)}</td>
                                            <td className="px-4 py-2.5 whitespace-nowrap">
                                                <ReservationStatus status={r.status} />
                                            </td>
                                            <td className={`px-4 py-2.5 text-right font-mono font-medium whitespace-nowrap tabular-nums ${r.balance_minor > 0 ? 'text-rose-700' : 'text-emerald-700'}`}>
                                                {formatMoney(r.balance_minor)}
                                            </td>
                                            <td className="px-4 py-2.5 text-right whitespace-nowrap">
                                                <div className="inline-flex items-center gap-1.5">
                                                    {r.can_check_in && (
                                                        <Link
                                                            href={`/reservations/${r.id}/check-in`}
                                                            className="px-2 py-1 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-[11px] font-medium"
                                                        >
                                                            {t('reservations.check_in')}
                                                        </Link>
                                                    )}
                                                    {r.status === 'checked_in' && (
                                                        <Link
                                                            href={`/reservations/${r.id}/check-out`}
                                                            className="px-2 py-1 rounded-md bg-amber-600 hover:bg-amber-700 text-white text-[11px] font-medium"
                                                        >
                                                            {t('reservations.check_out')}
                                                        </Link>
                                                    )}
                                                    {/* No folio yet (nothing charged or paid): the detail page is where one starts.
                                                        Staff without folio access (front desk) are not sent to a page they cannot open. */}
                                                    {canOpenFolios && (
                                                        <Link
                                                            href={r.folio_id ? `/folios/${r.folio_id}` : `/reservations/${r.id}`}
                                                            className="px-2 py-1 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-zinc-700 text-[11px] font-medium"
                                                        >
                                                            {t('reservations.folio')}
                                                        </Link>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                    {pagination.last_page > 1 && (
                        <div className="flex items-center justify-between gap-3 border-t border-line-soft px-4 py-2.5 text-[11px] text-zinc-500">
                            <span>
                                {t('reservations.page_of')
                                    .replace(':page', pagination.current_page)
                                    .replace(':pages', pagination.last_page)
                                    .replace(':total', pagination.total)}
                            </span>
                            <span className="inline-flex gap-1.5">
                                <button
                                    type="button"
                                    disabled={pagination.current_page <= 1}
                                    onClick={() => goToPage(pagination.current_page - 1)}
                                    className="px-2.5 py-1 rounded-md border border-line-strong text-zinc-700 hover:bg-zinc-50 disabled:opacity-40"
                                >
                                    {t('reservations.prev_page')}
                                </button>
                                <button
                                    type="button"
                                    disabled={pagination.current_page >= pagination.last_page}
                                    onClick={() => goToPage(pagination.current_page + 1)}
                                    className="px-2.5 py-1 rounded-md border border-line-strong text-zinc-700 hover:bg-zinc-50 disabled:opacity-40"
                                >
                                    {t('reservations.next_page')}
                                </button>
                            </span>
                        </div>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
