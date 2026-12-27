import React, { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';

const inputCls =
    'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const btnPrimary = 'px-3.5 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 disabled:opacity-50';
const btnGhost = 'px-2 py-1 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-zinc-700 text-[11px] font-medium disabled:opacity-50';

function FieldError({ message }) {
    return message ? <p className="mt-1 text-[11px] text-rose-700">{message}</p> : null;
}

function SegmentRow({ segment, t }) {
    const [editing, setEditing] = useState(false);
    const form = useForm({ name: segment.name });

    const submit = (e) => {
        e.preventDefault();
        form.post(`/segments/${segment.id}`, { preserveScroll: true, onSuccess: () => setEditing(false) });
    };
    const toggle = () => {
        if (segment.is_active && !window.confirm(t('segments.deactivate_confirm'))) return;
        router.post(`/segments/${segment.id}/toggle`, {}, { preserveScroll: true });
    };

    return (
        <>
            <tr className={`hover:bg-surface-muted ${segment.is_active ? '' : 'opacity-60'}`}>
                <td className="px-4 py-2.5 font-mono font-semibold text-zinc-900">{segment.code}</td>
                <td className="px-4 py-2.5 text-zinc-800">{segment.name}</td>
                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-700">{segment.reservations}</td>
                <td className="px-4 py-2.5">
                    <span className={`px-2 py-0.5 rounded-md border text-[11px] font-medium ${segment.is_active ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-zinc-100 text-zinc-600 border-zinc-200'}`}>
                        {segment.is_active ? t('rates.active') : t('rates.inactive')}
                    </span>
                </td>
                <td className="px-4 py-2.5 text-right whitespace-nowrap space-x-1.5">
                    <button type="button" onClick={() => setEditing((v) => !v)} className={btnGhost}>{editing ? t('rates.cancel') : t('rates.edit')}</button>
                    <button type="button" onClick={toggle} className={btnGhost}>{segment.is_active ? t('rates.deactivate') : t('rates.activate')}</button>
                </td>
            </tr>
            {editing && (
                <tr className="bg-surface-muted">
                    <td colSpan="5" className="px-4 py-3">
                        <form onSubmit={submit} className="flex flex-wrap items-start gap-2.5 text-xs">
                            <div className="w-full sm:w-72">
                                <input type="text" required maxLength={100} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)}
                                    className={inputCls} aria-label={t('segments.name')} />
                                <FieldError message={form.errors.name} />
                            </div>
                            <button type="submit" disabled={form.processing} className={btnPrimary}>{t('rates.save')}</button>
                            <span className="self-center text-[11px] text-zinc-500">{t('segments.edit_hint')}</span>
                        </form>
                    </td>
                </tr>
            )}
        </>
    );
}

export default function SegmentsIndex({ segments = [] }) {
    const { t } = useI18n();
    const form = useForm({ code: '', name: '' });

    const submit = (e) => {
        e.preventDefault();
        form.post('/segments', { preserveScroll: true, onSuccess: () => form.reset() });
    };

    return (
        <AppLayout title={t('segments.title')}>
            <div className="space-y-5">
                <form onSubmit={submit} className="bg-white rounded-lg border border-line p-4 space-y-3 text-xs">
                    <div>
                        <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('segments.add')}</h2>
                        <p className="mt-0.5 text-[11px] text-zinc-500">{t('segments.hint')}</p>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-4 gap-2.5 items-start">
                        <div>
                            <input type="text" required maxLength={30} placeholder={t('segments.code_ph')} value={form.data.code}
                                onChange={(e) => form.setData('code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                            <FieldError message={form.errors.code} />
                        </div>
                        <div className="sm:col-span-2">
                            <input type="text" required maxLength={100} placeholder={t('segments.name_ph')} value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)} className={inputCls} />
                            <FieldError message={form.errors.name} />
                        </div>
                        <div>
                            <button type="submit" disabled={form.processing} className={btnPrimary}>{t('segments.create')}</button>
                        </div>
                    </div>
                </form>

                <div className="bg-white rounded-lg border border-line overflow-x-auto">
                    <table className="w-full text-xs text-left">
                        <thead className="bg-surface-muted border-b border-line-soft text-[11px] font-medium text-zinc-500">
                            <tr>
                                <th className="px-4 py-2.5">{t('rates.code')}</th>
                                <th className="px-4 py-2.5">{t('segments.name')}</th>
                                <th className="px-4 py-2.5 text-right">{t('segments.reservations')}</th>
                                <th className="px-4 py-2.5">{t('rates.col_status')}</th>
                                <th className="px-4 py-2.5 text-right">{t('rates.col_action')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line-soft">
                            {segments.length === 0 ? (
                                <tr><td colSpan="5" className="px-4 py-8 text-center text-zinc-400">{t('segments.empty')}</td></tr>
                            ) : (
                                segments.map((segment) => <SegmentRow key={segment.id} segment={segment} t={t} />)
                            )}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}
