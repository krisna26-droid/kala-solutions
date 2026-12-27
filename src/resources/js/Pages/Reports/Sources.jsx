import React, { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, sourceLabel, useI18n } from '../../i18n';

const card = 'bg-white rounded-lg border border-line';
const th = 'px-3 py-2 text-right font-medium whitespace-nowrap';
const td = 'px-3 py-2 text-right font-mono tabular-nums whitespace-nowrap';

function Stat({ label, value, hint }) {
    return (
        <div className={`${card} p-4`}>
            <div className="text-[11px] font-medium uppercase tracking-wider text-zinc-500">{label}</div>
            <div className="mt-1 text-lg font-semibold tabular-nums text-zinc-900">{value}</div>
            {hint && <div className="mt-0.5 text-[11px] text-zinc-500">{hint}</div>}
        </div>
    );
}

function Share({ pct }) {
    const width = Math.max(0, Math.min(100, Number(pct)));
    return (
        <div className="flex items-center justify-end gap-2">
            <div className="h-1.5 w-20 rounded-full bg-line-soft overflow-hidden print:hidden">
                <div className="h-full bg-emerald-500" style={{ width: `${width}%` }} />
            </div>
            <span className="w-14 text-right">{Number(pct).toFixed(1)}%</span>
        </div>
    );
}

