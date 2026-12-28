import React, { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';

const inputCls = 'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[12px] font-medium text-zinc-500 mb-1';

const PRIORITY_META = {
    urgent: 'bg-rose-50 text-rose-700 border-rose-200',
    high: 'bg-amber-50 text-amber-800 border-amber-200',
    medium: 'bg-sky-50 text-sky-800 border-sky-200',
    low: 'bg-zinc-100 text-zinc-700 border-zinc-200',
};

function Pill({ className, children }) {
    return <span className={`inline-flex px-2 py-0.5 rounded-md border text-[12px] font-medium ${className}`}>{children}</span>;
}

/** C6.2a: report a problem. Blocking the room (out of order) is offered to operations staff only. */
function ReportForm({ rooms, staff, priorities, canBlockRooms, businessDate, t }) {
    const form = useForm({
        room_id: rooms[0]?.id ?? '', title: '', description: '', priority: 'medium', assigned_to: '',
        blocks_room: false, out_of_service: false, ooo_start_date: businessDate, ooo_end_date: '',
    });
    const errors = form.errors;
    const submit = (e) => {
        e.preventDefault();
        form.transform((d) => ({ ...d, assigned_to: d.assigned_to || null, ...(d.blocks_room ? {} : { ooo_start_date: null, ooo_end_date: null }) }));
        form.post('/maintenance', { preserveScroll: true, onSuccess: () => form.reset('title', 'description', 'assigned_to', 'blocks_room', 'out_of_service', 'ooo_end_date') });
    };
    const err = (k) => errors[k] && <p className="mt-1 text-[12px] text-rose-600" role="alert">{errors[k]}</p>;

    return (
        <form onSubmit={submit} className="bg-white rounded-lg border border-line p-4 space-y-3 text-xs">
            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-800">{t('maintenance.report')}</h2>
            <div className="grid grid-cols-2 gap-2">
                <div>
                    <label htmlFor="mt-room" className={labelCls}>{t('maintenance.room')}</label>
                    <select id="mt-room" value={form.data.room_id} onChange={(e) => form.setData('room_id', e.target.value)} className={inputCls} required>
                        {rooms.map((r) => <option key={r.id} value={r.id}>{r.room_number}</option>)}
                    </select>
                    {err('room_id')}
                </div>
                <div>
                    <label htmlFor="mt-priority" className={labelCls}>{t('maintenance.priority')}</label>
                    <select id="mt-priority" value={form.data.priority} onChange={(e) => form.setData('priority', e.target.value)} className={inputCls}>
                        {priorities.map((p) => <option key={p} value={p}>{t(`maintenance.priority_${p}`)}</option>)}
                    </select>
                </div>
            </div>
            <div>
                <label htmlFor="mt-title" className={labelCls}>{t('maintenance.title_label')}</label>
                <input id="mt-title" value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} maxLength={255} required
                    placeholder={t('maintenance.title_ph')} className={inputCls} />
                {err('title')}
            </div>
            <div>
                <label htmlFor="mt-desc" className={labelCls}>{t('maintenance.description')}</label>
                <textarea id="mt-desc" rows={2} value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} maxLength={2000} className={inputCls} />
            </div>
            <div>
                <label htmlFor="mt-assign" className={labelCls}>{t('maintenance.assigned_to')}</label>
                <select id="mt-assign" value={form.data.assigned_to} onChange={(e) => form.setData('assigned_to', e.target.value)} className={inputCls}>
                    <option value="">{t('maintenance.unassigned')}</option>
                    {staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                </select>
                {err('assigned_to')}
            </div>
            <div className="rounded-md border border-line-soft p-2.5 space-y-1">
                <label className="flex items-center gap-2 text-zinc-800">
                    <input type="checkbox" checked={form.data.out_of_service}
                        onChange={(e) => form.setData((d) => ({ ...d, out_of_service: e.target.checked, blocks_room: e.target.checked ? false : d.blocks_room }))} />
                    {t('maintenance.out_of_service')}
                </label>
                <p className="text-[12px] text-zinc-500">{t('maintenance.out_of_service_hint')}</p>
                {err('out_of_service')}
            </div>
            {canBlockRooms && (
                <div className="rounded-md border border-line-soft p-2.5 space-y-2">
                    <label className="flex items-center gap-2 text-zinc-800">
                        <input type="checkbox" checked={form.data.blocks_room}
                            onChange={(e) => form.setData((d) => ({ ...d, blocks_room: e.target.checked, out_of_service: e.target.checked ? false : d.out_of_service }))} />
                        {t('maintenance.blocks_room')}
                    </label>
                    {form.data.blocks_room && (
                        <div className="grid grid-cols-2 gap-2">
                            <div>
                                <label htmlFor="mt-from" className={labelCls}>{t('maintenance.ooo_from')}</label>
                                <input id="mt-from" type="date" value={form.data.ooo_start_date} onChange={(e) => form.setData('ooo_start_date', e.target.value)} className={`${inputCls} font-mono`} />
                                {err('ooo_start_date')}
                            </div>
                            <div>
                                <label htmlFor="mt-to" className={labelCls}>{t('maintenance.ooo_until')}</label>
                                <input id="mt-to" type="date" value={form.data.ooo_end_date} onChange={(e) => form.setData('ooo_end_date', e.target.value)} className={`${inputCls} font-mono`} />
                                {err('ooo_end_date')}
                            </div>
                        </div>
                    )}
                    <p className="text-[12px] text-zinc-500">{t('maintenance.blocks_room_hint')}</p>
                </div>
            )}
            {errors.maintenance && <p className="text-[12px] text-rose-600" role="alert">{errors.maintenance}</p>}
            <button type="submit" disabled={form.processing} className="w-full py-2 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                {t('maintenance.submit')}
            </button>
        </form>
    );
}

