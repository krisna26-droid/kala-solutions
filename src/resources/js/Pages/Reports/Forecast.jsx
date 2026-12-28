import React, { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, useI18n } from '../../i18n';

const card = 'bg-white rounded-lg border border-line';
const th = 'px-3 py-2 text-right font-medium whitespace-nowrap';
const td = 'px-3 py-2 text-right font-mono tabular-nums whitespace-nowrap';

function Stat({ label, value, hint }) {
    return (
        <div className={`${card} p-4`}>
            <div className="text-[12px] font-medium uppercase tracking-wider text-zinc-500">{label}</div>
            <div className="mt-1 text-lg font-semibold tabular-nums text-zinc-900">{value}</div>
            {hint && <div className="mt-0.5 text-[12px] text-zinc-500">{hint}</div>}
        </div>
    );
}

function OccupancyBar({ pct }) {
    const width = Math.max(0, Math.min(100, Number(pct)));
    const tone = width >= 85 ? 'bg-emerald-600' : width >= 50 ? 'bg-emerald-400' : 'bg-zinc-300';
    return (
        <div className="flex items-center justify-end gap-2">
            <div className="h-1.5 w-16 rounded-full bg-line-soft overflow-hidden print:hidden">
                <div className={`h-full ${tone}`} style={{ width: `${width}%` }} />
            </div>
            <span className="w-14 text-right">{Number(pct).toFixed(2)}%</span>
        </div>
    );
}

