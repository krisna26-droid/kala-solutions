import React from 'react';
import { router } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, useI18n } from '../../i18n';

const card = 'bg-white rounded-lg border border-line';
const REVENUE = ['room', 'addon', 'discount', 'service_charge', 'tax'];
const METHODS = ['cash', 'edc', 'online', 'transfer', 'ota'];

function Kpi({ label, today, lastWeek, mtd, format }) {
    const delta = lastWeek === 0 ? null : ((today - lastWeek) / Math.abs(lastWeek)) * 100;
    return (
        <div className={`${card} p-4`}>
            <div className="text-[11px] font-medium uppercase tracking-wider text-zinc-500">{label}</div>
            <div className="mt-1 text-xl font-semibold tabular-nums text-zinc-900">{format(today)}</div>
            <div className="mt-1 flex flex-wrap gap-x-3 text-[11px] text-zinc-500 tabular-nums">
                <span>
                    {format(lastWeek)}
                    {delta !== null && (
                        <span className={`ml-1 ${delta >= 0 ? 'text-emerald-700' : 'text-rose-700'}`}>{delta >= 0 ? '▲' : '▼'} {Math.abs(delta).toFixed(1)}%</span>
                    )}
                </span>
                <span>MTD {format(mtd)}</span>
            </div>
        </div>
    );
}

function Table({ title, rows, total, t }) {
    return (
        <section className={`${card} overflow-hidden`}>
            <h2 className="px-4 py-3 border-b border-line-soft text-xs font-semibold uppercase tracking-wider text-zinc-700">{title}</h2>
            <table className="w-full text-xs">
                <thead className="bg-surface-muted text-[11px] text-zinc-500">
                    <tr>
                        <th className="px-4 py-2 text-left font-medium" />
                        <th className="px-4 py-2 text-right font-medium">{t('manager_report.col_today')}</th>
                        <th className="px-4 py-2 text-right font-medium">{t('manager_report.col_last_week')}</th>
                        <th className="px-4 py-2 text-right font-medium">{t('manager_report.col_mtd')}</th>
                    </tr>
                </thead>
                <tbody className="divide-y divide-line-soft tabular-nums">
                    {rows.map(([label, a, b, c]) => (
                        <tr key={label}>
                            <td className="px-4 py-2 text-zinc-700">{label}</td>
                            <td className="px-4 py-2 text-right font-mono text-zinc-900">{a}</td>
                            <td className="px-4 py-2 text-right font-mono text-zinc-500">{b}</td>
                            <td className="px-4 py-2 text-right font-mono text-zinc-500">{c}</td>
                        </tr>
                    ))}
                    <tr className="bg-surface-muted font-semibold">
                        <td className="px-4 py-2 text-zinc-900">{t('manager_report.total')}</td>
                        {total.map((v, i) => <td key={i} className="px-4 py-2 text-right font-mono text-zinc-900">{v}</td>)}
                    </tr>
                </tbody>
            </table>
        </section>
    );
}

export default function ManagerReport({ report, business_date: businessDate }) {
    const { t } = useI18n();
    const { today, last_week: lastWeek, mtd, movements } = report;
    const money = (v) => formatMoney(v, report.currency_code);
    const pct = (v) => `${Number(v).toFixed(2)}%`;
    const pick = (field, key) => [today[field][key], lastWeek[field][key], mtd[field][key]].map(money);

    return (
        <AppLayout title={t('manager_report.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-base font-semibold text-zinc-900">{t('manager_report.title')} · {report.property_name}</h1>
                        <p className="text-[11px] text-zinc-500">
                            {t('manager_report.subtitle').replace(':date', report.date).replace(':last_week', lastWeek.date).replace(':from', mtd.from)}
                        </p>
                    </div>
                    <label className="flex items-center gap-2 text-xs text-zinc-600">
                        {t('manager_report.date')}
                        <input type="date" value={report.date} max={businessDate}
                            onChange={(e) => e.target.value && router.get('/reports/manager', { date: e.target.value }, { preserveScroll: true })}
                            className="rounded-md border border-line-strong bg-white px-2 py-1.5 font-mono text-xs" />
                        <button type="button" onClick={() => window.print()} className="rounded-md border border-line-strong bg-white px-3 py-1.5 font-medium text-zinc-700 hover:bg-zinc-50 print:hidden">
                            {t('manager_report.print')}
                        </button>
                    </label>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <Kpi label={t('manager_report.occupancy')} today={today.occupancy_pct} lastWeek={lastWeek.occupancy_pct} mtd={mtd.occupancy_pct} format={pct} />
                    <Kpi label="ADR" today={today.adr_minor} lastWeek={lastWeek.adr_minor} mtd={mtd.adr_minor} format={money} />
                    <Kpi label="RevPAR" today={today.revpar_minor} lastWeek={lastWeek.revpar_minor} mtd={mtd.revpar_minor} format={money} />
                </div>
                <p className="text-[11px] text-zinc-500">
                    {t('manager_report.rooms_line')
                        .replace(':occupied', today.occupied_rooms).replace(':available', today.available_rooms).replace(':ooo', today.ooo_rooms)}
                </p>

                <div className="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start">
                    <Table title={t('manager_report.revenue')} t={t}
                        rows={REVENUE.map((k) => [t(`manager_report.rev_${k}`), ...pick('revenue', k)])}
                        total={pick('revenue', 'total')} />
                    <Table title={t('manager_report.payments')} t={t}
                        rows={METHODS.map((k) => [t(`manager_report.pay_${k}`), ...pick('payments', k)])}
                        total={pick('payments', 'total')} />
                </div>

                <section className={`${card} p-4`}>
                    <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700 mb-3">{t('manager_report.movements')}</h2>
                    <div className="grid grid-cols-2 sm:grid-cols-5 gap-3">
                        {['arrivals', 'departures', 'in_house', 'no_show', 'cancelled_arrivals'].map((k) => (
                            <div key={k} className="rounded-md border border-line-soft bg-surface-muted px-3 py-2">
                                <div className="text-[11px] text-zinc-500">{t(`manager_report.mov_${k}`)}</div>
                                <div className="text-lg font-semibold tabular-nums text-zinc-900">{movements[k]}</div>
                            </div>
                        ))}
                    </div>
                </section>
                <p className="text-[11px] text-zinc-500">{t('manager_report.notes')}</p>
            </div>
        </AppLayout>
    );
}
