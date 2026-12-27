import React, { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, useI18n } from '../../i18n';

const card = 'bg-white rounded-lg border border-line';
const th = 'px-3 py-2 text-right font-medium whitespace-nowrap';
const td = 'px-3 py-2 text-right font-mono whitespace-nowrap';

const REVENUE_COLS = ['room', 'addon', 'discount', 'service_charge', 'tax', 'total'];
const RECEIVED = ['cash', 'edc', 'online', 'transfer', 'ota'];
const REFUNDS = ['cash', 'edc', 'online', 'transfer'];
const METHODS = ['cash', 'edc', 'online', 'transfer', 'ota'];
const KIND_STYLE = { payment: 'text-emerald-700', refund: 'text-amber-700', reversal: 'text-rose-700' };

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
            <h2 className="px-4 py-3 border-b border-line-soft text-xs font-semibold uppercase tracking-wider text-zinc-700">{title}</h2>
            <div className="overflow-x-auto">
                <table className="w-full text-xs">
                    <thead className="bg-surface-muted text-[11px] text-zinc-500">
                        <tr>
                            <th className="px-3 py-2 text-left font-medium">{t('finance_report.date')}</th>
                            {head.map((h) => <th key={h} className={th}>{h}</th>)}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-line-soft tabular-nums">
                        {days.map((day) => (
                            <tr key={day.date}>
                                <td className="px-3 py-2 font-mono text-zinc-700">{day.date}</td>
                                {cells(day).map((v, i) => <td key={i} className={`${td} text-zinc-900`}>{v}</td>)}
                            </tr>
                        ))}
                        <tr className="bg-surface-muted font-semibold">
                            <td className="px-3 py-2 text-zinc-900">{t('finance_report.total')}</td>
                            {cells(totals).map((v, i) => <td key={i} className={`${td} text-zinc-900`}>{v}</td>)}
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    );
}

