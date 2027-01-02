import React, { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { BedDouble, ClipboardList, FileText, ListChecks, LogIn, LogOut, Play, Sparkles, Wrench, X } from 'lucide-react';
import AppLayout from '../../Layouts/AppLayout';
import Avatar from '../../Components/ui/Avatar';
import EmptyState from '../../Components/ui/EmptyState';
import Pill from '../../Components/ui/Pill';
import SegmentBar from '../../Components/charts/SegmentBar';
import { formatDate } from '../../lib/dates';
import { useI18n } from '../../i18n';

const STATUS_TONE = { dirty: 'warning', clean: 'info', inspected: 'success' };
const TASK_TONE = { pending: 'warning', in_progress: 'info', clean: 'success', inspected: 'success' };
const STATUSES = ['dirty', 'clean', 'inspected'];
const NO_STAY = { occupancy: 'vacant', arriving: false };

function StatusPill({ status, t }) {
    return <Pill tone={STATUS_TONE[status] ?? 'neutral'}>{t(`housekeeping.status_${status}`)}</Pill>;
}

export function TaskTypePill({ type, t }) {
    if (!type) return null;
    return <Pill tone="neutral">{t(`housekeeping.type_${type}`)}</Pill>;
}

function TaskPill({ status, t }) {
    return <Pill tone={TASK_TONE[status] ?? 'warning'}>{t(`housekeeping.task_${status}`)}</Pill>;
}

/** Cleaning order: a dirty room someone arrives in today first, then rooms vacated today. */
function rank(room) {
    const stay = room.stay ?? NO_STAY;
    if (room.housekeeping_status === 'dirty') {
        if (stay.arriving) return 0;
        if (stay.occupancy === 'departing') return 1;
        return 2;
    }
    if (room.housekeeping_status === 'clean') return stay.arriving ? 3 : 4;
    return 5;
}

/** What the room's stays mean today, in words and an icon, so nothing rests on colour alone. */
function StayTags({ stay = NO_STAY, t }) {
    return (
        <div className="flex flex-wrap items-center gap-1.5">
            {stay.occupancy === 'departing' && <Pill tone="neutral" icon={LogOut}>{t('hk_v2.departing')}</Pill>}
            {stay.occupancy === 'occupied' && <Pill tone="neutral" icon={BedDouble}>{t('hk_v2.occupied')}</Pill>}
            {stay.arriving && <Pill tone="brand" icon={LogIn}>{t('hk_v2.arriving')}</Pill>}
            {stay.occupancy === 'vacant' && !stay.arriving && <span className="text-[12px] text-zinc-400">{t('hk_v2.vacant')}</span>}
        </div>
    );
}

/** Three-way switch for the room's status; the current one is filled. */
function StatusSwitch({ room, t }) {
    return (
        <div role="group" aria-label={t('hk_v2.set_status').replace(':room', room.room_number)} className="grid grid-cols-3 rounded-lg border border-line bg-surface-muted p-0.5">
            {STATUSES.map((st) => {
                const isCurrent = room.housekeeping_status === st;
                return (
                    <button
                        key={st}
                        type="button"
                        aria-pressed={isCurrent}
                        onClick={() => !isCurrent && router.post(`/housekeeping/rooms/${room.id}/status`, { status: st }, { preserveScroll: true })}
                        className={`rounded-md py-2 sm:py-1.5 text-[12px] font-medium transition-colors ${
                            isCurrent ? 'bg-white text-zinc-950 shadow-sm ring-1 ring-line' : 'text-zinc-600 hover:text-zinc-900'
                        }`}
                    >
                        {t(`housekeeping.status_${st}`)}
                    </button>
                );
            })}
        </div>
    );
}

/** The housekeeper's own list for the day, made for a phone: big targets, one room per card. */
function MyTasks({ tasks, stayOf, t }) {
    const open = tasks.filter((task) => task.status === 'pending' || task.status === 'in_progress');
    const done = tasks.length - open.length;
    const post = (url, data = {}) => router.post(url, data, { preserveScroll: true });
    const pct = tasks.length ? Math.round((done / tasks.length) * 100) : 0;

    return (
        <section className="bg-white rounded-card border border-line" aria-label={t('housekeeping.my_tasks')}>
            <div className="px-4 sm:px-5 py-3 border-b border-line-soft flex flex-wrap items-center justify-between gap-3">
                <h2 className="text-sm font-semibold text-zinc-900">{t('housekeeping.my_tasks')}</h2>
                <div className="flex items-center gap-3 text-[13px] text-zinc-500">
                    <span className="tabular-nums">{t('housekeeping.my_tasks_progress').replace(':done', done).replace(':total', tasks.length)}</span>
                    <span aria-hidden="true" className="w-24 h-1.5 rounded-full bg-zinc-100 overflow-hidden">
                        <span className="block h-full rounded-full bg-emerald-500 motion-safe:transition-[width]" style={{ width: `${pct}%` }} />
                    </span>
                </div>
            </div>
            {tasks.length === 0 ? (
                <EmptyState icon={ClipboardList} title={t('housekeeping.no_my_tasks')} />
            ) : (
                <ul className="p-4 sm:p-5 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                    {tasks.map((task) => {
                        const isOpen = task.status === 'pending' || task.status === 'in_progress';
                        return (
                            <li key={task.id} className={`rounded-xl border p-4 space-y-3 ${isOpen ? 'border-line bg-white' : 'border-line-soft bg-surface-muted/60'}`}>
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <div className="text-xl font-semibold text-zinc-950 tabular-nums">{task.room_number}</div>
                                        <div className="text-[13px] text-zinc-500">{task.room_type}</div>
                                    </div>
                                    <div className="flex flex-col items-end gap-1">
                                        <TaskPill status={task.status} t={t} />
                                        <TaskTypePill type={task.task_type} t={t} />
                                    </div>
                                </div>
                                <StayTags stay={stayOf(task.room_id)} t={t} />
                                {(task.notes || task.confirmation_code) && (
                                    <p className="text-[13px] text-zinc-600">{task.notes || task.confirmation_code}</p>
                                )}
                                {isOpen && (
                                    <div className="grid grid-cols-2 gap-2">
                                        <button type="button" disabled={task.status !== 'pending'} onClick={() => post(`/housekeeping/tasks/${task.id}/start`)}
                                            className="inline-flex items-center justify-center gap-1.5 py-2.5 rounded-lg border border-line-strong bg-white text-sm font-medium text-zinc-800 hover:bg-surface-hover disabled:opacity-40">
                                            <Play aria-hidden="true" className="w-4 h-4" /> {t('housekeeping.start')}
                                        </button>
                                        <button type="button" onClick={() => post(`/housekeeping/rooms/${task.room_id}/status`, { status: 'clean' })}
                                            className="inline-flex items-center justify-center gap-1.5 py-2.5 rounded-lg bg-emerald-700 text-sm font-medium text-white hover:bg-emerald-800">
                                            <Sparkles aria-hidden="true" className="w-4 h-4" /> {t('housekeeping.finish')}
                                        </button>
                                    </div>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}

/** The desk picks rooms on the board and hands them to a housekeeper, or takes them back. */
function AssignBar({ selected, staff, onClear, t }) {
    const [userId, setUserId] = useState('');
    const [processing, setProcessing] = useState(false);
    const send = (assignee) => {
        setProcessing(true);
        router.post('/housekeeping/assign', { room_ids: selected, user_id: assignee || null }, {
            preserveScroll: true,
            onSuccess: () => onClear(),
            onFinish: () => setProcessing(false),
        });
    };

    return (
        <div className="sticky bottom-3 z-10 flex flex-wrap items-center gap-2 rounded-xl border border-zinc-900 bg-white px-3 py-2.5 shadow-lg text-[13px]">
            <span className="font-medium text-zinc-900 tabular-nums">{t('housekeeping.selected').replace(':count', selected.length)}</span>
            <select value={userId} onChange={(e) => setUserId(e.target.value)} aria-label={t('housekeeping.assign_to')}
                className="rounded-lg border border-line-strong bg-white px-3 py-1.5 text-[13px]">
                <option value="">{t('housekeeping.assign_to')}</option>
                {staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
            <button type="button" disabled={!userId || processing} onClick={() => send(userId)}
                className="px-3 py-1.5 rounded-lg bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                {t('housekeeping.assign')}
            </button>
            <button type="button" disabled={processing} onClick={() => send(null)}
                className="px-3 py-1.5 rounded-lg border border-line-strong bg-white text-zinc-700 font-medium hover:bg-surface-hover disabled:opacity-50">
                {t('housekeeping.unassign')}
            </button>
            <button type="button" onClick={onClear} className="ml-auto inline-flex items-center gap-1 rounded-lg px-2 py-1.5 text-zinc-500 hover:bg-surface-hover hover:text-zinc-900">
                <X aria-hidden="true" className="w-3.5 h-3.5" /> {t('housekeeping.clear_selection')}
            </button>
        </div>
    );
}

function RoomCard({ room, canAssign, selected, onToggle, t }) {
    const stay = room.stay ?? NO_STAY;
    const priority = room.housekeeping_status === 'dirty' && stay.arriving;

    return (
        <li className={`relative bg-white rounded-xl border p-4 flex flex-col gap-3 transition-shadow ${
            selected ? 'border-zinc-900 ring-1 ring-zinc-900' : 'border-line hover:shadow-sm'
        } ${room.is_active ? '' : 'opacity-60'}`}>
            <div className="flex items-start justify-between gap-2">
                <label className={`flex items-start gap-2.5 min-w-0 ${canAssign ? 'cursor-pointer' : ''}`}>
                    {canAssign && (
                        <input type="checkbox" className="mt-1.5 w-4 h-4 rounded border-line-strong accent-zinc-900" checked={selected} onChange={onToggle}
                            aria-label={t('housekeeping.select_room').replace(':room', room.room_number)} />
                    )}
                    <span className="min-w-0">
                        <span className="block text-lg font-semibold leading-6 text-zinc-950 tabular-nums">{room.room_number}</span>
                        <span className="block text-[13px] leading-5 text-zinc-500">{room.room_type}</span>
                    </span>
                </label>
                <span className="flex flex-col items-end gap-1 shrink-0">
                    <StatusPill status={room.housekeeping_status} t={t} />
                    {priority && <Pill tone="danger">{t('hk_v2.priority')}</Pill>}
                    {room.out_of_service && (
                        <Pill tone="danger" icon={Wrench} title={t('housekeeping.out_of_service_hint')}>{t('housekeeping.out_of_service')}</Pill>
                    )}
                </span>
            </div>

            <StayTags stay={stay} t={t} />

            <div className="flex flex-wrap items-center gap-1.5 text-[13px] text-zinc-600 min-h-[1.75rem]">
                {room.task ? (
                    <>
                        <TaskTypePill type={room.task.task_type} t={t} />
                        <TaskPill status={room.task.status} t={t} />
                        {room.task.assigned_to_name ? (
                            <span className="inline-flex items-center gap-1.5 min-w-0">
                                <Avatar name={room.task.assigned_to_name} size="sm" />
                                <span className="truncate">{room.task.assigned_to_name}</span>
                            </span>
                        ) : (
                            <span className="text-amber-800">{t('housekeeping.not_assigned')}</span>
                        )}
                    </>
                ) : (
                    <span className="text-zinc-400">{t('housekeeping.no_task')}</span>
                )}
            </div>

            <StatusSwitch room={room} t={t} />
        </li>
    );
}

export default function HousekeepingIndex({ business_date: businessDate, can_assign: canAssign = false, staff = [], my_tasks: myTasks = [], rooms, tasks }) {
    const { t, locale } = useI18n();
    const [filter, setFilter] = useState('all');
    const [sort, setSort] = useState('room');
    const [selected, setSelected] = useState([]);

    const stayById = useMemo(() => new Map(rooms.map((r) => [r.id, r.stay ?? NO_STAY])), [rooms]);

    const counts = useMemo(() => {
        const c = { all: rooms.length, dirty: 0, clean: 0, inspected: 0, unassigned: 0, arriving: 0, departing: 0, occupied: 0 };
        rooms.forEach((r) => {
            const stay = r.stay ?? NO_STAY;
            if (c[r.housekeeping_status] !== undefined) c[r.housekeeping_status] += 1;
            if (r.housekeeping_status === 'dirty' && !r.task?.assigned_to_name) c.unassigned += 1;
            if (stay.arriving) c.arriving += 1;
            if (stay.occupancy === 'departing') c.departing += 1;
            if (stay.occupancy === 'occupied') c.occupied += 1;
        });
        return c;
    }, [rooms]);

    const visibleRooms = useMemo(() => {
        const list = rooms.filter((r) => {
            if (filter === 'all') return true;
            if (filter === 'unassigned') return r.housekeeping_status === 'dirty' && !r.task?.assigned_to_name;
            if (filter === 'arriving') return (r.stay ?? NO_STAY).arriving;
            return r.housekeeping_status === filter;
        });
        // The server sends rooms by number; priority keeps that order inside each rank.
        return sort === 'priority' ? [...list].sort((a, b) => rank(a) - rank(b)) : list;
    }, [rooms, filter, sort]);

    const toggle = (id) => setSelected((cur) => (cur.includes(id) ? cur.filter((x) => x !== id) : [...cur, id]));
    const filters = [
        ['all', t('housekeeping.all_rooms')],
        ['dirty', t('housekeeping.status_dirty')],
        ['clean', t('housekeeping.status_clean')],
        ['inspected', t('housekeeping.status_inspected')],
        ['arriving', t('hk_v2.filter_arriving')],
    ];
    if (canAssign) filters.push(['unassigned', t('housekeeping.unassigned_dirty')]);

    const segments = [
        { key: 'inspected', label: t('housekeeping.status_inspected'), value: counts.inspected, className: 'bg-emerald-500' },
        { key: 'clean', label: t('housekeeping.status_clean'), value: counts.clean, className: 'bg-sky-400' },
        { key: 'dirty', label: t('housekeeping.status_dirty'), value: counts.dirty, className: 'bg-amber-400' },
    ];
    const todayStats = [
        { key: 'departing', icon: LogOut, label: t('hk_v2.stat_departing'), value: counts.departing },
        { key: 'arriving', icon: LogIn, label: t('hk_v2.stat_arriving'), value: counts.arriving },
        { key: 'occupied', icon: BedDouble, label: t('hk_v2.stat_occupied'), value: counts.occupied },
    ];

    return (
        <AppLayout title={t('housekeeping.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="text-[13px] text-zinc-500">
                        {t('hk_v2.intro').replace(':date', formatDate(businessDate, locale, { weekday: 'long', day: 'numeric', month: 'long' }))}
                    </p>
                    <div className="flex flex-wrap items-center gap-2">
                        {canAssign && (
                            <button type="button" onClick={() => router.post('/housekeeping/plan', {}, { preserveScroll: true })}
                                className="inline-flex items-center gap-1.5 rounded-lg border border-line-strong bg-white px-3.5 py-2 text-[13px] font-medium text-zinc-800 hover:bg-surface-hover">
                                <ListChecks aria-hidden="true" className="w-4 h-4" /> {t('housekeeping.build_list')}
                            </button>
                        )}
                        <Link href="/housekeeping/report"
                            className="inline-flex items-center gap-1.5 rounded-lg bg-zinc-900 px-3.5 py-2 text-[13px] font-medium text-white hover:bg-zinc-800">
                            <FileText aria-hidden="true" className="w-4 h-4" /> {t('housekeeping.daily_report')}
                        </Link>
                    </div>
                </div>

                {(myTasks.length > 0 || !canAssign) && <MyTasks tasks={myTasks} stayOf={(id) => stayById.get(id) ?? NO_STAY} t={t} />}

                <div className="grid grid-cols-1 lg:grid-cols-3 gap-5">
                    <section className="lg:col-span-2 bg-white rounded-card border border-line p-4 sm:p-5" aria-label={t('hk_v2.summary_label')}>
                        <div className="flex items-baseline justify-between gap-2 mb-3">
                            <h2 className="text-sm font-semibold text-zinc-900">{t('hk_v2.summary_label')}</h2>
                            <span className="text-[12px] text-zinc-500 tabular-nums">{t('hk_v2.rooms_total').replace(':count', counts.all)}</span>
                        </div>
                        <SegmentBar segments={segments} label={t('hk_v2.summary_label')} />
                    </section>
                    <section className="bg-white rounded-card border border-line p-4 sm:p-5" aria-label={t('hk_v2.today_label')}>
                        <h2 className="text-sm font-semibold text-zinc-900 mb-3">{t('hk_v2.today_label')}</h2>
                        <ul className="space-y-2">
                            {todayStats.map(({ key, icon: Icon, label, value }) => (
                                <li key={key} className="flex items-center gap-2.5 text-[13px] text-zinc-600">
                                    <span className="w-7 h-7 rounded-lg bg-surface-muted text-zinc-500 flex items-center justify-center">
                                        <Icon aria-hidden="true" className="w-4 h-4" />
                                    </span>
                                    <span>{label}</span>
                                    <span className="ml-auto font-semibold text-zinc-950 tabular-nums">{value}</span>
                                </li>
                            ))}
                        </ul>
                    </section>
                </div>

                <section className="bg-white rounded-card border border-line" aria-label={t('housekeeping.board')}>
                    <div className="px-4 sm:px-5 py-3 border-b border-line-soft space-y-2">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div role="tablist" aria-label={t('housekeeping.board')} className="-mx-1 flex gap-1 overflow-x-auto px-1">
                                {filters.map(([key, label]) => {
                                    const active = filter === key;
                                    return (
                                        <button key={key} type="button" role="tab" aria-selected={active} onClick={() => setFilter(key)}
                                            className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-lg px-3 py-1.5 text-[13px] font-medium transition-colors ${
                                                active ? 'bg-zinc-900 text-white' : 'text-zinc-600 hover:bg-surface-hover hover:text-zinc-900'
                                            }`}>
                                            {label}
                                            <span className={`tabular-nums text-[12px] ${active ? 'text-zinc-300' : 'text-zinc-400'}`}>{counts[key]}</span>
                                        </button>
                                    );
                                })}
                            </div>
                            <label className="flex items-center gap-2 text-[13px] text-zinc-500">
                                {t('hk_v2.sort_label')}
                                <select value={sort} onChange={(e) => setSort(e.target.value)}
                                    className="rounded-lg border border-line-strong bg-white px-3 py-1.5 text-[13px] text-zinc-900 focus:outline-none focus:border-zinc-900">
                                    <option value="room">{t('hk_v2.sort_room')}</option>
                                    <option value="priority">{t('hk_v2.sort_priority')}</option>
                                </select>
                            </label>
                        </div>
                        {canAssign && <p className="text-[12px] text-zinc-500">{t('housekeeping.assign_hint')}</p>}
                        {canAssign && staff.length === 0 && <p className="text-[12px] text-amber-700">{t('housekeeping.no_staff')}</p>}
                    </div>

                    {visibleRooms.length === 0 ? (
                        <EmptyState icon={BedDouble} title={rooms.length === 0 ? t('hk_v2.no_rooms') : t('hk_v2.empty_filter')} />
                    ) : (
                        <ul className="p-4 sm:p-5 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-3.5">
                            {visibleRooms.map((r) => (
                                <RoomCard key={r.id} room={r} canAssign={canAssign} selected={selected.includes(r.id)} onToggle={() => toggle(r.id)} t={t} />
                            ))}
                        </ul>
                    )}

                    {canAssign && selected.length > 0 && (
                        <div className="px-4 sm:px-5 pb-4">
                            <AssignBar selected={selected} staff={staff} onClear={() => setSelected([])} t={t} />
                        </div>
                    )}
                </section>

                <section className="bg-white rounded-card border border-line" aria-label={t('housekeeping.tasks')}>
                    <div className="px-4 sm:px-5 py-3 border-b border-line-soft flex items-center justify-between">
                        <h2 className="text-sm font-semibold text-zinc-900">{t('hk_v2.recent_tasks')}</h2>
                        <span className="text-[12px] text-zinc-400 tabular-nums">{tasks.length}</span>
                    </div>
                    {tasks.length === 0 ? (
                        <EmptyState icon={ClipboardList} title={t('housekeeping.no_tasks')} />
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-[13px] text-left">
                                <thead>
                                    <tr className="border-b border-line-soft text-[12px] text-zinc-500">
                                        <th scope="col" className="px-4 sm:px-5 py-2.5 font-medium">{t('housekeeping.room')}</th>
                                        <th scope="col" className="px-3 py-2.5 font-medium">{t('housekeeping.business_date')}</th>
                                        <th scope="col" className="px-3 py-2.5 font-medium">{t('housekeeping.col_status')}</th>
                                        <th scope="col" className="px-3 py-2.5 font-medium">{t('housekeeping.col_assignee')}</th>
                                        <th scope="col" className="px-4 sm:px-5 py-2.5 font-medium">{t('housekeeping.col_notes')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-line-soft">
                                    {tasks.map((task) => (
                                        <tr key={task.id} className="hover:bg-surface-muted/60">
                                            <td className="px-4 sm:px-5 py-2.5 font-semibold text-zinc-950 tabular-nums">{task.room_number}</td>
                                            <td className="px-3 py-2.5 text-zinc-600 whitespace-nowrap tabular-nums">{formatDate(task.business_date, locale, { day: 'numeric', month: 'short' })}</td>
                                            <td className="px-3 py-2.5"><TaskPill status={task.status} t={t} /></td>
                                            <td className="px-3 py-2.5">
                                                {task.assigned_to_name ? (
                                                    <span className="inline-flex items-center gap-2 text-zinc-800">
                                                        <Avatar name={task.assigned_to_name} size="sm" /> {task.assigned_to_name}
                                                    </span>
                                                ) : <span className="text-zinc-400">-</span>}
                                            </td>
                                            <td className="px-4 sm:px-5 py-2.5 text-zinc-600">{task.notes || '-'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
