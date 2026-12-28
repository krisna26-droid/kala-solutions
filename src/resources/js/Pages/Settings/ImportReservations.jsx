import React, { useMemo, useState } from 'react';
import { useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, sourceLabel, useI18n } from '../../i18n';

const inputCls =
    'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 focus:outline-none focus:border-zinc-900';
const btnPrimary = 'px-3.5 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 disabled:opacity-50';
const btnGhost = 'px-3 py-1.5 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-zinc-700 text-xs font-medium disabled:opacity-50';

const ACTION_STYLES = {
    import: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    skip: 'bg-zinc-100 text-zinc-600 border-zinc-200',
    error: 'bg-rose-50 text-rose-800 border-rose-200',
};

function FieldError({ message }) {
    return message ? <p className="mt-1 text-[12px] text-rose-700">{message}</p> : null;
}

function Card({ title, hint, children }) {
    return (
        <section className="bg-white rounded-lg border border-line p-4 space-y-3 text-xs">
            <div>
                <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{title}</h2>
                {hint && <p className="mt-0.5 text-[12px] text-zinc-500">{hint}</p>}
            </div>
            {children}
        </section>
    );
}

export default function ImportReservations({
    preview = null,
    businessDate,
    roomTypeOptions = [],
    fields = [],
    dateFormats = [],
    priceModes = [],
    maxRows,
    result = null,
    problems = [],
}) {
    const { t } = useI18n();
    const [filter, setFilter] = useState('all');
    const form = useForm({
        file: null,
        date_format: dateFormats[0] ?? 'd/m/Y',
        price_mode: priceModes[0] ?? 'accommodation',
        mapping: preview?.mapping ?? {},
        room_types: {},
    });

    const roomTypeChoice = (name) => {
        if (Object.prototype.hasOwnProperty.call(form.data.room_types, name)) return form.data.room_types[name];
        const found = preview?.room_types?.[name];
        return found === null || found === undefined ? '' : String(found);
    };

    // The server keeps nothing between the two steps: both send the same file and choices.
    const payload = (data) => ({
        ...data,
        room_types: Object.fromEntries(Object.keys(preview?.room_types ?? {}).map((name) => [name, roomTypeChoice(name)])),
    });

    const check = (e) => {
        e.preventDefault();
        // transform() only sets the payload builder; it does not return the form.
        form.transform(payload);
        form.post('/settings/import/reservations/preview', {
            forceFormData: true,
            preserveScroll: true,
            preserveState: true,
            // The new preview already reflects the choices sent, so they start over from it.
            onSuccess: (page) => form.setData((data) => ({ ...data, mapping: page.props.preview?.mapping ?? {}, room_types: {} })),
        });
    };

    const runImport = () => {
        const count = preview?.counts?.import ?? 0;
        if (!window.confirm(t('import_page.confirm').replace(':count', count))) return;
        form.transform(payload);
        form.post('/settings/import/reservations', {
            forceFormData: true,
            onSuccess: () => form.reset('file', 'room_types'),
        });
    };

    const rows = useMemo(
        () => (preview?.rows ?? []).filter((row) => filter === 'all' || row.action === filter),
        [preview, filter],
    );
    const unknownTypes = Object.entries(preview?.room_types ?? {}).filter(([, id]) => id === null).map(([name]) => name);
    const knownTypes = Object.entries(preview?.room_types ?? {}).filter(([, id]) => id !== null).map(([name]) => name);
    const choicesChanged =
        Object.keys(form.data.room_types).length > 0 ||
        JSON.stringify(form.data.mapping) !== JSON.stringify(preview?.mapping ?? {});

    return (
        <AppLayout title={t('import_page.title')}>
            <div className="space-y-5">
                {result && (
                    <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs text-emerald-900">
                        <p className="font-semibold">
                            {t('import_page.result')
                                .replace(':imported', result.imported)
                                .replace(':skipped', result.skipped)
                                .replace(':failed', result.failed)}
                        </p>
                        {problems.length > 0 && (
                            <ul className="mt-2 space-y-0.5 text-rose-800">
                                {problems.map((problem) => (
                                    <li key={`${problem.line}-${problem.reference}`}>
                                        {t('import_page.line')} {problem.line} · <span className="font-mono">{problem.reference || '—'}</span>: {problem.reason}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                )}

                <Card title={t('import_page.upload')} hint={t('import_page.upload_hint').replace(':date', businessDate).replace(':max', maxRows)}>
                    <form onSubmit={check} className="grid grid-cols-1 md:grid-cols-4 gap-3 items-start">
                        <div className="md:col-span-2">
                            <label className="block text-[12px] font-medium text-zinc-600 mb-1" htmlFor="import-file">{t('import_page.file')}</label>
                            <input
                                id="import-file"
                                type="file"
                                accept=".csv,text/csv"
                                onChange={(e) => form.setData('file', e.target.files?.[0] ?? null)}
                                className="block w-full text-xs text-zinc-700 file:mr-3 file:rounded-md file:border file:border-line-strong file:bg-white file:px-3 file:py-1.5 file:text-xs file:font-medium"
                            />
                            <FieldError message={form.errors.file} />
                        </div>
                        <div>
                            <label className="block text-[12px] font-medium text-zinc-600 mb-1" htmlFor="import-date-format">{t('import_page.date_format')}</label>
                            <select id="import-date-format" value={form.data.date_format} onChange={(e) => form.setData('date_format', e.target.value)} className={inputCls}>
                                {dateFormats.map((format) => (
                                    <option key={format} value={format}>{t(`import_page.date_formats.${format.replace(/\//g, '_').replace(/-/g, '_')}`)}</option>
                                ))}
                            </select>
                            <FieldError message={form.errors.date_format} />
                        </div>
                        <div>
                            <label className="block text-[12px] font-medium text-zinc-600 mb-1" htmlFor="import-price-mode">{t('import_page.price_mode')}</label>
                            <select id="import-price-mode" value={form.data.price_mode} onChange={(e) => form.setData('price_mode', e.target.value)} className={inputCls}>
                                {priceModes.map((mode) => (
                                    <option key={mode} value={mode}>{t(`import_page.price_modes.${mode}`)}</option>
                                ))}
                            </select>
                            <FieldError message={form.errors.price_mode} />
                        </div>
                        <div className="md:col-span-4 flex flex-wrap items-center gap-2">
                            <button type="submit" disabled={form.processing || !form.data.file} className={btnPrimary}>
                                {preview ? t('import_page.check_again') : t('import_page.check')}
                            </button>
                            <span className="text-[12px] text-zinc-500">{t('import_page.check_hint')}</span>
                        </div>
                    </form>
                </Card>

                {preview && (
                    <>
                        <Card title={t('import_page.columns')} hint={t('import_page.columns_hint')}>
                            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5">
                                {fields.map((field) => (
                                    <div key={field}>
                                        <label className="block text-[12px] font-medium text-zinc-600 mb-1" htmlFor={`map-${field}`}>{t(`import_page.fields.${field}`)}</label>
                                        <select
                                            id={`map-${field}`}
                                            value={form.data.mapping?.[field] ?? ''}
                                            onChange={(e) => form.setData('mapping', { ...form.data.mapping, [field]: e.target.value })}
                                            className={inputCls}
                                        >
                                            <option value="">{t('import_page.not_used')}</option>
                                            {(preview.headers ?? []).map((header) => (
                                                <option key={header} value={header}>{header}</option>
                                            ))}
                                        </select>
                                    </div>
                                ))}
                            </div>
                        </Card>

                        <Card title={t('import_page.room_types')} hint={t('import_page.room_types_hint')}>
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-2.5">
                                {[...unknownTypes, ...knownTypes].map((name) => (
                                    <div key={name} className="flex items-center gap-2">
                                        <span className={`flex-1 truncate ${preview.room_types[name] === null ? 'text-rose-700 font-medium' : 'text-zinc-800'}`} title={name}>{name}</span>
                                        <select
                                            value={roomTypeChoice(name)}
                                            onChange={(e) => form.setData('room_types', { ...form.data.room_types, [name]: e.target.value })}
                                            className={`${inputCls} max-w-[16rem]`}
                                            aria-label={t('import_page.room_type_for').replace(':type', name)}
                                        >
                                            <option value="">{t('import_page.not_set_up')}</option>
                                            {roomTypeOptions.map((type) => (
                                                <option key={type.id} value={String(type.id)}>{type.name} ({type.code})</option>
                                            ))}
                                        </select>
                                    </div>
                                ))}
                            </div>
                        </Card>

                        <Card
                            title={t('import_page.rows')}
                            hint={t('import_page.counts')
                                .replace(':import', preview.counts.import)
                                .replace(':skip', preview.counts.skip)
                                .replace(':error', preview.counts.error)}
                        >
                            <div className="flex flex-wrap items-center gap-2">
                                {['all', 'import', 'skip', 'error'].map((key) => (
                                    <button
                                        key={key}
                                        type="button"
                                        onClick={() => setFilter(key)}
                                        className={`px-2.5 py-1 rounded-md border text-[12px] font-medium ${filter === key ? 'bg-zinc-900 text-white border-zinc-900' : 'bg-white text-zinc-700 border-line-strong hover:bg-zinc-50'}`}
                                    >
                                        {t(`import_page.filters.${key}`)}
                                    </button>
                                ))}
                                <span className="ml-auto flex items-center gap-2">
                                    {choicesChanged && <span className="text-[12px] text-amber-700">{t('import_page.check_first')}</span>}
                                    <button type="button" onClick={check} disabled={form.processing || !form.data.file} className={btnGhost}>{t('import_page.check_again')}</button>
                                    <button type="button" onClick={runImport} disabled={form.processing || !form.data.file || choicesChanged || preview.counts.import === 0} className={btnPrimary}>
                                        {t('import_page.import').replace(':count', preview.counts.import)}
                                    </button>
                                </span>
                            </div>
                            {!form.data.file && <p className="text-[12px] text-amber-700">{t('import_page.pick_file_again')}</p>}
                            <div className="overflow-x-auto -mx-4">
                                <table className="w-full text-xs">
                                    <thead className="bg-surface-muted text-[12px] uppercase tracking-wider text-zinc-500">
                                        <tr>
                                            <th className="px-4 py-2 text-left font-medium">{t('import_page.col_line')}</th>
                                            <th className="px-4 py-2 text-left font-medium">{t('import_page.col_result')}</th>
                                            <th className="px-4 py-2 text-left font-medium">{t('import_page.col_reference')}</th>
                                            <th className="px-4 py-2 text-left font-medium">{t('import_page.col_guest')}</th>
                                            <th className="px-4 py-2 text-left font-medium">{t('import_page.col_stay')}</th>
                                            <th className="px-4 py-2 text-left font-medium">{t('import_page.col_rooms')}</th>
                                            <th className="px-4 py-2 text-right font-medium">{t('import_page.col_price')}</th>
                                            <th className="px-4 py-2 text-right font-medium">{t('import_page.col_paid')}</th>
                                            <th className="px-4 py-2 text-left font-medium">{t('import_page.col_source')}</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-line-soft">
                                        {rows.map((row) => (
                                            <tr key={row.line} className="align-top">
                                                <td className="px-4 py-2 font-mono text-zinc-500">{row.line}</td>
                                                <td className="px-4 py-2">
                                                    <span className={`px-2 py-0.5 rounded-md border text-[12px] font-medium ${ACTION_STYLES[row.action]}`}>{t(`import_page.actions.${row.action}`)}</span>
                                                    {row.reason && <p className="mt-1 max-w-xs text-[12px] text-zinc-600">{row.reason}</p>}
                                                    {(row.warnings ?? []).map((warning) => (
                                                        <p key={warning} className="mt-1 max-w-xs text-[12px] text-amber-700">{warning}</p>
                                                    ))}
                                                </td>
                                                <td className="px-4 py-2 font-mono text-zinc-800">{row.reference || '—'}</td>
                                                <td className="px-4 py-2 text-zinc-800">{row.guest || '—'}</td>
                                                <td className="px-4 py-2 whitespace-nowrap font-mono text-zinc-700">{row.check_in && row.check_out ? `${row.check_in} → ${row.check_out}` : '—'}</td>
                                                <td className="px-4 py-2 text-zinc-700">{row.rooms || '—'}</td>
                                                <td className="px-4 py-2 text-right font-mono tabular-nums text-zinc-800">
                                                    {row.room_total_minor === null ? (row.action === 'import' ? t('import_page.current_rates') : '—') : formatMoney(row.room_total_minor)}
                                                </td>
                                                <td className="px-4 py-2 text-right font-mono tabular-nums text-zinc-800">{row.paid_minor > 0 ? formatMoney(row.paid_minor) : '—'}</td>
                                                <td className="px-4 py-2 text-zinc-700">{sourceLabel(row.source)}</td>
                                            </tr>
                                        ))}
                                        {rows.length === 0 && (
                                            <tr>
                                                <td colSpan="9" className="px-4 py-6 text-center text-zinc-500">{t('import_page.no_rows')}</td>
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        </Card>
                    </>
                )}
            </div>
        </AppLayout>
    );
}
