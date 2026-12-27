import React, { useState } from 'react';
import { Link, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, statusLabel, useI18n } from '../../i18n';

export default function CashAndAudit({ openShift, recentShifts, auditRuns, businessDate, canRunAudit = true, pendingDepartures = [] }) {
    const { t } = useI18n();
    // Night Audit cannot be undone, so it takes a second, explicit click that names the date.
    // The date is sent along and checked by the server, so a double submit cannot audit two days.
    const [confirmingAudit, setConfirmingAudit] = useState(false);
    const auditForm = useForm({ business_date: businessDate });
    const runAudit = () => auditForm.post('/night-audit/run', {
        preserveScroll: true,
        onFinish: () => setConfirmingAudit(false),
    });
    const openForm = useForm({ opening_cash_minor: 500000 });
    const closeForm = useForm({
        // The cashier types what they counted; a prefilled figure would hide a miscount.
        actual_cash_minor: '',
        notes: '',
    });

    const inputCls =
        'w-full px-3 py-1.5 rounded-md border border-line-strong bg-white text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

    return (
        <AppLayout title={t('cash_audit.title')}>
            <div className="space-y-5">
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    {/* {t('cash_audit.active_shift')} */}
                    <div className="bg-white rounded-lg border border-line p-5">
                        <div className="flex items-center justify-between mb-3">
                            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">
                                {t('cash_audit.active_shift')}
                            </h2>
                            <span className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md border text-[11px] font-medium ${
                                openShift
                                    ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                    : 'bg-zinc-100 text-zinc-600 border-zinc-200'
                            }`}>
                                <span className={`w-1.5 h-1.5 rounded-full ${openShift ? 'bg-emerald-500' : 'bg-zinc-400'}`} />
                                {statusLabel('shift', openShift ? 'open' : 'closed')}
                            </span>
                        </div>

                        {!openShift ? (
                            <form onSubmit={(e) => { e.preventDefault(); openForm.post('/cash-shifts/open'); }} className="space-y-3 text-xs">
                                <div>
                                    <label className="block text-[11px] text-zinc-500 mb-1">{t('cash_page.opening_drawer')}</label>
                                    <input
                                        type="number"
                                        min="0"
                                        value={openForm.data.opening_cash_minor}
                                        onChange={(e) => openForm.setData('opening_cash_minor', e.target.value)}
                                        className={`${inputCls} font-mono`}
                                        required
                                    />
                                </div>
                                <button type="submit" disabled={openForm.processing} className="px-4 py-2 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white font-medium">
                                    {t('cash_audit.open_shift')}
                                </button>
                            </form>
                        ) : (
                            <form onSubmit={(e) => { e.preventDefault(); closeForm.post(`/cash-shifts/${openShift.id}/close`); }} className="space-y-3 text-xs">
                                <div className="grid grid-cols-2 gap-3 p-3 rounded-md bg-surface-muted border border-line-soft">
                                    <div>
                                        <div className="text-[11px] text-zinc-500">{t('cash_page.opening_cash')}</div>
                                        <div className="font-mono font-semibold text-zinc-900 mt-0.5 tabular-nums">
                                            {formatMoney(openShift.opening_cash_minor)}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="text-[11px] text-zinc-500">{t('cash_page.expected_drawer')}</div>
                                        <div className="font-mono font-semibold text-emerald-700 mt-0.5 tabular-nums">
                                            {formatMoney(openShift.expected_cash_minor ?? openShift.opening_cash_minor)}
                                        </div>
                                        <div className="text-[11px] text-zinc-500 mt-0.5">
                                            {t('cash_page.cash_taken').replace(':amount', formatMoney(openShift.cash_collected_minor ?? 0))}
                                        </div>
                                    </div>
                                </div>
                                <div>
                                    <label className="block text-[11px] text-zinc-500 mb-1">{t('cash_page.actual_count')}</label>
                                    <input
                                        type="number"
                                        min="0"
                                        value={closeForm.data.actual_cash_minor}
                                        onChange={(e) => closeForm.setData('actual_cash_minor', e.target.value)}
                                        className={`${inputCls} font-mono`}
                                        required
                                    />
                                </div>
                                <input
                                    type="text"
                                    value={closeForm.data.notes}
                                    onChange={(e) => closeForm.setData('notes', e.target.value)}
                                    className={inputCls}
                                    placeholder={t('cash_page.notes_ph')}
                                />
                                <button type="submit" disabled={closeForm.processing} className="px-4 py-2 rounded-md bg-amber-600 hover:bg-amber-700 text-white font-medium">
                                    {t('cash_audit.close_shift')}
                                </button>
                            </form>
                        )}
                    </div>

                    {/* Night Audit Control: finance only; front desk uses this page for its cash drawer. */}
                    {canRunAudit && (
                        <>
                    <div className="bg-white rounded-lg border border-line p-5 flex flex-col justify-between">
                        <div>
                            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700 mb-2">
                                {t('cash_audit.night_audit')}
                            </h2>
                            <p className="text-xs text-zinc-600 leading-relaxed">
                                {t('cash_page.audit_hint')}
                            </p>
                        </div>
                        <div className="mt-5 pt-4 border-t border-line-soft space-y-3">
                            {auditForm.errors.business_date && (
                                <p className="text-xs text-rose-700">{auditForm.errors.business_date}</p>
                            )}
                            {/* Guests due to leave are still checked in: their rooms would look free
                                tonight, so the day waits until they are checked out. */}
                            {pendingDepartures.length > 0 && (
                                <div className="rounded-md border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900" role="status">
                                    <p className="font-medium">{t('cash_page.departures_pending')}</p>
                                    <ul className="mt-1.5 space-y-1">
                                        {pendingDepartures.map((stay) => (
                                            <li key={stay.id} className="flex flex-wrap items-center justify-between gap-2">
                                                <span>
                                                    <span className="font-mono">{stay.confirmation_code}</span> · {stay.guest_name} · {stay.check_out_date}
                                                </span>
                                                <Link href={`/reservations/${stay.id}/check-out`} className="text-[11px] font-medium underline hover:text-amber-700">
                                                    {t('cash_page.departures_check_out')}
                                                </Link>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                            {confirmingAudit ? (
                                <div className="space-y-3">
                                    <p className="text-xs text-zinc-700 leading-relaxed">
                                        {t('cash_audit.confirm_audit').replace(':date', businessDate)}
                                    </p>
                                    <div className="flex items-center justify-end gap-2">
                                        <button
                                            type="button"
                                            onClick={() => setConfirmingAudit(false)}
                                            disabled={auditForm.processing}
                                            className="px-3 py-2 rounded-md border border-line-strong text-xs font-medium text-zinc-700 hover:bg-zinc-50"
                                        >
                                            {t('cash_audit.cancel')}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={runAudit}
                                            disabled={auditForm.processing}
                                            className="px-4 py-2 rounded-md bg-zinc-900 hover:bg-zinc-800 disabled:opacity-60 text-white text-xs font-medium"
                                        >
                                            {t('cash_audit.confirm_run').replace(':date', businessDate)}
                                        </button>
                                    </div>
                                </div>
                            ) : (
                                <div className="flex items-center justify-between gap-3">
                                    <span className="text-[11px] text-zinc-500 font-mono">{t('cash_page.bd')} {businessDate}</span>
                                    <button
                                        type="button"
                                        onClick={() => setConfirmingAudit(true)}
                                        disabled={pendingDepartures.length > 0}
                                        className="px-4 py-2 rounded-md bg-zinc-900 hover:bg-zinc-800 disabled:opacity-50 text-white text-xs font-medium"
                                    >
                                        {t('cash_audit.run_audit')}
                                    </button>
                                </div>
                            )}
                        </div>
                    </div>
                        </>
                    )}
                </div>

                {/* History Tables */}
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    <div className="bg-white rounded-lg border border-line overflow-hidden">
                        <div className="px-4 py-3 border-b border-line-soft flex items-center justify-between">
                            <h3 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('cash_audit.shift_history')}</h3>
                            <span className="font-mono text-[11px] text-zinc-400 tabular-nums">{recentShifts.length} {t('cash_page.shifts')}</span>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-surface-muted border-b border-line-soft text-[11px] font-medium text-zinc-500">
                                    <tr>
                                        <th className="px-4 py-2">{t('cash_page.date')}</th>
                                        <th className="px-4 py-2">{t('cash_page.status')}</th>
                                        <th className="px-4 py-2 text-right">{t('cash_page.expected')}</th>
                                        <th className="px-4 py-2 text-right">{t('cash_page.variance')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-line-soft">
                                    {recentShifts.map((s) => (
                                        <tr key={s.id} className="hover:bg-surface-muted">
                                            <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-700 tabular-nums">{String(s.business_date).slice(0, 10)}</td>
                                            <td className="px-4 py-2.5">
                                                <span className={`px-2 py-0.5 rounded-md border text-[10px] font-medium ${
                                                    s.status === 'open'
                                                        ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                        : 'bg-zinc-100 text-zinc-600 border-zinc-200'
                                                }`}>
                                                    {statusLabel('shift', s.status)}
                                                </span>
                                            </td>
                                            <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-800">
                                                {s.expected_cash_minor !== null ? formatMoney(s.expected_cash_minor) : '-'}
                                            </td>
                                            <td className={`px-4 py-2.5 text-right font-mono tabular-nums font-medium ${
                                                Number(s.variance_minor || 0) < 0 ? 'text-rose-700' : 'text-emerald-700'
                                            }`}>
                                                {s.variance_minor !== null ? formatMoney(s.variance_minor) : '-'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {canRunAudit && (
                    <div className="bg-white rounded-lg border border-line overflow-hidden">
                        <div className="px-4 py-3 border-b border-line-soft flex items-center justify-between">
                            <h3 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('cash_audit.audit_history')}</h3>
                            <span className="font-mono text-[11px] text-zinc-400 tabular-nums">{auditRuns.length} {t('cash_page.runs')}</span>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-surface-muted border-b border-line-soft text-[11px] font-medium text-zinc-500">
                                    <tr>
                                        <th className="px-4 py-2">{t('cash_page.business_date')}</th>
                                        <th className="px-4 py-2 text-right">{t('cash_page.nights_posted')}</th>
                                        <th className="px-4 py-2 text-right">{t('cash_page.no_shows')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-line-soft">
                                    {auditRuns.length === 0 ? (
                                        <tr>
                                            <td colSpan="3" className="px-4 py-8 text-center text-zinc-400">
                                                {t('cash_page.no_audits')}
                                            </td>
                                        </tr>
                                    ) : (
                                        auditRuns.map((a) => (
                                            <tr key={a.id} className="hover:bg-surface-muted">
                                                <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-700 tabular-nums">{String(a.business_date).slice(0, 10)}</td>
                                                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-900">{a.room_nights_posted}</td>
                                                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-700">{a.no_shows_marked}</td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