/** One open ticket: triage inline (priority, assignee, in progress) and resolve with a note. */
function TicketCard({ ticket, staff, priorities, canBlockRooms, t }) {
    const [resolving, setResolving] = useState(false);
    const resolveForm = useForm({ resolution_note: '' });
    const isOpen = ticket.status === 'open' || ticket.status === 'in_progress';
    const triage = (field, value) => router.post(`/maintenance/${ticket.id}`, { [field]: value === '' ? null : value }, { preserveScroll: true });
    const canResolve = isOpen && (!ticket.blocks_room || canBlockRooms);

    return (
        <li className="bg-white rounded-lg border border-line p-4 space-y-3 text-xs">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <div className="flex flex-wrap items-center gap-1.5">
                        <span className="font-mono text-sm font-semibold text-zinc-900">{ticket.room_number}</span>
                        <Pill className={PRIORITY_META[ticket.priority] || PRIORITY_META.medium}>{t(`maintenance.priority_${ticket.priority}`)}</Pill>
                        <Pill className="bg-white text-zinc-700 border-line-strong">{t(`maintenance.status_${ticket.status}`)}</Pill>
                        {ticket.blocks_room && (
                            <Pill className="bg-rose-50 text-rose-700 border-rose-200">OOO {ticket.ooo_start_date} → {ticket.ooo_end_date}</Pill>
                        )}
                        {ticket.out_of_service && <Pill className="bg-orange-50 text-orange-800 border-orange-200">OOS</Pill>}
                    </div>
                    <div className="mt-1 text-sm font-medium text-zinc-900">{ticket.title}</div>
                    {ticket.description && <p className="mt-0.5 text-zinc-600 whitespace-pre-line">{ticket.description}</p>}
                    <p className="mt-1 text-[12px] text-zinc-500">
                        {t('maintenance.reported_by').replace(':name', ticket.reported_by_name || '-').replace(':at', ticket.created_at || '')}
                    </p>
                </div>
            </div>

            {isOpen ? (
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                    <select aria-label={t('maintenance.priority')} value={ticket.priority} onChange={(e) => triage('priority', e.target.value)} className={inputCls}>
                        {priorities.map((p) => <option key={p} value={p}>{t(`maintenance.priority_${p}`)}</option>)}
                    </select>
                    <select aria-label={t('maintenance.assigned_to')} value={ticket.assigned_to ?? ''} onChange={(e) => triage('assigned_to', e.target.value)} className={inputCls}>
                        <option value="">{t('maintenance.unassigned')}</option>
                        {staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                    </select>
                    <select aria-label={t('maintenance.status')} value={ticket.status} onChange={(e) => triage('status', e.target.value)} className={inputCls}>
                        <option value="open">{t('maintenance.status_open')}</option>
                        <option value="in_progress">{t('maintenance.status_in_progress')}</option>
                    </select>
                </div>
            ) : (
                <div className="rounded-md bg-surface-muted border border-line-soft px-3 py-2">
                    <div className="text-[12px] text-zinc-500">
                        {t('maintenance.resolved_by').replace(':name', ticket.resolved_by_name || '-').replace(':at', ticket.resolved_at || '')}
                        {ticket.assigned_to_name && ` · ${t('maintenance.assigned_to')}: ${ticket.assigned_to_name}`}
                    </div>
                    {ticket.resolution_note && <p className="mt-0.5 text-zinc-800 whitespace-pre-line">{ticket.resolution_note}</p>}
                </div>
            )}

            {canResolve && !resolving && (
                <button type="button" onClick={() => setResolving(true)}
                    className="w-full sm:w-auto px-3 py-2 sm:py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800">
                    {t('maintenance.resolve')}
                </button>
            )}
            {isOpen && ticket.blocks_room && !canBlockRooms && (
                <p className="text-[12px] text-zinc-500">{t('maintenance.ooo_release_hint')}</p>
            )}
            {resolving && (
                <form onSubmit={(e) => { e.preventDefault(); resolveForm.post(`/maintenance/${ticket.id}/resolve`, { preserveScroll: true, onSuccess: () => setResolving(false) }); }} className="space-y-2">
                    <textarea rows={2} required minLength={3} maxLength={1000} value={resolveForm.data.resolution_note}
                        onChange={(e) => resolveForm.setData('resolution_note', e.target.value)}
                        placeholder={t('maintenance.resolution_note_ph')} aria-label={t('maintenance.resolution_note')} className={inputCls} />
                    {(resolveForm.errors.resolution_note || resolveForm.errors.ticket) && (
                        <p className="text-[12px] text-rose-600" role="alert">{resolveForm.errors.resolution_note || resolveForm.errors.ticket}</p>
                    )}
                    <div className="flex gap-2">
                        <button type="submit" disabled={resolveForm.processing} className="px-3 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                            {ticket.blocks_room ? t('maintenance.resolve_release') : t('maintenance.resolve')}
                        </button>
                        <button type="button" onClick={() => setResolving(false)} className="px-3 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                            {t('common.cancel')}
                        </button>
                    </div>
                </form>
            )}
        </li>
    );
}

export default function MaintenanceIndex({ business_date: businessDate, filters, tickets, pagination, rooms, staff, priorities, can_block_rooms: canBlockRooms }) {
    const { t } = useI18n();
    const visit = (params) => router.get('/maintenance', params, { preserveState: true, preserveScroll: true });

    return (
        <AppLayout title={t('maintenance.page_title')}>
            <div className="grid grid-cols-1 xl:grid-cols-12 gap-5 items-start">
                <div className="xl:col-span-4">
                    <ReportForm rooms={rooms} staff={staff} priorities={priorities} canBlockRooms={canBlockRooms} businessDate={businessDate} t={t} />
                </div>
                <div className="xl:col-span-8 space-y-3">
                    <div className="flex flex-wrap items-center gap-1.5">
                        {['open', 'resolved', 'all'].map((key) => (
                            <button key={key} type="button" onClick={() => visit({ status: key })}
                                className={`px-3 py-1.5 rounded-md text-xs font-medium ${filters.status === key ? 'bg-zinc-900 text-white' : 'bg-white border border-line text-zinc-600 hover:bg-zinc-50'}`}>
                                {t(`maintenance.filter_${key}`)}
                            </button>
                        ))}
                        <span className="ml-auto text-[12px] text-zinc-500">{t('maintenance.count').replace(':total', pagination.total)}</span>
                    </div>
                    {tickets.length === 0 ? (
                        <p className="rounded-lg border border-dashed border-line-strong bg-white px-4 py-8 text-center text-xs text-zinc-500">{t('maintenance.empty')}</p>
                    ) : (
                        <ul className="space-y-3">
                            {tickets.map((ticket) => (
                                <TicketCard key={ticket.id} ticket={ticket} staff={staff} priorities={priorities} canBlockRooms={canBlockRooms} t={t} />
                            ))}
                        </ul>
                    )}
                    {pagination.last_page > 1 && (
                        <div className="flex items-center justify-between text-[12px] text-zinc-500">
                            <span>{t('maintenance.page_of').replace(':page', pagination.current_page).replace(':pages', pagination.last_page)}</span>
                            <span className="inline-flex gap-1.5">
                                <button type="button" disabled={pagination.current_page <= 1} onClick={() => visit({ status: filters.status, page: pagination.current_page - 1 })}
                                    className="px-2.5 py-1 rounded-md border border-line-strong text-zinc-700 hover:bg-zinc-50 disabled:opacity-40">{t('reservations.prev_page')}</button>
                                <button type="button" disabled={pagination.current_page >= pagination.last_page} onClick={() => visit({ status: filters.status, page: pagination.current_page + 1 })}
                                    className="px-2.5 py-1 rounded-md border border-line-strong text-zinc-700 hover:bg-zinc-50 disabled:opacity-40">{t('reservations.next_page')}</button>
                            </span>
                        </div>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
