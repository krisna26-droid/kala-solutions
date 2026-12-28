import React, { useMemo, useState } from 'react';
import { Link, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, useI18n } from '../../i18n';

const card = 'bg-white rounded-lg border border-line p-5';
const inputCls = 'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 focus:outline-none focus:border-zinc-900';
const btnPrimary = 'px-3.5 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 disabled:opacity-50';
const btnGhost = 'px-3 py-1.5 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-zinc-700 text-xs font-medium disabled:opacity-50';
const ACTION_STYLE = {
    import: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    skip: 'bg-zinc-100 text-zinc-600 border-zinc-200',
    error: 'bg-rose-50 text-rose-700 border-rose-200',
};

export default function ItemsImport({ preview = null, categories = [], maxRows, currencyCode = 'IDR' }) {
    const { t } = useI18n();
    const [filter, setFilter] = useState('all');
    const form = useForm({ file: null, group_categories: {} });

    // A group keeps the category picked on the preview, else the server's first guess.
    const categoryOf = (group) => form.data.group_categories[group.name] ?? group.category;
    // The server keeps nothing between the two steps: both send the same file and choices.
    const payload = (data) => ({
        ...data,
        group_categories: Object.fromEntries((preview?.groups ?? []).map((g) => [g.name, categoryOf(g)])),
    });

    const check = (e) => {
        e.preventDefault();
        // transform() only sets the payload builder; it does not return the form.
        form.transform(payload);
        form.post('/items/import/preview', { forceFormData: true, preserveScroll: true, preserveState: true });
    };
    const runImport = () => {
        if (!window.confirm(t('item_import.confirm').replace(':count', preview?.counts?.import ?? 0))) return;
        form.transform(payload);
        form.post('/items/import', { forceFormData: true });
    };

    const rows = useMemo(() => (preview?.rows ?? []).filter((r) => filter === 'all' || r.action === filter), [preview, filter]);

    return (
        <AppLayout title={t('item_import.title')}>
            <div className="space-y-5">
                <form onSubmit={check} className={`${card} space-y-3 text-xs`}>
                    <div className="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('item_import.upload_title')}</h2>
                            <p className="mt-1 text-[12px] text-zinc-500">{t('item_import.hint').replace(':max', maxRows)}</p>
                        </div>
                        <Link href="/items" className={btnGhost}>&larr; {t('item_import.back')}</Link>
                    </div>
                    <div className="flex flex-wrap items-center gap-3">
                        <input type="file" accept=".csv,text/csv" aria-label={t('item_import.file')}
                            onChange={(e) => form.setData('file', e.target.files?.[0] ?? null)} className="text-xs" required />
                        <button type="submit" disabled={form.processing || !form.data.file} className={btnPrimary}>{t('item_import.check')}</button>
                    </div>
                    {form.errors.file && <p className="text-[12px] text-rose-700" role="alert">{form.errors.file}</p>}
                </form>

                {preview && (
                    <>
                        <section className={`${card} space-y-3 text-xs`}>
                            <p className="font-medium text-zinc-800">
                                {t('item_import.counts')
                                    .replace(':import', preview.counts.import)
                                    .replace(':skip', preview.counts.skip)
                                    .replace(':error', preview.counts.error)}
                            </p>
                            {preview.groups.length > 0 && (
                                <div>
                                    <h3 className="mb-1 text-[12px] font-semibold uppercase tracking-wider text-zinc-600">{t('item_import.groups_title')}</h3>
                                    <p className="mb-2 text-[12px] text-zinc-500">{t('item_import.groups_hint')}</p>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                                        {preview.groups.map((g) => (
                                            <label key={g.name} className="flex items-center gap-2">
                                                <span className="w-40 shrink-0 truncate text-zinc-800" title={g.name}>{g.name}</span>
                                                <select value={categoryOf(g)} aria-label={`${t('items.category')} ${g.name}`}
                                                    onChange={(e) => form.setData('group_categories', { ...form.data.group_categories, [g.name]: e.target.value })}
                                                    className={inputCls}>
                                                    {categories.map((c) => <option key={c} value={c}>{t(`items.categories.${c}`)}</option>)}
                                                </select>
                                            </label>
                                        ))}
                                    </div>
                                    {Object.keys(form.errors).some((key) => key.startsWith('group_categories')) && (
                                        <p className="mt-2 text-[12px] text-rose-700" role="alert">{t('item_import.group_invalid')}</p>
                                    )}
                                </div>
                            )}
                            <button type="button" onClick={runImport} disabled={form.processing || preview.counts.import === 0 || !form.data.file} className={btnPrimary}>
                                {t('item_import.run').replace(':count', preview.counts.import)}
                            </button>
                        </section>

                        <section className="bg-white rounded-lg border border-line overflow-x-auto">
                            <div className="flex gap-1.5 p-3 border-b border-line-soft">
                                {['all', 'import', 'skip', 'error'].map((f) => (
                                    <button key={f} type="button" onClick={() => setFilter(f)}
                                        className={`px-2.5 py-1 rounded-md border text-[12px] font-medium ${filter === f ? 'bg-zinc-900 text-white border-zinc-900' : 'bg-white text-zinc-700 border-line-strong'}`}>
                                        {t(`item_import.filter_${f}`)}
                                    </button>
                                ))}
                            </div>
                            <table className="w-full text-xs text-left">
                                <thead className="bg-surface-muted text-[12px] text-zinc-500">
                                    <tr>
                                        <th className="px-3 py-2">{t('item_import.row')}</th>
                                        <th className="px-3 py-2">{t('items.name')}</th>
                                        <th className="px-3 py-2">{t('items.group')}</th>
                                        <th className="px-3 py-2">{t('items.sku')}</th>
                                        <th className="px-3 py-2">{t('rates.code')}</th>
                                        <th className="px-3 py-2 text-right">{t('items.price')}</th>
                                        <th className="px-3 py-2">{t('item_import.action')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-line-soft">
                                    {rows.map((r) => (
                                        <tr key={r.row}>
                                            <td className="px-3 py-2 font-mono text-zinc-500">{r.row}</td>
                                            <td className="px-3 py-2 text-zinc-800">{r.name || '—'}</td>
                                            <td className="px-3 py-2 text-zinc-600">{r.group ?? '—'}</td>
                                            <td className="px-3 py-2 font-mono text-zinc-600">{r.sku ?? '—'}</td>
                                            <td className="px-3 py-2 font-mono text-zinc-600">{r.code ?? '—'}</td>
                                            <td className="px-3 py-2 text-right font-mono">{r.price_minor ? formatMoney(r.price_minor, currencyCode) : '—'}</td>
                                            <td className="px-3 py-2">
                                                <span className={`px-2 py-0.5 rounded-md border text-[12px] font-medium ${ACTION_STYLE[r.action]}`}>{t(`item_import.action_${r.action}`)}</span>
                                                {r.reason && <span className="ml-2 text-[12px] text-zinc-500">{t(`item_import.reasons.${r.reason}`)}</span>}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </section>
                    </>
                )}
            </div>
        </AppLayout>
    );
}
