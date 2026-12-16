import React, { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, useI18n } from '../../i18n';

const card = 'bg-white rounded-lg border border-[#E7E5E0]';
const th = 'px-3 py-2 text-right font-medium whitespace-nowrap';
const td = 'px-3 py-2 text-right font-mono whitespace-nowrap';

const REVENUE_COLS = ['room', 'addon', 'discount', 'service_charge', 'tax', 'total'];
const RECEIVED = ['cash', 'edc', 'online'];
const REFUNDS = ['cash', 'edc', 'online', 'transfer'];

function Stat({ label, value }) {
    return (
        <div className={`${card} p-4`}>
            <div className="text-[11px] font-medium uppercase tracking-wider text-zinc-500">{label}</div>
            <div className="mt-1 text-lg font-semibold tabular-nums text-zinc-900">{value}</div>
        </div>
    );
}

function DayTable({ title, head, days, totals, cells, t }) {
    return (
        <section className={`${card} overflow-hidden`}>
            <h2 className="px-4 py-3 border-b border-[#ECEAE4] text-xs font-semibold uppercase tracking-wider text-zinc-700">{title}</h2>
            <div className="overflow-x-auto">
                <table className="w-full text-xs">
                    <thead className="bg-[#FAFAF8] text-[11px] text-zinc-500">
                        <tr>
                            <th className="px-3 py-2 text-left font-medium">{t('finance_report.date')}</th>
                            {head.map((h) => <th key={h} className={th}>{h}</th>)}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#F1EFEA] tabular-nums">
                        {days.map((day) => (
                            <tr key={day.date}>
                                <td className="px-3 py-2 font-mono text-zinc-700">{day.date}</td>
                                {cells(day).map((v, i) => <td key={i} className={`${td} text-zinc-900`}>{v}</td>)}
                            </tr>
                        ))}
                        <tr className="bg-[#FAFAF8] font-semibold">
                            <td className="px-3 py-2 text-zinc-900">{t('finance_report.total')}</td>
                            {cells(totals).map((v, i) => <td key={i} className={`${td} text-zinc-900`}>{v}</td>)}
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    );
}

export default function FinanceReport({ report, business_date: businessDate }) {
    const { t } = useI18n();
    const { errors = {} } = usePage().props;
    const [from, setFrom] = useState(report.from);
    const [to, setTo] = useState(report.to);
    const money = (v) => formatMoney(v, report.currency_code);
    const { totals } = report;
    const query = new URLSearchParams({ from: report.from, to: report.to }).toString();

    const apply = (e) => {
        e.preventDefault();
        router.get('/reports/finance', { from, to }, { preserveScroll: true });
    };

    return (
        <AppLayout title={t('finance_report.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-base font-semibold text-zinc-900">{t('finance_report.title')} · {report.property_name}</h1>
                        <p className="text-[11px] text-zinc-500">
                            {t('finance_report.subtitle').replace(':from', report.from).replace(':to', report.to)}
                        </p>
                    </div>
                    <form onSubmit={apply} className="flex flex-wrap items-center gap-2 text-xs text-zinc-600 print:hidden">
                        <label className="flex items-center gap-1">
                            {t('finance_report.from')}
                            <input type="date" value={from} max={to || businessDate} onChange={(e) => setFrom(e.target.value)}
                                className="rounded-md border border-[#DCD9D0] bg-white px-2 py-1.5 font-mono text-xs" />
                        </label>
                        <label className="flex items-center gap-1">
                            {t('finance_report.to')}
                            <input type="date" value={to} min={from} max={businessDate} onChange={(e) => setTo(e.target.value)}
                                className="rounded-md border border-[#DCD9D0] bg-white px-2 py-1.5 font-mono text-xs" />
                        </label>
                        <button type="submit" className="rounded-md bg-zinc-900 px-3 py-1.5 font-medium text-white hover:bg-zinc-800">
                            {t('finance_report.apply')}
                        </button>
                        <a href={`/reports/finance/export?${query}`} className="rounded-md border border-[#DCD9D0] bg-white px-3 py-1.5 font-medium text-zinc-700 hover:bg-zinc-50">
                            {t('finance_report.export')}
                        </a>
                        <button type="button" onClick={() => window.print()} className="rounded-md border border-[#DCD9D0] bg-white px-3 py-1.5 font-medium text-zinc-700 hover:bg-zinc-50">
                            {t('finance_report.print')}
                        </button>
                    </form>
                </div>
                {(errors.from || errors.to) && (
                    <p className="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{t('finance_report.invalid_range')}</p>
                )}

                <div className="grid grid-cols-2 lg:grid-cols-5 gap-3">
                    <Stat label={t('finance_report.revenue_total')} value={money(totals.revenue.total)} />
                    <Stat label={t('finance_report.taxable_base')} value={money(totals.taxable_base)} />
                    <Stat label={t('finance_report.service_charge')} value={money(totals.revenue.service_charge)} />
                    <Stat label={t('finance_report.tax')} value={money(totals.revenue.tax)} />
                    <Stat label={t('finance_report.net_in')} value={money(totals.payments.total)} />
                </div>

                <DayTable title={t('finance_report.revenue')} t={t} days={report.days} totals={totals}
                    head={[...REVENUE_COLS.map((k) => t(`finance_report.rev_${k}`)), t('finance_report.taxable_base')]}
                    cells={(row) => [...REVENUE_COLS.map((k) => money(row.revenue[k])), money(row.taxable_base)]} />

                <DayTable title={t('finance_report.money')} t={t} days={report.days} totals={totals}
                    head={[...RECEIVED.map((k) => t(`finance_report.recv_${k}`)), t('finance_report.refunds'), t('finance_report.net_in')]}
                    cells={(row) => [...RECEIVED.map((k) => money(row.received[k])), money(-row.refunds.total), money(row.payments.total)]} />

                <section className={`${card} p-4`}>
                    <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700 mb-3">{t('finance_report.refunds_by_method')}</h2>
                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                        {REFUNDS.map((k) => (
                            <div key={k} className="rounded-md border border-[#ECEAE4] bg-[#FAFAF8] px-3 py-2">
                                <div className="text-[11px] text-zinc-500">{t(`finance_report.refund_${k}`)}</div>
                                <div className="text-sm font-semibold tabular-nums text-zinc-900">{money(totals.refunds[k])}</div>
                            </div>
                        ))}
                    </div>
                </section>
                <p className="text-[11px] text-zinc-500">{t('finance_report.notes')}</p>
            </div>
        </AppLayout>
    );
}
