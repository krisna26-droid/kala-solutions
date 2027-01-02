import React, { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Ban, CircleCheck, ChevronLeft, ChevronRight, Construction, Siren, Wrench } from 'lucide-react';
import AppLayout from '../../Layouts/AppLayout';
import Avatar from '../../Components/ui/Avatar';
import EmptyState from '../../Components/ui/EmptyState';
import Pill from '../../Components/ui/Pill';
import { formatDate } from '../../lib/dates';
import { useI18n } from '../../i18n';

const inputCls = 'w-full rounded-lg border border-line-strong bg-white px-3 py-2 text-[13px] text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[12px] font-medium text-zinc-500 mb-1';
const PRIORITY_TONE = { urgent: 'danger', high: 'warning', medium: 'info', low: 'neutral' };
const STATUS_TONE = { open: 'neutral', in_progress: 'info', resolved: 'success', closed: 'neutral' };
const TABS = ['open', 'resolved', 'all'];

/** A choice between keeping the room on sale (OOS) and closing it (OOO), shown as two cards. */
function RoomImpact({ form, canBlockRooms, t, err }) {
    const choose = (kind) => form.setData((d) => ({ ...d, out_of_service: kind === 'oos' ? !d.out_of_service : false, blocks_room: kind === 'ooo' ? !d.blocks_room : false }));
    const card = (active) => `block rounded-xl border p-3 cursor-pointer transition-colors ${active ? 'border-zinc-900 bg-surface-muted' : 'border-line hover:bg-surface-hover'}`;

    return (
        <fieldset className="space-y-2">
            <legend className={labelCls}>{t('maint_v2.room_impact')}</legend>
            <label className={card(form.data.out_of_service)}>
                <span className="flex items-start gap-2.5">
                    <input type="checkbox" className="mt-0.5 w-4 h-4 accent-zinc-900" checked={form.data.out_of_service} onChange={() => choose('oos')} />
                    <span>
                        <span className="block text-[13px] font-medium text-zinc-900">{t('maintenance.out_of_service')}</span>
                        <span className="block mt-0.5 text-[12px] text-zinc-500">{t('maintenance.out_of_service_hint')}</span>
                    </span>
                </span>
                {err('out_of_service')}
            </label>
            {canBlockRooms && (
                <div className={card(form.data.blocks_room)}>
                    <label className="flex items-start gap-2.5 cursor-pointer">
                        <input type="checkbox" className="mt-0.5 w-4 h-4 accent-zinc-900" checked={form.data.blocks_room} onChange={() => choose('ooo')} />
                        <span>
                            <span className="block text-[13px] font-medium text-zinc-900">{t('maintenance.blocks_room')}</span>
                            <span className="block mt-0.5 text-[12px] text-zinc-500">{t('maintenance.blocks_room_hint')}</span>
                        </span>
                    </label>
                    {form.data.blocks_room && (
                        <div className="mt-3 grid grid-cols-2 gap-2">
                            <div>
                                <label htmlFor="mt-from" className={labelCls}>{t('maintenance.ooo_from')}</label>
                                <input id="mt-from" type="date" value={form.data.ooo_start_date} onChange={(e) => form.setData('ooo_start_date', e.target.value)} className={`${inputCls} tabular-nums`} />
                                {err('ooo_start_date')}
                            </div>
                            <div>
                                <label htmlFor="mt-to" className={labelCls}>{t('maintenance.ooo_until')}</label>
                                <input id="mt-to" type="date" value={form.data.ooo_end_date} onChange={(e) => form.setData('ooo_end_date', e.target.value)} className={`${inputCls} tabular-nums`} />
                                {err('ooo_end_date')}
                            </div>
                        </div>
                    )}
                </div>
            )}
        </fieldset>
    );
}

/** Report a problem. Closing the room (out of order) is offered to operations staff only. */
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
        <form onSubmit={submit} className="bg-white rounded-card border border-line p-4 sm:p-5 space-y-3.5 text-[13px]">
            <h2 className="flex items-center gap-2 text-sm font-semibold text-zinc-900">
                <Wrench aria-hidden="true" className="w-4 h-4 text-zinc-500" /> {t('maintenance.report')}
            </h2>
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
            <RoomImpact form={form} canBlockRooms={canBlockRooms} t={t} err={err} />
            {errors.maintenance && <p className="text-[12px] text-rose-600" role="alert">{errors.maintenance}</p>}
            <button type="submit" disabled={form.processing} className="w-full py-2.5 rounded-lg bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                {t('maintenance.submit')}
            </button>
        </form>
    );
}