/** One production table: a row per source or segment, then the total. */
function ProductionTable({ title, heading, rows, totals, rowKey, rowLabel, formatters, t }) {
    const { money, days, stayLength } = formatters;

    return (
        <section className={`${card} overflow-hidden`}>
            <h2 className="px-4 py-3 border-b border-line-soft text-xs font-semibold uppercase tracking-wider text-zinc-700">{title}</h2>
            {rows.length === 0 ? (
                <p className="px-4 py-6 text-center text-xs text-zinc-500">{t('source_report.empty')}</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-xs">
                        <thead className="bg-surface-muted text-[11px] text-zinc-500">
                            <tr>
                                <th className="px-3 py-2 text-left font-medium">{heading}</th>
                                <th className={th}>{t('source_report.stays')}</th>
                                <th className={th}>{t('source_report.room_nights')}</th>
                                <th className={th}>{t('source_report.share')}</th>
                                <th className={th}>{t('source_report.revenue')}</th>
                                <th className={th}>ADR</th>
                                <th className={th}>{t('source_report.lead_time')}</th>
                                <th className={th}>{t('source_report.length_of_stay')}</th>
                                <th className={th}>{t('source_report.cancelled')}</th>
                                <th className={th}>{t('source_report.no_show')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line-soft tabular-nums">
                            {rows.map((row) => (
                                <tr key={rowKey(row)}>
                                    <td className="px-3 py-2 text-zinc-800 whitespace-nowrap">{rowLabel(row)}</td>
                                    <td className={`${td} text-zinc-900`}>{row.reservations}</td>
                                    <td className={`${td} text-zinc-900`}>{row.room_nights}</td>
                                    <td className={`${td} text-zinc-900`}><Share pct={row.share_pct} /></td>
                                    <td className={`${td} text-zinc-900`}>{money(row.room_revenue_minor)}</td>
                                    <td className={`${td} text-zinc-700`}>{money(row.adr_minor)}</td>
                                    <td className={`${td} text-zinc-700`}>{days(row.avg_lead_days)}</td>
                                    <td className={`${td} text-zinc-700`}>{stayLength(row.avg_length_of_stay)}</td>
                                    <td className={`${td} ${row.cancelled > 0 ? 'text-rose-700' : 'text-zinc-400'}`}>{row.cancelled}</td>
                                    <td className={`${td} ${row.no_show > 0 ? 'text-rose-700' : 'text-zinc-400'}`}>{row.no_show}</td>
                                </tr>
                            ))}
                            <tr className="bg-surface-muted font-semibold">
                                <td className="px-3 py-2 text-zinc-900">{t('source_report.total')}</td>
                                <td className={td}>{totals.reservations}</td>
                                <td className={td}>{totals.room_nights}</td>
                                <td className={td}><Share pct={totals.share_pct} /></td>
                                <td className={td}>{money(totals.room_revenue_minor)}</td>
                                <td className={td}>{money(totals.adr_minor)}</td>
                                <td className={td}>{days(totals.avg_lead_days)}</td>
                                <td className={td}>{stayLength(totals.avg_length_of_stay)}</td>
                                <td className={td}>{totals.cancelled}</td>
                                <td className={td}>{totals.no_show}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}

export default function SourcesReport({ report }) {
    const { t, locale } = useI18n();
    const { errors = {} } = usePage().props;
    const [from, setFrom] = useState(report.from);
    const [to, setTo] = useState(report.to);
    const money = (v) => formatMoney(v, report.currency_code);
    const { totals, sources } = report;
    const segments = report.segments ?? [];
    // Properties that do not use segments yet would only see a single "No segment" row: hide it.
    const hasSegments = segments.some((row) => row.segment !== null);
    const query = new URLSearchParams({ from: report.from, to: report.to }).toString();
    const label = (source) => {
        if (source === 'unknown') return t('source_report.unknown');
        return sourceLabel(source, locale);
    };
    const days = (v) => t('source_report.days').replace(':count', Number(v).toLocaleString());
    const nights = (v) => t('source_report.nights').replace(':count', Number(v).toLocaleString());
    const stayLength = (v) => t('source_report.stay_nights').replace(':count', Number(v).toLocaleString());
    const formatters = { money, days, stayLength };

    const apply = (e) => {
        e.preventDefault();
        router.get('/reports/sources', { from, to }, { preserveScroll: true });
    };

    return (
        <AppLayout title={t('source_report.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-base font-semibold text-zinc-900">{t('source_report.title')} · {report.property_name}</h1>
                        <p className="text-[11px] text-zinc-500">
                            {t('source_report.subtitle').replace(':from', report.from).replace(':to', report.to)}
                        </p>
                    </div>
                    <form onSubmit={apply} className="flex flex-wrap items-center gap-2 text-xs text-zinc-600 print:hidden">
                        <label className="flex items-center gap-1">
                            {t('source_report.from')}
                            <input type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)}
                                className="rounded-md border border-line-strong bg-white px-2 py-1.5 font-mono text-xs" />
                        </label>
                        <label className="flex items-center gap-1">
                            {t('source_report.to')}
                            <input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)}
                                className="rounded-md border border-line-strong bg-white px-2 py-1.5 font-mono text-xs" />
                        </label>
                        <button type="submit" className="rounded-md bg-zinc-900 px-3 py-1.5 font-medium text-white hover:bg-zinc-800">
                            {t('source_report.apply')}
                        </button>
                        <a href={`/reports/sources/export?${query}`} className="rounded-md border border-line-strong bg-white px-3 py-1.5 font-medium text-zinc-700 hover:bg-zinc-50">
                            {t('source_report.export')}
                        </a>
                        {hasSegments && (
                            <a href={`/reports/sources/export?${query}&by=segment`} className="rounded-md border border-line-strong bg-white px-3 py-1.5 font-medium text-zinc-700 hover:bg-zinc-50">
                                {t('source_report.export_segments')}
                            </a>
                        )}
                        <button type="button" onClick={() => window.print()} className="rounded-md border border-line-strong bg-white px-3 py-1.5 font-medium text-zinc-700 hover:bg-zinc-50">
                            {t('source_report.print')}
                        </button>
                    </form>
                </div>
                {(errors.from || errors.to) && (
                    <p className="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{t('source_report.invalid_range')}</p>
                )}

                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                    <Stat label={t('source_report.stays')} value={totals.reservations} hint={nights(totals.room_nights)} />
                    <Stat label={t('source_report.revenue')} value={money(totals.room_revenue_minor)} hint={`ADR ${money(totals.adr_minor)}`} />
                    <Stat label={t('source_report.lead_time')} value={days(totals.avg_lead_days)} hint={t('source_report.lead_hint')} />
                    <Stat label={t('source_report.lost')} value={totals.cancelled + totals.no_show}
                        hint={t('source_report.lost_hint').replace(':cancelled', totals.cancelled).replace(':no_show', totals.no_show)} />
                </div>
                {totals.unpriced_nights > 0 && (
                    <p className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        {t('source_report.unpriced').replace(':count', totals.unpriced_nights)}
                    </p>
                )}

                <ProductionTable title={t('source_report.by_source')} heading={t('source_report.source')} rows={sources} totals={totals}
                    rowKey={(row) => row.source} rowLabel={(row) => label(row.source)} formatters={formatters} t={t} />
                {hasSegments && (
                    <ProductionTable title={t('source_report.by_segment')} heading={t('source_report.segment')} rows={segments} totals={totals}
                        rowKey={(row) => row.segment ?? '__none'}
                        rowLabel={(row) => (row.segment === null
                            ? <span className="text-zinc-500">{t('source_report.no_segment')}</span>
                            : <>{row.segment_name} <span className="font-mono text-zinc-500">({row.segment})</span></>)}
                        formatters={formatters} t={t} />
                )}
                <p className="text-[11px] text-zinc-500">{t('source_report.notes')}</p>
            </div>
        </AppLayout>
    );
}
