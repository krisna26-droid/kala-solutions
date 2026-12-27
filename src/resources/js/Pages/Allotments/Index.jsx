import React, { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';

const inputCls =
    'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block mb-1 text-[11px] text-zinc-500';
const btnPrimary = 'px-3.5 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 disabled:opacity-50';
const btnGhost = 'px-2 py-1 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-zinc-700 text-[11px] font-medium disabled:opacity-50';

function FieldError({ message }) {
    return message ? <p className="mt-1 text-[11px] text-rose-700">{message}</p> : null;
}

/** The fields shared by the add form and the edit row; code and room type are only set when adding. */
function TermsFields({ form, idPrefix, t }) {
    const field = (name, type, extra = {}) => (
        <div>
            <label htmlFor={`${idPrefix}-${name}`} className={labelCls}>{t(`allotments.${name}`)}</label>
            <input id={`${idPrefix}-${name}`} type={type} required value={form.data[name]} onChange={(e) => form.setData(name, e.target.value)}
                className={`${inputCls} ${type === 'number' || type === 'date' ? 'font-mono' : ''}`} {...extra} />
            <FieldError message={form.errors[name]} />
        </div>
    );

    return (
        <>
            {field('start_date', 'date')}
            {field('end_date', 'date', { min: form.data.start_date || undefined })}
            {field('rooms', 'number', { min: 1, max: 500 })}
            {field('release_days', 'number', { min: 0, max: 365 })}
        </>
    );
}

function Pickup({ pct }) {
    const width = Math.max(0, Math.min(100, Number(pct)));
    return (
        <div className="flex items-center justify-end gap-2">
            <div className="h-1.5 w-16 rounded-full bg-line-soft overflow-hidden">
                <div className="h-full bg-emerald-500" style={{ width: `${width}%` }} />
            </div>
            <span className="w-12 text-right">{Number(pct).toFixed(1)}%</span>
        </div>
    );
}

function AllotmentRow({ allotment, t }) {
    const [editing, setEditing] = useState(false);
    const form = useForm({
        name: allotment.name,
        start_date: allotment.start_date,
        end_date: allotment.end_date,
        rooms: allotment.rooms,
        release_days: allotment.release_days,
        notes: allotment.notes ?? '',
    });

    const submit = (e) => {
        e.preventDefault();
        form.post(`/allotments/${allotment.id}`, { preserveScroll: true, onSuccess: () => setEditing(false) });
    };
    const toggle = () => {
        if (allotment.is_active && !window.confirm(t('allotments.deactivate_confirm'))) return;
        router.post(`/allotments/${allotment.id}/toggle`, {}, { preserveScroll: true });
    };

    return (
        <>
            <tr className={`hover:bg-surface-muted ${allotment.is_active ? '' : 'opacity-60'}`}>
                <td className="px-4 py-2.5">
                    <div className="font-mono font-semibold text-zinc-900">{allotment.code}</div>
                    <div className="text-zinc-600">{allotment.name}</div>
                </td>
                <td className="px-4 py-2.5 text-zinc-700">
                    <div>{allotment.room_type_name}</div>
                    <div className="font-mono text-[11px] text-zinc-500">{allotment.start_date} → {allotment.end_date}</div>
                </td>
                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-700">{allotment.rooms} · {allotment.release_days}d</td>
                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-900">{allotment.picked_up_room_nights} / {allotment.contracted_room_nights}</td>
                <td className="px-4 py-2.5 text-right font-mono tabular-nums"><Pickup pct={allotment.pickup_pct} /></td>
                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-amber-800">{allotment.held_room_nights}</td>
                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-500">{allotment.released_room_nights}</td>
                <td className="px-4 py-2.5 font-mono text-zinc-700">{allotment.next_release_date ?? t('allotments.none')}</td>
                <td className="px-4 py-2.5">
                    <span className={`px-2 py-0.5 rounded-md border text-[11px] font-medium ${allotment.is_active ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-zinc-100 text-zinc-600 border-zinc-200'}`}>
                        {allotment.is_active ? t('rates.active') : t('rates.inactive')}
                    </span>
                </td>
                <td className="px-4 py-2.5 text-right whitespace-nowrap space-x-1.5">
                    <Link href={`/allotments/${allotment.id}`} className={btnGhost}>{t('allotments.view')}</Link>
                    <button type="button" onClick={() => setEditing((v) => !v)} className={btnGhost}>{editing ? t('rates.cancel') : t('rates.edit')}</button>
                    <button type="button" onClick={toggle} className={btnGhost}>{allotment.is_active ? t('rates.deactivate') : t('rates.activate')}</button>
                </td>
            </tr>
            {editing && (
                <tr className="bg-surface-muted">
                    <td colSpan="10" className="px-4 py-3">
                        <form onSubmit={submit} className="space-y-2.5 text-xs">
                            <div className="grid grid-cols-1 sm:grid-cols-6 gap-2.5 items-start">
                                <div className="sm:col-span-2">
                                    <label htmlFor={`a${allotment.id}-name`} className={labelCls}>{t('allotments.name')}</label>
                                    <input id={`a${allotment.id}-name`} type="text" required maxLength={100} value={form.data.name}
                                        onChange={(e) => form.setData('name', e.target.value)} className={inputCls} />
                                    <FieldError message={form.errors.name} />
                                </div>
                                <TermsFields form={form} idPrefix={`a${allotment.id}`} t={t} />
                            </div>
                            <div>
                                <input type="text" maxLength={500} placeholder={t('allotments.notes_ph')} value={form.data.notes}
                                    onChange={(e) => form.setData('notes', e.target.value)} className={inputCls} aria-label={t('allotments.notes')} />
                                <FieldError message={form.errors.notes} />
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <button type="submit" disabled={form.processing} className={btnPrimary}>{t('rates.save')}</button>
                                <span className="text-[11px] text-zinc-500">{t('allotments.edit_hint')}</span>
                            </div>
                        </form>
                    </td>
                </tr>
            )}
        </>
    );
}

export default function AllotmentsIndex({ businessDate, roomTypes = [], allotments = [] }) {
    const { t } = useI18n();
    const form = useForm({
        code: '',
        name: '',
        room_type_id: roomTypes[0]?.id ?? '',
        start_date: businessDate,
        end_date: businessDate,
        rooms: 1,
        release_days: 7,
        notes: '',
    });

    const submit = (e) => {
        e.preventDefault();
        form.post('/allotments', { preserveScroll: true, onSuccess: () => form.reset('code', 'name', 'notes') });
    };

    return (
        <AppLayout title={t('allotments.title')}>
            <div className="space-y-5">
                <form onSubmit={submit} className="bg-white rounded-lg border border-line p-4 space-y-3 text-xs">
                    <div>
                        <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('allotments.add')}</h2>
                        <p className="mt-0.5 text-[11px] text-zinc-500">{t('allotments.hint')}</p>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-4 gap-2.5 items-start">
                        <div>
                            <label htmlFor="new-code" className={labelCls}>{t('rates.code')}</label>
                            <input id="new-code" type="text" required maxLength={30} placeholder={t('allotments.code_ph')} value={form.data.code}
                                onChange={(e) => form.setData('code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                            <FieldError message={form.errors.code} />
                        </div>
                        <div className="sm:col-span-2">
                            <label htmlFor="new-name" className={labelCls}>{t('allotments.name')}</label>
                            <input id="new-name" type="text" required maxLength={100} placeholder={t('allotments.name_ph')} value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)} className={inputCls} />
                            <FieldError message={form.errors.name} />
                        </div>
                        <div>
                            <label htmlFor="new-room_type" className={labelCls}>{t('allotments.room_type')}</label>
                            <select id="new-room_type" required value={form.data.room_type_id} onChange={(e) => form.setData('room_type_id', e.target.value)} className={inputCls}>
                                {roomTypes.map((type) => <option key={type.id} value={type.id}>{type.name}</option>)}
                            </select>
                            <FieldError message={form.errors.room_type_id} />
                        </div>
                    </div>
                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5 items-start">
                        <TermsFields form={form} idPrefix="new" t={t} />
                    </div>
                    <div>
                        <input type="text" maxLength={500} placeholder={t('allotments.notes_ph')} value={form.data.notes}
                            onChange={(e) => form.setData('notes', e.target.value)} className={inputCls} aria-label={t('allotments.notes')} />
                        <FieldError message={form.errors.notes} />
                    </div>
                    <button type="submit" disabled={form.processing || roomTypes.length === 0} className={btnPrimary}>{t('allotments.create')}</button>
                </form>

                <div className="bg-white rounded-lg border border-line overflow-x-auto">
                    <table className="w-full text-xs text-left">
                        <thead className="bg-surface-muted border-b border-line-soft text-[11px] font-medium text-zinc-500">
                            <tr>
                                <th className="px-4 py-2.5">{t('allotments.name')}</th>
                                <th className="px-4 py-2.5">{t('allotments.room_type')}</th>
                                <th className="px-4 py-2.5 text-right">{t('allotments.rooms')}</th>
                                <th className="px-4 py-2.5 text-right">{t('allotments.picked_up')} / {t('allotments.contracted')}</th>
                                <th className="px-4 py-2.5 text-right">{t('allotments.pickup')}</th>
                                <th className="px-4 py-2.5 text-right">{t('allotments.held')}</th>
                                <th className="px-4 py-2.5 text-right">{t('allotments.released')}</th>
                                <th className="px-4 py-2.5">{t('allotments.next_release')}</th>
                                <th className="px-4 py-2.5">{t('rates.col_status')}</th>
                                <th className="px-4 py-2.5 text-right">{t('rates.col_action')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line-soft">
                            {allotments.length === 0 ? (
                                <tr><td colSpan="10" className="px-4 py-8 text-center text-zinc-400">{t('allotments.empty')}</td></tr>
                            ) : (
                                allotments.map((allotment) => <AllotmentRow key={allotment.id} allotment={allotment} t={t} />)
                            )}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}