export default function ForecastReport({ report, business_date: businessDate }) {
    const { t } = useI18n();
    const { errors = {} } = usePage().props;
    const [from, setFrom] = useState(report.from);
    const [to, setTo] = useState(report.to);
    const money = (v) => formatMoney(v, report.currency_code);
    const { totals } = report;
    const query = new URLSearchParams({ from: report.from, to: report.to }).toString();

    const apply = (e) => {
        e.preventDefault();
        router.get('/reports/forecast', { from, to }, { preserveScroll: true });
    };

    return (
        <AppLayout title={t('forecast_report.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-base font-semibold text-zinc-900">{t('forecast_report.title')} · {report.property_name}</h1>
                        <p className="text-[12px] text-zinc-500">
                            {t('forecast_report.subtitle').replace(':from', report.from).replace(':to', report.to)}
                        </p>
                    </div>
                    <form onSubmit={apply} className="flex flex-wrap items-center gap-2 text-xs text-zinc-600 print:hidden">
                        <label className="flex items-center gap-1">
                            {t('forecast_report.from')}
                            <input type="date" value={from} min={businessDate} max={to} onChange={(e) => setFrom(e.target.value)}
                                className="rounded-md border border-line-strong bg-white px-2 py-1.5 font-mono text-xs" />
                        </label>
                        <label className="flex items-center gap-1">
                            {t('forecast_report.to')}
                            <input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)}
                                className="rounded-md border border-line-strong bg-white px-2 py-1.5 font-mono text-xs" />
                        </label>
                        <button type="submit" className="rounded-md bg-zinc-900 px-3 py-1.5 font-medium text-white hover:bg-zinc-800">
                            {t('forecast_report.apply')}
                        </button>
                        <a href={`/reports/forecast/export?${query}`} className="rounded-md border border-line-strong bg-white px-3 py-1.5 font-medium text-zinc-700 hover:bg-zinc-50">
                            {t('forecast_report.export')}
                        </a>
                        <button type="button" onClick={() => window.print()} className="rounded-md border border-line-strong bg-white px-3 py-1.5 font-medium text-zinc-700 hover:bg-zinc-50">
                            {t('forecast_report.print')}
                        </button>
                    </form>
                </div>
                {(errors.from || errors.to) && (
                    <p className="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{t('forecast_report.invalid_range')}</p>
                )}

                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                    <Stat label={t('forecast_report.occupancy')} value={`${Number(totals.occupancy_pct).toFixed(2)}%`}
                        hint={t('forecast_report.nights_line').replace(':sold', totals.sold_room_nights).replace(':available', totals.available_room_nights)} />
                    <Stat label={t('forecast_report.left_to_sell')} value={totals.left_to_sell} hint={t('forecast_report.left_hint')} />
                    <Stat label={t('forecast_report.revenue')} value={money(totals.room_revenue_minor)} hint={t('forecast_report.revenue_hint')} />
                    <Stat label="ADR" value={money(totals.adr_minor)} hint={t('forecast_report.adr_hint')} />
                </div>
                {totals.unpriced_nights > 0 && (
                    <p className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        {t('forecast_report.unpriced').replace(':count', totals.unpriced_nights)}
                    </p>
                )}

                <section className={`${card} overflow-hidden`}>
                    <h2 className="px-4 py-3 border-b border-line-soft text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('forecast_report.by_night')}</h2>
                    <div className="overflow-x-auto">
                        <table className="w-full text-xs">
                            <thead className="bg-surface-muted text-[12px] text-zinc-500">
                                <tr>
                                    <th className="px-3 py-2 text-left font-medium">{t('forecast_report.date')}</th>
                                    <th className={th}>{t('forecast_report.available')}</th>
                                    <th className={th}>{t('forecast_report.ooo')}</th>
                                    <th className={th}>{t('forecast_report.sold')}</th>
                                    <th className={th}>{t('forecast_report.left_to_sell')}</th>
                                    <th className={th}>{t('forecast_report.occupancy')}</th>
                                    <th className={th}>{t('forecast_report.arrivals')}</th>
                                    <th className={th}>{t('forecast_report.departures')}</th>
                                    <th className={th}>{t('forecast_report.revenue')}</th>
                                    <th className={th}>ADR</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-line-soft tabular-nums">
                                {report.days.map((day) => (
                                    <tr key={day.date} className={day.date === businessDate ? 'bg-surface-muted' : ''}>
                                        <td className="px-3 py-2 font-mono text-zinc-700 whitespace-nowrap">{day.date}</td>
                                        <td className={`${td} text-zinc-700`}>{day.available_rooms}</td>
                                        <td className={`${td} ${day.ooo_rooms > 0 ? 'text-rose-700' : 'text-zinc-400'}`}>{day.ooo_rooms}</td>
                                        <td className={`${td} text-zinc-900`}>{day.sold_rooms}</td>
                                        <td className={`${td} text-zinc-700`}>{day.left_to_sell}</td>
                                        <td className={`${td} text-zinc-900`}><OccupancyBar pct={day.occupancy_pct} /></td>
                                        <td className={`${td} text-zinc-700`}>{day.arrivals}</td>
                                        <td className={`${td} text-zinc-700`}>{day.departures}</td>
                                        <td className={`${td} text-zinc-900`}>{money(day.room_revenue_minor)}</td>
                                        <td className={`${td} text-zinc-700`}>{money(day.adr_minor)}</td>
                                    </tr>
                                ))}
                                <tr className="bg-surface-muted font-semibold">
                                    <td className="px-3 py-2 text-zinc-900">{t('forecast_report.total')}</td>
                                    <td className={td}>{totals.available_room_nights}</td>
                                    <td className={td}>{totals.ooo_room_nights}</td>
                                    <td className={td}>{totals.sold_room_nights}</td>
                                    <td className={td}>{totals.left_to_sell}</td>
                                    <td className={td}><OccupancyBar pct={totals.occupancy_pct} /></td>
                                    <td className={td}>{totals.arrivals}</td>
                                    <td className={td}>{totals.departures}</td>
                                    <td className={td}>{money(totals.room_revenue_minor)}</td>
                                    <td className={td}>{money(totals.adr_minor)}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section className={`${card} overflow-hidden`}>
                    <h2 className="px-4 py-3 border-b border-line-soft text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('forecast_report.by_room_type')}</h2>
                    <table className="w-full text-xs">
                        <thead className="bg-surface-muted text-[12px] text-zinc-500">
                            <tr>
                                <th className="px-3 py-2 text-left font-medium">{t('forecast_report.room_type')}</th>
                                <th className={th}>{t('forecast_report.available_nights')}</th>
                                <th className={th}>{t('forecast_report.sold_nights')}</th>
                                <th className={th}>{t('forecast_report.occupancy')}</th>
                                <th className={th}>{t('forecast_report.revenue')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line-soft tabular-nums">
                            {report.by_room_type.map((type) => (
                                <tr key={type.room_type_id}>
                                    <td className="px-3 py-2 text-zinc-800">{type.name}</td>
                                    <td className={`${td} text-zinc-700`}>{type.available_room_nights}</td>
                                    <td className={`${td} text-zinc-900`}>{type.sold_room_nights}</td>
                                    <td className={`${td} text-zinc-900`}><OccupancyBar pct={type.occupancy_pct} /></td>
                                    <td className={`${td} text-zinc-900`}>{money(type.room_revenue_minor)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </section>
                <p className="text-[12px] text-zinc-500">{t('forecast_report.notes')}</p>
            </div>
        </AppLayout>
    );
}