export default function FinanceReport({ report, transactions = [], method = null, business_date: businessDate }) {
    const { t } = useI18n();
    const { errors = {} } = usePage().props;
    const [from, setFrom] = useState(report.from);
    const [to, setTo] = useState(report.to);
    const [chosenMethod, setChosenMethod] = useState(method ?? '');
    const money = (v) => formatMoney(v, report.currency_code);
    const { totals } = report;
    const query = new URLSearchParams({ from: report.from, to: report.to }).toString();
    const paymentsQuery = new URLSearchParams({ from: report.from, to: report.to, ...(method ? { method } : {}) }).toString();
    const listTotal = transactions.reduce((sum, row) => sum + row.amount_minor, 0);

    const apply = (e) => {
        e.preventDefault();
        router.get('/reports/finance', { from, to, ...(chosenMethod ? { method: chosenMethod } : {}) }, { preserveScroll: true });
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
                                className="rounded-md border border-line-strong bg-white px-2 py-1.5 font-mono text-xs" />
                        </label>
                        <label className="flex items-center gap-1">
                            {t('finance_report.to')}
                            <input type="date" value={to} min={from} max={businessDate} onChange={(e) => setTo(e.target.value)}
                                className="rounded-md border border-line-strong bg-white px-2 py-1.5 font-mono text-xs" />
                        </label>
                        <label className="flex items-center gap-1">
                            {t('finance_report.method')}
                            <select value={chosenMethod} onChange={(e) => setChosenMethod(e.target.value)}
                                className="rounded-md border border-line-strong bg-white px-2 py-1.5 text-xs">
                                <option value="">{t('finance_report.all_methods')}</option>
                                {METHODS.map((k) => <option key={k} value={k}>{t(`finance_report.method_${k}`)}</option>)}
                            </select>
                        </label>
                        <button type="submit" className="rounded-md bg-zinc-900 px-3 py-1.5 font-medium text-white hover:bg-zinc-800">
                            {t('finance_report.apply')}
                        </button>
                        <a href={`/reports/finance/export?${query}`} className="rounded-md border border-line-strong bg-white px-3 py-1.5 font-medium text-zinc-700 hover:bg-zinc-50">
                            {t('finance_report.export')}
                        </a>
                        <button type="button" onClick={() => window.print()} className="rounded-md border border-line-strong bg-white px-3 py-1.5 font-medium text-zinc-700 hover:bg-zinc-50">
                            {t('finance_report.print')}
                        </button>
                    </form>
                </div>
                {(errors.from || errors.to || errors.method) && (
                    <p className="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{t('finance_report.invalid_range')}</p>
                )}

                <div className="grid grid-cols-2 lg:grid-cols-6 gap-3">
                    <Stat label={t('finance_report.revenue_total')} value={money(totals.revenue.total)} />
                    <Stat label={t('finance_report.taxable_base')} value={money(totals.taxable_base)} />
                    <Stat label={t('finance_report.service_charge')} value={money(totals.revenue.service_charge)} />
                    <Stat label={t('finance_report.tax')} value={money(totals.revenue.tax)} />
                    <Stat label={t('finance_report.write_offs')} value={money(totals.write_offs ?? 0)} />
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
                            <div key={k} className="rounded-md border border-line-soft bg-surface-muted px-3 py-2">
                                <div className="text-[11px] text-zinc-500">{t(`finance_report.refund_${k}`)}</div>
                                <div className="text-sm font-semibold tabular-nums text-zinc-900">{money(totals.refunds[k])}</div>
                            </div>
                        ))}
                    </div>
                </section>
                <section className={`${card} overflow-hidden`}>
                    <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 border-b border-line-soft">
                        <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">
                            {t('finance_report.transactions')}
                            {method && <span className="ml-2 normal-case font-normal text-zinc-500">· {t(`finance_report.method_${method}`)}</span>}
                        </h2>
                        <a href={`/reports/finance/payments/export?${paymentsQuery}`} className="rounded-md border border-line-strong bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 hover:bg-zinc-50 print:hidden">
                            {t('finance_report.export_payments')}
                        </a>
                    </div>
                    {transactions.length === 0 ? (
                        <p className="px-4 py-6 text-center text-xs text-zinc-500">{t('finance_report.no_transactions')}</p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-xs">
                                <thead className="bg-surface-muted text-[11px] text-zinc-500">
                                    <tr>
                                        <th className="px-3 py-2 text-left font-medium">{t('finance_report.date')}</th>
                                        <th className="px-3 py-2 text-left font-medium">{t('finance_report.posted_at')}</th>
                                        <th className="px-3 py-2 text-left font-medium">{t('finance_report.method')}</th>
                                        <th className="px-3 py-2 text-left font-medium">{t('finance_report.kind')}</th>
                                        <th className={th}>{t('finance_report.amount')}</th>
                                        <th className="px-3 py-2 text-left font-medium">{t('finance_report.folio')}</th>
                                        <th className="px-3 py-2 text-left font-medium">{t('finance_report.guest')}</th>
                                        <th className="px-3 py-2 text-left font-medium">{t('finance_report.posted_by')}</th>
                                        <th className="px-3 py-2 text-left font-medium">{t('finance_report.description')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-line-soft tabular-nums">
                                    {transactions.map((row) => (
                                        <tr key={row.id}>
                                            <td className="px-3 py-2 font-mono text-zinc-700 whitespace-nowrap">{row.business_date}</td>
                                            <td className="px-3 py-2 font-mono text-zinc-500 whitespace-nowrap">{row.posted_at ?? '—'}</td>
                                            <td className="px-3 py-2 text-zinc-700 whitespace-nowrap">{t(`finance_report.method_${row.method}`)}</td>
                                            <td className={`px-3 py-2 whitespace-nowrap ${KIND_STYLE[row.kind] ?? 'text-zinc-700'}`}>{t(`finance_report.kind_${row.kind}`)}</td>
                                            <td className={`${td} text-zinc-900`}>{money(row.amount_minor)}</td>
                                            <td className="px-3 py-2 font-mono whitespace-nowrap">
                                                {row.folio_id ? (
                                                    <Link href={`/folios/${row.folio_id}`} className="text-zinc-900 underline decoration-zinc-300 hover:decoration-zinc-900">{row.folio_number}</Link>
                                                ) : '—'}
                                                {row.confirmation_code && <div className="text-[10px] text-zinc-500">{row.confirmation_code}</div>}
                                            </td>
                                            <td className="px-3 py-2 text-zinc-700">{row.guest_name ?? (row.house_account ? `${t('house_accounts.account')}: ${row.house_account}` : '—')}</td>
                                            <td className="px-3 py-2 text-zinc-500 whitespace-nowrap">{row.posted_by ?? t('finance_report.system')}</td>
                                            <td className="px-3 py-2 text-zinc-500 max-w-[16rem] truncate" title={row.description}>{row.description}</td>
                                        </tr>
                                    ))}
                                    <tr className="bg-surface-muted font-semibold">
                                        <td className="px-3 py-2 text-zinc-900" colSpan={4}>{t('finance_report.total')}</td>
                                        <td className={`${td} text-zinc-900`}>{money(listTotal)}</td>
                                        <td colSpan={4} />
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <p className="text-[11px] text-zinc-500">{t('finance_report.notes')}</p>
            </div>
        </AppLayout>
    );
}
