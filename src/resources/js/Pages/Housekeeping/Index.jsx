import React, { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';

const STATUS_META = {
    inspected: { pill: 'bg-emerald-50 text-emerald-800 border-emerald-200', dot: 'bg-emerald-500' },
    clean: { pill: 'bg-sky-50 text-sky-800 border-sky-200', dot: 'bg-sky-500' },
    dirty: { pill: 'bg-amber-50 text-amber-800 border-amber-200', dot: 'bg-amber-500' },
};

const TASK_META = {
    pending: 'bg-amber-50 text-amber-800 border-amber-200',
    in_progress: 'bg-sky-50 text-sky-800 border-sky-200',
    clean: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    inspected: 'bg-emerald-50 text-emerald-800 border-emerald-200',
};

function StatusPill({ status, t }) {
    const meta = STATUS_META[status] || STATUS_META.clean;
    return (
        <span className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md border text-[11px] font-medium ${meta.pill}`}>
            <span className={`w-1.5 h-1.5 rounded-full ${meta.dot}`} />
            {t(`housekeeping.status_${status}`)}
        </span>
    );
}

export function TaskTypePill({ type, t }) {
    if (!type) return null;
    return (
        <span className="inline-flex px-2 py-0.5 rounded-md border border-[#E7E5E0] bg-[#FAFAF8] text-zinc-600 text-[11px] font-medium">
            {t(`housekeeping.type_${type}`)}
        </span>
    );
}

function TaskPill({ status, t }) {
    return (
        <span className={`inline-flex px-2 py-0.5 rounded-md border text-[11px] font-medium ${TASK_META[status] || TASK_META.pending}`}>
            {t(`housekeeping.task_${status}`)}
        </span>
    );
}

/** C6.1: the housekeeper's own list for the day, made for a phone: big targets, one room per card. */
function MyTasks({ tasks, t }) {
    const open = tasks.filter((task) => task.status === 'pending' || task.status === 'in_progress');
    const done = tasks.length - open.length;
    const post = (url, data = {}) => router.post(url, data, { preserveScroll: true });

    return (
        <section className="space-y-3">
            <div className="flex items-baseline justify-between gap-2">
                <h2 className="text-sm font-semibold text-zinc-900">{t('housekeeping.my_tasks')}</h2>
                <span className="text-[11px] text-zinc-500">
                    {t('housekeeping.my_tasks_progress').replace(':done', done).replace(':total', tasks.length)}
                </span>
            </div>
            {tasks.length === 0 ? (
                <p className="rounded-lg border border-dashed border-[#DCD9D0] bg-white px-4 py-6 text-center text-xs text-zinc-500">{t('housekeeping.no_my_tasks')}</p>
            ) : (
                <ul className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                    {tasks.map((task) => {
                        const isOpen = task.status === 'pending' || task.status === 'in_progress';
                        return (
                            <li key={task.id} className={`rounded-lg border bg-white p-4 space-y-3 ${isOpen ? 'border-[#E7E5E0]' : 'border-[#ECEAE4] opacity-70'}`}>
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <div className="text-lg font-semibold font-mono text-zinc-900">{task.room_number}</div>
                                        <div className="text-xs text-zinc-500">{task.room_type}</div>
                                    </div>
                                    <div className="flex flex-col items-end gap-1">
                                        <TaskTypePill type={task.task_type} t={t} />
                                        <TaskPill status={task.status} t={t} />
                                        {task.housekeeping_status && <StatusPill status={task.housekeeping_status} t={t} />}
                                    </div>
                                </div>
                                {(task.notes || task.confirmation_code) && (
                                    <p className="text-xs text-zinc-600">{task.notes || task.confirmation_code}</p>
                                )}
                                {isOpen && (
                                    <div className="grid grid-cols-2 gap-2">
                                        <button type="button" disabled={task.status !== 'pending'} onClick={() => post(`/housekeeping/tasks/${task.id}/start`)}
                                            className="py-2.5 rounded-md border border-[#DCD9D0] bg-white text-sm font-medium text-zinc-800 hover:bg-zinc-50 disabled:opacity-40">
                                            {t('housekeeping.start')}
                                        </button>
                                        <button type="button" onClick={() => post(`/housekeeping/rooms/${task.room_id}/status`, { status: 'clean' })}
                                            className="py-2.5 rounded-md bg-zinc-900 text-sm font-medium text-white hover:bg-zinc-800">
                                            {t('housekeeping.finish')}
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

/** C6.1: the desk picks rooms on the board and hands them to a housekeeper, or takes them back. */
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
        <div className="sticky bottom-3 z-10 flex flex-wrap items-center gap-2 rounded-lg border border-zinc-900 bg-white px-3 py-2.5 shadow-lg text-xs">
            <span className="font-medium text-zinc-900">{t('housekeeping.selected').replace(':count', selected.length)}</span>
            <select value={userId} onChange={(e) => setUserId(e.target.value)} aria-label={t('housekeeping.assign_to')}
                className="rounded-md border border-[#DCD9D0] bg-white px-2 py-1.5 text-xs">
                <option value="">{t('housekeeping.assign_to')}</option>
                {staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
            <button type="button" disabled={!userId || processing} onClick={() => send(userId)}
                className="px-3 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                {t('housekeeping.assign')}
            </button>
            <button type="button" disabled={processing} onClick={() => send(null)}
                className="px-3 py-1.5 rounded-md border border-[#DCD9D0] bg-white text-zinc-700 font-medium hover:bg-zinc-50 disabled:opacity-50">
                {t('housekeeping.unassign')}
            </button>
            <button type="button" onClick={onClear} className="ml-auto text-[11px] text-zinc-500 underline hover:text-zinc-900">{t('housekeeping.clear_selection')}</button>
        </div>
    );
}

export default function HousekeepingIndex({ business_date: businessDate, can_assign: canAssign = false, staff = [], my_tasks: myTasks = [], rooms, tasks }) {
    const { t } = useI18n();
    const [filter, setFilter] = useState('all');
    const [selected, setSelected] = useState([]);

    const counts = useMemo(() => {
        const c = { all: rooms.length, dirty: 0, clean: 0, inspected: 0, unassigned: 0 };
        rooms.forEach((r) => {
            if (c[r.housekeeping_status] !== undefined) c[r.housekeeping_status] += 1;
            if (r.housekeeping_status === 'dirty' && !r.task?.assigned_to_name) c.unassigned += 1;
        });
        return c;
    }, [rooms]);

    const visibleRooms = useMemo(() => rooms.filter((r) => {
        if (filter === 'all') return true;
        if (filter === 'unassigned') return r.housekeeping_status === 'dirty' && !r.task?.assigned_to_name;
        return r.housekeeping_status === filter;
    }), [rooms, filter]);

    const toggle = (id) => setSelected((cur) => (cur.includes(id) ? cur.filter((x) => x !== id) : [...cur, id]));
    const filters = [['all', t('housekeeping.all_rooms')], ['dirty', t('housekeeping.status_dirty')], ['clean', t('housekeeping.status_clean')], ['inspected', t('housekeeping.status_inspected')]];
    if (canAssign) filters.push(['unassigned', t('housekeeping.unassigned_dirty')]);

    return (
        <AppLayout title={t('housekeeping.title')}>
            <div className="space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="text-[11px] text-zinc-500">{t('housekeeping.business_date')}: <span className="font-mono">{businessDate}</span></p>
                    <div className="flex flex-wrap items-center gap-2">
                        {canAssign && (
                            <button type="button" onClick={() => router.post('/housekeeping/plan', {}, { preserveScroll: true })}
                                className="px-3 py-1.5 rounded-md border border-[#DCD9D0] bg-white hover:bg-zinc-50 text-xs font-medium text-zinc-700">
                                {t('housekeeping.build_list')}
                            </button>
                        )}
                        <Link href="/housekeeping/report" className="px-3 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800">
                            {t('housekeeping.daily_report')}
                        </Link>
                    </div>
                </div>

                {(myTasks.length > 0 || !canAssign) && <MyTasks tasks={myTasks} t={t} />}

                <section className="space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2 className="text-sm font-semibold text-zinc-900">{t('housekeeping.board')}</h2>
                        <div className="flex flex-wrap items-center gap-1.5">
                            {filters.map(([key, label]) => (
                                <button key={key} type="button" onClick={() => setFilter(key)}
                                    className={`px-3 py-1.5 rounded-md text-xs font-medium transition-colors ${filter === key ? 'bg-zinc-900 text-white' : 'bg-white border border-[#E7E5E0] text-zinc-600 hover:bg-zinc-50'}`}>
                                    {label}{' '}
                                    <span className={`ml-1 font-mono text-[11px] tabular-nums ${filter === key ? 'text-zinc-300' : 'text-zinc-400'}`}>{counts[key]}</span>
                                </button>
                            ))}
                        </div>
                    </div>
                    {canAssign && <p className="text-[11px] text-zinc-500">{t('housekeeping.assign_hint')}</p>}

                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-3.5">
                        {visibleRooms.map((r) => {
                            const isSelected = selected.includes(r.id);
                            return (
                                <div key={r.id} className={`bg-white rounded-lg border p-4 flex flex-col justify-between gap-3 ${isSelected ? 'border-zinc-900 ring-1 ring-zinc-900' : 'border-[#E7E5E0]'} ${r.is_active ? '' : 'opacity-60'}`}>
                                    <div className="flex items-start justify-between gap-2">
                                        <label className="flex items-start gap-2">
                                            {canAssign && (
                                                <input type="checkbox" className="mt-1" checked={isSelected} onChange={() => toggle(r.id)}
                                                    aria-label={t('housekeeping.select_room').replace(':room', r.room_number)} />
                                            )}
                                            <span>
                                                <span className="block text-sm font-semibold font-mono text-zinc-900">{t('housekeeping.room')} {r.room_number}</span>
                                                <span className="block text-xs text-zinc-500 mt-0.5">{r.room_type}</span>
                                            </span>
                                        </label>
                                        <span className="flex flex-col items-end gap-1">
                                            <StatusPill status={r.housekeeping_status} t={t} />
                                            {r.out_of_service && (
                                                <span className="inline-flex px-2 py-0.5 rounded-md border border-orange-200 bg-orange-50 text-orange-800 text-[11px] font-medium" title={t('housekeeping.out_of_service_hint')}>
                                                    {t('housekeeping.out_of_service')}
                                                </span>
                                            )}
                                        </span>
                                    </div>

                                    <div className="flex flex-wrap items-center gap-1.5 text-[11px] text-zinc-600">
                                        {r.task ? (
                                            <>
                                                <TaskTypePill type={r.task.task_type} t={t} />
                                                <TaskPill status={r.task.status} t={t} />
                                                <span>{r.task.assigned_to_name || t('housekeeping.not_assigned')}</span>
                                            </>
                                        ) : (
                                            <span className="text-zinc-400">{t('housekeeping.no_task')}</span>
                                        )}
                                    </div>

                                    <div className="grid grid-cols-3 gap-1.5">
                                        {['dirty', 'clean', 'inspected'].map((st) => {
                                            const isCurrent = r.housekeeping_status === st;
                                            return (
                                                <button key={st} type="button"
                                                    onClick={() => router.post(`/housekeeping/rooms/${r.id}/status`, { status: st }, { preserveScroll: true })}
                                                    className={`py-2 sm:py-1.5 rounded-md text-[11px] font-medium transition-colors border ${isCurrent ? 'bg-zinc-900 text-white border-zinc-900' : 'bg-[#FAFAF8] text-zinc-700 border-[#E7E5E0] hover:bg-zinc-100'}`}>
                                                    {t(`housekeeping.status_${st}`)}
                                                </button>
                                            );
                                        })}
                                    </div>
                                </div>
                            );
                        })}
                    </div>

                    {canAssign && selected.length > 0 && <AssignBar selected={selected} staff={staff} onClear={() => setSelected([])} t={t} />}
                    {canAssign && staff.length === 0 && <p className="text-[11px] text-amber-700">{t('housekeeping.no_staff')}</p>}
                </section>

                <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-hidden">
                    <div className="px-4 py-3 border-b border-[#ECEAE4] flex items-center justify-between">
                        <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('housekeeping.tasks')}</h2>
                        <span className="font-mono text-[11px] text-zinc-400 tabular-nums">{tasks.length}</span>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-xs text-left">
                            <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                <tr>
                                    <th className="px-4 py-2.5">{t('housekeeping.room')}</th>
                                    <th className="px-4 py-2.5">{t('housekeeping.business_date')}</th>
                                    <th className="px-4 py-2.5">{t('housekeeping.col_status')}</th>
                                    <th className="px-4 py-2.5">{t('housekeeping.col_assignee')}</th>
                                    <th className="px-4 py-2.5">{t('housekeeping.col_notes')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[#F1EFEA]">
                                {tasks.length === 0 ? (
                                    <tr><td colSpan="5" className="px-4 py-8 text-center text-zinc-400">{t('housekeeping.no_tasks')}</td></tr>
                                ) : tasks.map((task) => (
                                    <tr key={task.id} className="hover:bg-[#FAFAF8]">
                                        <td className="px-4 py-2.5 font-mono font-medium text-zinc-900">{task.room_number}</td>
                                        <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-600 tabular-nums">{task.business_date}</td>
                                        <td className="px-4 py-2.5"><TaskPill status={task.status} t={t} /></td>
                                        <td className="px-4 py-2.5 text-zinc-700">{task.assigned_to_name || '-'}</td>
                                        <td className="px-4 py-2.5 text-zinc-600">{task.notes || '-'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