/** One ticket: triage inline (priority, assignee, in progress) and resolve with a note. */
function TicketCard({ ticket, staff, priorities, canBlockRooms, t, locale }) {
    const [resolving, setResolving] = useState(false);
    const resolveForm = useForm({ resolution_note: '' });
    const isOpen = ticket.status === 'open' || ticket.status === 'in_progress';
    const triage = (field, value) => router.post(`/maintenance/${ticket.id}`, { [field]: value === '' ? null : value }, { preserveScroll: true });
    const canResolve = isOpen && (!ticket.blocks_room || canBlockRooms);
    const day = (iso) => formatDate(iso, locale, { day: 'numeric', month: 'short' });

    return (
        <li className={`bg-white rounded-xl border p-4 space-y-3 text-[13px] ${ticket.priority === 'urgent' && isOpen ? 'border-rose-200' : 'border-line'}`}>
            <div className="flex items-start gap-3">
                <span className="shrink-0 min-w-[3rem] rounded-lg bg-surface-muted px-2 py-1.5 text-center text-sm font-semibold text-zinc-950 tabular-nums">
                    {ticket.room_number}
                </span>
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <Pill tone={PRIORITY_TONE[ticket.priority] ?? 'info'} icon={ticket.priority === 'urgent' ? Siren : undefined}>{t(`maintenance.priority_${ticket.priority}`)}</Pill>
                        <Pill tone={STATUS_TONE[ticket.status] ?? 'neutral'}>{t(`maintenance.status_${ticket.status}`)}</Pill>
                        {ticket.blocks_room && (
                            <Pill tone="danger" icon={Ban}>
                                {t('maint_v2.ooo_range').replace(':from', day(ticket.ooo_start_date)).replace(':to', day(ticket.ooo_end_date))}
                            </Pill>
                        )}
                        {ticket.out_of_service && <Pill tone="warning" icon={Construction}>{t('maint_v2.oos')}</Pill>}
                    </div>
                    <div className="mt-1.5 text-sm font-semibold text-zinc-950">{ticket.title}</div>
                    {ticket.description && <p className="mt-0.5 text-zinc-600 whitespace-pre-line">{ticket.description}</p>}
                    <p className="mt-1 text-[12px] text-zinc-500">
                        {t('maintenance.reported_by').replace(':name', ticket.reported_by_name || '-').replace(':at', ticket.created_at || '')}
                    </p>
                </div>
            </div>

            {isOpen ? (
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                    <label className="block">
                        <span className={labelCls}>{t('maintenance.priority')}</span>
                        <select value={ticket.priority} onChange={(e) => triage('priority', e.target.value)} className={inputCls}>
                            {priorities.map((p) => <option key={p} value={p}>{t(`maintenance.priority_${p}`)}</option>)}
                        </select>
                    </label>
                    <label className="block">
                        <span className={labelCls}>{t('maintenance.assigned_to')}</span>
                        <select value={ticket.assigned_to ?? ''} onChange={(e) => triage('assigned_to', e.target.value)} className={inputCls}>
                            <option value="">{t('maintenance.unassigned')}</option>
                            {staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                        </select>
                    </label>
                    <label className="block">
                        <span className={labelCls}>{t('maintenance.status')}</span>
                        <select value={ticket.status} onChange={(e) => triage('status', e.target.value)} className={inputCls}>
                            <option value="open">{t('maintenance.status_open')}</option>
                            <option value="in_progress">{t('maintenance.status_in_progress')}</option>
                        </select>
                    </label>
                </div>
            ) : (
                <div className="rounded-lg bg-surface-muted px-3 py-2.5">
                    <div className="flex flex-wrap items-center gap-2 text-[12px] text-zinc-500">
                        <CircleCheck aria-hidden="true" className="w-4 h-4 text-emerald-600" />
                        {t('maintenance.resolved_by').replace(':name', ticket.resolved_by_name || '-').replace(':at', ticket.resolved_at || '')}
                        {ticket.assigned_to_name && (
                            <span className="inline-flex items-center gap-1.5">· <Avatar name={ticket.assigned_to_name} size="sm" /> {ticket.assigned_to_name}</span>
                        )}
                    </div>
                    {ticket.resolution_note && <p className="mt-1 text-zinc-800 whitespace-pre-line">{ticket.resolution_note}</p>}
                </div>
            )}

            {canResolve && !resolving && (
                <button type="button" onClick={() => setResolving(true)}
                    className="inline-flex w-full sm:w-auto items-center justify-center gap-1.5 px-3.5 py-2 rounded-lg bg-emerald-700 text-white font-medium hover:bg-emerald-800">
                    <CircleCheck aria-hidden="true" className="w-4 h-4" /> {t('maintenance.resolve')}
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
                        <button type="submit" disabled={resolveForm.processing} className="px-3.5 py-2 rounded-lg bg-emerald-700 text-white font-medium hover:bg-emerald-800 disabled:opacity-50">
                            {ticket.blocks_room ? t('maintenance.resolve_release') : t('maintenance.resolve')}
                        </button>
                        <button type="button" onClick={() => setResolving(false)} className="px-3.5 py-2 rounded-lg border border-line-strong bg-white text-zinc-700 font-medium hover:bg-surface-hover">
                            {t('common.cancel')}
                        </button>
                    </div>
                </form>
            )}
        </li>
    );
}

function Stat({ icon: Icon, label, value, hint, tone = 'text-zinc-500 bg-surface-muted' }) {
    return (
        <div className="bg-white rounded-card border border-line p-4 flex items-start gap-3">
            <span className={`w-9 h-9 rounded-lg flex items-center justify-center shrink-0 ${tone}`}>
                <Icon aria-hidden="true" className="w-[18px] h-[18px]" />
            </span>
            <div className="min-w-0">
                <div className="text-[12px] text-zinc-500">{label}</div>
                <div className="text-xl font-semibold text-zinc-950 tabular-nums leading-7">{value}</div>
                {hint && <div className="text-[12px] text-zinc-500">{hint}</div>}
            </div>
        </div>
    );
}

export default function MaintenanceIndex({
    business_date: businessDate, filters, tickets, pagination, rooms, staff, priorities, can_block_rooms: canBlockRooms,
    status_counts: statusCounts = {}, summary = { urgent: 0, high: 0, rooms_out_of_order: 0, rooms_out_of_service: 0 },
}) {
    const { t, locale } = useI18n();
    const visit = (params) => router.get('/maintenance', params, { preserveState: true, preserveScroll: true });
    const pressing = summary.urgent + summary.high;

    return (
        <AppLayout title={t('maintenance.page_title')}>
            <div className="space-y-5">
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                    <Stat icon={Wrench} label={t('maint_v2.stat_open')} value={statusCounts.open ?? 0} />
                    <Stat icon={Siren} label={t('maint_v2.stat_pressing')} value={pressing}
                        hint={t('maint_v2.stat_pressing_hint').replace(':urgent', summary.urgent).replace(':high', summary.high)}
                        tone={summary.urgent > 0 ? 'bg-rose-50 text-rose-700' : 'bg-surface-muted text-zinc-500'} />
                    <Stat icon={Ban} label={t('maint_v2.stat_ooo')} value={summary.rooms_out_of_order} hint={t('maint_v2.stat_ooo_hint')} />
                    <Stat icon={Construction} label={t('maint_v2.stat_oos')} value={summary.rooms_out_of_service} hint={t('maint_v2.stat_oos_hint')} />
                </div>

                <div className="grid grid-cols-1 xl:grid-cols-12 gap-5 items-start">
                    <div className="xl:col-span-4 xl:sticky xl:top-4">
                        <ReportForm rooms={rooms} staff={staff} priorities={priorities} canBlockRooms={canBlockRooms} businessDate={businessDate} t={t} />
                    </div>
                    <section className="xl:col-span-8 space-y-3" aria-label={t('maint_v2.list_label')}>
                        <div role="tablist" aria-label={t('maint_v2.list_label')} className="inline-flex gap-1 rounded-xl border border-line bg-white p-1">
                            {TABS.map((key) => {
                                const active = filters.status === key;
                                return (
                                    <button key={key} type="button" role="tab" aria-selected={active} onClick={() => visit({ status: key })}
                                        className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-[13px] font-medium transition-colors ${
                                            active ? 'bg-zinc-900 text-white' : 'text-zinc-600 hover:bg-surface-hover hover:text-zinc-900'
                                        }`}>
                                        {t(`maintenance.filter_${key}`)}
                                        <span className={`tabular-nums text-[12px] ${active ? 'text-zinc-300' : 'text-zinc-400'}`}>{statusCounts[key] ?? 0}</span>
                                    </button>
                                );
                            })}
                        </div>
                        {tickets.length === 0 ? (
                            <div className="bg-white rounded-card border border-line">
                                <EmptyState icon={filters.status === 'open' ? CircleCheck : Wrench} title={t(filters.status === 'open' ? 'maint_v2.empty_open' : 'maintenance.empty')} />
                            </div>
                        ) : (
                            <ul className="space-y-3">
                                {tickets.map((ticket) => (
                                    <TicketCard key={ticket.id} ticket={ticket} staff={staff} priorities={priorities} canBlockRooms={canBlockRooms} t={t} locale={locale} />
                                ))}
                            </ul>
                        )}
                        {pagination.last_page > 1 && (
                            <div className="flex items-center justify-between text-[13px] text-zinc-500">
                                <span className="tabular-nums">{t('maintenance.page_of').replace(':page', pagination.current_page).replace(':pages', pagination.last_page)}</span>
                                <span className="inline-flex gap-1.5">
                                    <button type="button" disabled={pagination.current_page <= 1} onClick={() => visit({ status: filters.status, page: pagination.current_page - 1 })}
                                        className="inline-flex items-center gap-1 rounded-lg border border-line-strong bg-white px-2.5 py-1.5 text-zinc-700 hover:bg-surface-hover disabled:opacity-40">
                                        <ChevronLeft aria-hidden="true" className="w-4 h-4" /> {t('reservations.prev_page')}
                                    </button>
                                    <button type="button" disabled={pagination.current_page >= pagination.last_page} onClick={() => visit({ status: filters.status, page: pagination.current_page + 1 })}
                                        className="inline-flex items-center gap-1 rounded-lg border border-line-strong bg-white px-2.5 py-1.5 text-zinc-700 hover:bg-surface-hover disabled:opacity-40">
                                        {t('reservations.next_page')} <ChevronRight aria-hidden="true" className="w-4 h-4" />
                                    </button>
                                </span>
                            </div>
                        )}
                    </section>
                </div>
            </div>
        </AppLayout>
    );
}
