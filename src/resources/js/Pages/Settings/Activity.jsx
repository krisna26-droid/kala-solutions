import React, { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';

const inputCls = 'rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 focus:outline-none focus:border-zinc-900';

/** "reservation.checked_in" → "checked in" in the staff's language; the group is shown separately. */
function actionText(action, t) {
    const rest = action.includes('.') ? action.slice(action.indexOf('.') + 1) : action;
    const key = `activity_verbs.${rest.replace(/\./g, '_')}`;
    const label = t(key);
    return label === key ? rest.replace(/[._]/g, ' ') : label;
}

/** C10.3: who did what and when, for the owner. */
export default function Activity({ entries, filters, staff = [], groups = [] }) {
    const { t } = useI18n();
    const [form, setForm] = useState({
        user_id: filters.user_id ?? '',
        group: filters.group ?? '',
        from: filters.from ?? '',
        to: filters.to ?? '',
    });

    const groupLabel = (g) => {
        const key = `activity.groups.${g}`;
        const label = t(key);
        return label === key ? g.replace(/_/g, ' ') : label;
    };

    const apply = (e) => {
        e.preventDefault();
        const query = Object.fromEntries(Object.entries(form).filter(([, v]) => v !== '' && v !== null));
        router.get('/settings/activity', query, { preserveState: true });
    };

    const go = (url) => url && router.get(url, {}, { preserveState: true, preserveScroll: false });

    return (
        <AppLayout title={t('activity.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="text-xs text-zinc-500">{t('activity.hint')}</p>
                    <Link href="/settings" className="px-3 py-1.5 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-xs font-medium text-zinc-700">
                        {t('activity.back_to_settings')}
                    </Link>
                </div>

                <form onSubmit={apply} className="bg-white rounded-lg border border-line p-4 flex flex-wrap items-end gap-3 text-xs">
                    <label className="space-y-1">
                        <span className="block text-[12px] font-medium text-zinc-500">{t('activity.staff')}</span>
                        <select value={form.user_id} onChange={(e) => setForm({ ...form, user_id: e.target.value })} className={inputCls}>
                            <option value="">{t('activity.all_staff')}</option>
                            {staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                        </select>
                    </label>
                    <label className="space-y-1">
                        <span className="block text-[12px] font-medium text-zinc-500">{t('activity.kind')}</span>
                        <select value={form.group} onChange={(e) => setForm({ ...form, group: e.target.value })} className={inputCls}>
                            <option value="">{t('activity.all_kinds')}</option>
                            {groups.map((g) => <option key={g} value={g}>{groupLabel(g)}</option>)}
                        </select>
                    </label>
                    <label className="space-y-1">
                        <span className="block text-[12px] font-medium text-zinc-500">{t('activity.from')}</span>
                        <input type="date" value={form.from} onChange={(e) => setForm({ ...form, from: e.target.value })} className={`${inputCls} font-mono`} />
                    </label>
                    <label className="space-y-1">
                        <span className="block text-[12px] font-medium text-zinc-500">{t('activity.to')}</span>
                        <input type="date" value={form.to} onChange={(e) => setForm({ ...form, to: e.target.value })} className={`${inputCls} font-mono`} />
                    </label>
                    <button type="submit" className="px-3 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800">{t('activity.filter')}</button>
                    <Link href="/settings/activity" className="px-3 py-1.5 rounded-md border border-line-strong bg-white hover:bg-zinc-50 font-medium text-zinc-700">{t('activity.reset')}</Link>
                    <span className="ml-auto font-mono text-[12px] text-zinc-400 tabular-nums">{entries.total}</span>
                </form>

                <div className="bg-white rounded-lg border border-line overflow-x-auto">
                    {entries.data.length === 0 ? (
                        <p className="px-4 py-6 text-center text-xs text-zinc-500">{t('activity.none')}</p>
                    ) : (
                        <table className="w-full text-xs text-left">
                            <thead className="bg-surface-muted border-b border-line-soft text-[12px] font-medium text-zinc-500">
                                <tr>
                                    <th className="px-4 py-2.5 whitespace-nowrap">{t('activity.when')}</th>
                                    <th className="px-4 py-2.5">{t('activity.who')}</th>
                                    <th className="px-4 py-2.5">{t('activity.what')}</th>
                                    <th className="px-4 py-2.5">{t('activity.about')}</th>
                                    <th className="px-4 py-2.5">{t('activity.details')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-line-soft align-top">
                                {entries.data.map((e) => (
                                    <tr key={e.id}>
                                        <td className="px-4 py-2.5 font-mono tabular-nums whitespace-nowrap text-zinc-600">{e.at}</td>
                                        <td className="px-4 py-2.5">
                                            {e.actor_name || <span className="text-zinc-400">{t('activity.system')}</span>}
                                            {e.impersonator_name && (
                                                <div className="text-[11px] text-amber-700">{t('activity.impersonated_by').replace(':name', e.impersonator_name)}</div>
                                            )}
                                        </td>
                                        <td className="px-4 py-2.5">
                                            <span className="inline-flex px-2 py-0.5 rounded-md border border-line bg-surface-muted text-[12px] font-medium text-zinc-600 mr-1.5">{groupLabel(e.group)}</span>
                                            <span className="text-zinc-900">{actionText(e.action, t)}</span>
                                        </td>
                                        <td className="px-4 py-2.5 whitespace-nowrap">
                                            {e.target ? (
                                                e.target.url ? <Link href={e.target.url} className="font-mono underline hover:text-zinc-900">{e.target.label}</Link> : <span className="font-mono text-zinc-600">{e.target.label}</span>
                                            ) : <span className="text-zinc-400">-</span>}
                                        </td>
                                        <td className="px-4 py-2.5 text-[12px] text-zinc-500 break-words max-w-md">{e.details || '-'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </div>

                {entries.last_page > 1 && (
                    <div className="flex items-center justify-between text-xs">
                        <span className="text-zinc-500">{t('activity.page').replace(':page', entries.current_page).replace(':pages', entries.last_page)}</span>
                        <div className="flex gap-2">
                            <button type="button" disabled={!entries.prev_page_url} onClick={() => go(entries.prev_page_url)}
                                className="px-3 py-1.5 rounded-md border border-line-strong bg-white hover:bg-zinc-50 font-medium disabled:opacity-40">{t('activity.prev')}</button>
                            <button type="button" disabled={!entries.next_page_url} onClick={() => go(entries.next_page_url)}
                                className="px-3 py-1.5 rounded-md border border-line-strong bg-white hover:bg-zinc-50 font-medium disabled:opacity-40">{t('activity.next')}</button>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
