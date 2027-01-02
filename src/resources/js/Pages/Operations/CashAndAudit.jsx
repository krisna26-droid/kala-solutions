import React, { useState } from 'react';
import { Link, useForm } from '@inertiajs/react';
import { CalendarCheck, History, MoonStar, TriangleAlert, Wallet } from 'lucide-react';
import AppLayout from '../../Layouts/AppLayout';
import EmptyState from '../../Components/ui/EmptyState';
import Pill from '../../Components/ui/Pill';
import { formatDate } from '../../lib/dates';
import { formatMoney, statusLabel, useI18n } from '../../i18n';

const card = 'bg-white rounded-card border border-line';
const inputCls = 'w-full px-3 py-2 rounded-lg border border-line-strong bg-white text-[13px] text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[12px] text-zinc-500 mb-1';
const th = 'px-4 py-2.5 font-medium';

/** Clock time of a stored moment, in the staff's language and the browser's time zone. */
function timeOf(iso, locale) {
    if (!iso) return '';
    try {
        return new Intl.DateTimeFormat(locale === 'en' ? 'en-GB' : 'id-ID', { hour: '2-digit', minute: '2-digit' }).format(new Date(iso));
    } catch {
        return '';
    }
}

/** Counted minus expected: nothing for an empty count, "pas" for none, a sign and a tone otherwise. */
function Variance({ minor, t }) {
    if (minor === null || minor === undefined || minor === '') return <span className="text-zinc-400">-</span>;
    const value = Number(minor);
    if (value === 0) return <span className="font-medium text-emerald-700">{t('cash_v2.variance_none')}</span>;

    return (
        <span className={`tabular-nums font-semibold ${value < 0 ? 'text-rose-700' : 'text-amber-700'}`}>
            {value > 0 ? '+' : '-'}{formatMoney(Math.abs(value))}
        </span>
    );
}

function Stat({ label, value, hint, tone = 'text-zinc-900' }) {
    return (
        <div className="rounded-lg bg-surface-muted px-3 py-2.5 min-w-0">
            <div className="text-[12px] text-zinc-500">{label}</div>
            <div className={`mt-0.5 text-[15px] font-semibold tabular-nums ${tone}`}>{value}</div>
            {hint && <div className="text-[12px] text-zinc-500">{hint}</div>}
        </div>
    );
}

/**
 * The count that closes a drawer, with the difference shown live while the cashier types. The
 * count starts empty on purpose: a prefilled figure would hide a miscount.
 */
function CloseShiftForm({ shift, t, compact = false, onDone }) {
    const form = useForm({ actual_cash_minor: '', notes: '' });
    const expected = shift.expected_cash_minor ?? shift.opening_cash_minor;
    const counted = form.data.actual_cash_minor === '' ? null : Number(form.data.actual_cash_minor);
    const submit = (e) => {
        e.preventDefault();
        form.post(`/cash-shifts/${shift.id}/close`, { preserveScroll: true, onSuccess: () => onDone?.() });
    };

    return (
        <form onSubmit={submit} className={compact ? 'grid grid-cols-1 gap-2 sm:grid-cols-[12rem_minmax(0,1fr)_auto] items-end' : 'space-y-3'}>
            <div>
                <label htmlFor={`count_${shift.id}`} className={labelCls}>{t('cash_page.actual_count')}</label>
                <input id={`count_${shift.id}`} type="number" min="0" required value={form.data.actual_cash_minor}
                    onChange={(e) => form.setData('actual_cash_minor', e.target.value)} className={`${inputCls} tabular-nums`} />
            </div>
            <div>
                {compact && <label htmlFor={`notes_${shift.id}`} className={labelCls}>{t('cash_v2.notes')}</label>}
                <input id={`notes_${shift.id}`} type="text" maxLength={200} value={form.data.notes}
                    onChange={(e) => form.setData('notes', e.target.value)} className={inputCls}
                    placeholder={t('cash_page.notes_ph')} aria-label={t('cash_v2.notes')} />
            </div>
            <div className={compact ? '' : 'flex flex-wrap items-center justify-between gap-3'}>
                {!compact && (
                    <span className="text-[13px] text-zinc-600">
                        {t('cash_page.variance')}: <Variance minor={counted === null ? null : counted - expected} t={t} />
                    </span>
                )}
                <button type="submit" disabled={form.processing}
                    className="px-4 py-2 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-[13px] font-medium whitespace-nowrap disabled:opacity-50">
                    {t('cash_audit.close_shift')}
                </button>
            </div>
            {compact && counted !== null && (
                <p className="sm:col-span-3 text-[12px] text-zinc-600">{t('cash_page.variance')}: <Variance minor={counted - expected} t={t} /></p>
            )}
            {(form.errors.actual_cash_minor || form.errors.notes) && (
                <p className={`${compact ? 'sm:col-span-3 ' : ''}text-[12px] text-rose-600`} role="alert">{form.errors.actual_cash_minor || form.errors.notes}</p>
            )}
        </form>
    );
}

export default function CashAndAudit({ openShift, recentShifts, auditRuns, businessDate, canRunAudit = true, pendingDepartures = [] }) {
    const { t, locale } = useI18n();
    // Night Audit cannot be undone, so it takes a second, explicit click that names the date.
    // The date is sent along and checked by the server, so a double submit cannot audit two days.
    const [confirmingAudit, setConfirmingAudit] = useState(false);
    const [closingId, setClosingId] = useState(null);
    const auditForm = useForm({ business_date: businessDate });
    const runAudit = () => auditForm.post('/night-audit/run', {
        preserveScroll: true,
        onFinish: () => setConfirmingAudit(false),
    });
    const openForm = useForm({ opening_cash_minor: 500000 });
    const day = formatDate(businessDate, locale);
    const othersOpen = recentShifts.filter((s) => s.status === 'open' && s.id !== openShift?.id);

    return (
        <AppLayout title={t('cash_audit.title')}>
            <div className="space-y-4">
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 items-start">
                    <section className={`${card} p-5`}>
                        <div className="mb-4 flex flex-wrap items-center gap-2">
                            <Wallet aria-hidden="true" className="w-4 h-4 text-zinc-400" />
                            <h2 className="text-sm font-semibold text-zinc-900">{t('cash_audit.active_shift')}</h2>
                            <span className="ml-auto">
                                <Pill tone={openShift ? 'success' : 'neutral'}>{statusLabel('shift', openShift ? 'open' : 'closed')}</Pill>
                            </span>
                        </div>

                        {!openShift ? (
                            <form onSubmit={(e) => { e.preventDefault(); openForm.post('/cash-shifts/open'); }} className="space-y-3">
                                <p className="text-[13px] text-zinc-600 leading-relaxed">{t('cash_v2.no_shift_hint')}</p>
                                <div className="flex flex-wrap items-end gap-2">
                                    <div className="w-52">
                                        <label htmlFor="opening_cash" className={labelCls}>{t('cash_page.opening_drawer')}</label>
                                        <input id="opening_cash" type="number" min="0" required value={openForm.data.opening_cash_minor}
                                            onChange={(e) => openForm.setData('opening_cash_minor', e.target.value)} className={`${inputCls} tabular-nums`} />
                                    </div>
                                    <button type="submit" disabled={openForm.processing}
                                        className="px-4 py-2 rounded-lg bg-zinc-900 hover:bg-zinc-800 text-white text-[13px] font-medium disabled:opacity-50">
                                        {t('cash_audit.open_shift')}
                                    </button>
                                </div>
                                {openForm.errors.opening_cash_minor && <p className="text-[12px] text-rose-600" role="alert">{openForm.errors.opening_cash_minor}</p>}
                            </form>
                        ) : (
                            <div className="space-y-4">
                                <p className="text-[12px] text-zinc-500">
                                    {t('cash_v2.opened_at')
                                        .replace(':date', formatDate(openShift.business_date, locale))
                                        .replace(':time', timeOf(openShift.opened_at, locale))}
                                </p>
                                <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                    <Stat label={t('cash_page.opening_cash')} value={formatMoney(openShift.opening_cash_minor)} />
                                    <Stat label={t('cash_v2.cash_taken')} value={formatMoney(openShift.cash_collected_minor ?? 0)} />
                                    <Stat label={t('cash_page.expected_drawer')} value={formatMoney(openShift.expected_cash_minor ?? openShift.opening_cash_minor)} tone="text-emerald-700" />
                                </div>
                                <CloseShiftForm key={openShift.id} shift={openShift} t={t} />
                            </div>
                        )}
                    </section>

                    {/* Night Audit Control: finance only; front desk uses this page for its cash drawer. */}
                    {canRunAudit && (
                        <section className={`${card} p-5`}>
                            <div className="mb-3 flex flex-wrap items-center gap-2">
                                <MoonStar aria-hidden="true" className="w-4 h-4 text-zinc-400" />
                                <h2 className="text-sm font-semibold text-zinc-900">{t('cash_audit.night_audit')}</h2>
                                <span className="ml-auto text-[12px] text-zinc-500">
                                    {t('cash_page.business_date')}: <span className="tabular-nums font-medium text-zinc-800">{day}</span>
                                </span>
                            </div>
                            <p className="text-[13px] text-zinc-600 leading-relaxed">{t('cash_page.audit_hint')}</p>

                            <div className="mt-4 space-y-3 border-t border-line-soft pt-4">
                                {auditForm.errors.business_date && (
                                    <p className="text-[12px] text-rose-700" role="alert">{auditForm.errors.business_date}</p>
                                )}
                                {/* Guests due to leave are still checked in: their rooms would look free
                                    tonight, so the day waits until they are checked out. */}
                                {pendingDepartures.length > 0 && (
                                    <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-[13px] text-amber-900" role="status">
                                        <p className="flex items-start gap-2 font-medium">
                                            <TriangleAlert aria-hidden="true" className="w-4 h-4 mt-0.5 shrink-0" />
                                            {t('cash_page.departures_pending')}
                                        </p>
                                        <ul className="mt-2 divide-y divide-amber-200/70">
                                            {pendingDepartures.map((stay) => (
                                                <li key={stay.id} className="flex flex-wrap items-center justify-between gap-2 py-1.5">
                                                    <span className="min-w-0">
                                                        <span className="font-medium">{stay.guest_name}</span>
                                                        <span className="text-amber-800"> · <span className="tabular-nums">{stay.confirmation_code}</span> · {formatDate(stay.check_out_date, locale)}</span>
                                                    </span>
                                                    <Link href={`/reservations/${stay.id}/check-out`} className="text-[12px] font-semibold underline underline-offset-2 hover:text-amber-700">
                                                        {t('cash_page.departures_check_out')}
                                                    </Link>
                                                </li>
                                            ))}
                                        </ul>
                                    </div>
                                )}
                                {othersOpen.length > 0 && (
                                    <p className="text-[12px] text-amber-700">{t('cash_v2.others_open').replace(':count', String(othersOpen.length))}</p>
                                )}
                                {confirmingAudit ? (
                                    <div className="space-y-3 rounded-lg border border-line p-3">
                                        <p className="text-[13px] text-zinc-700 leading-relaxed">
                                            {t('cash_audit.confirm_audit').replace(':date', day)}
                                        </p>
                                        <div className="flex flex-wrap items-center justify-end gap-2">
                                            <button type="button" onClick={() => setConfirmingAudit(false)} disabled={auditForm.processing}
                                                className="px-3 py-2 rounded-lg border border-line-strong text-[13px] font-medium text-zinc-700 hover:bg-surface-hover">
                                                {t('cash_audit.cancel')}
                                            </button>
                                            <button type="button" onClick={runAudit} disabled={auditForm.processing}
                                                className="px-4 py-2 rounded-lg bg-zinc-900 hover:bg-zinc-800 disabled:opacity-60 text-white text-[13px] font-medium">
                                                {t('cash_audit.confirm_run').replace(':date', day)}
                                            </button>
                                        </div>
                                    </div>
                                ) : (
                                    <div className="flex justify-end">
                                        <button type="button" onClick={() => setConfirmingAudit(true)} disabled={pendingDepartures.length > 0}
                                            className="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-zinc-900 hover:bg-zinc-800 disabled:opacity-50 text-white text-[13px] font-medium">
                                            <CalendarCheck aria-hidden="true" className="w-4 h-4" />
                                            {t('cash_audit.run_audit')}
                                        </button>
                                    </div>
                                )}
                            </div>
                        </section>
                    )}
                </div>

                <section className={`${card} overflow-hidden`}>
                    <div className="px-5 py-3.5 border-b border-line-soft flex items-center gap-2">
                        <History aria-hidden="true" className="w-4 h-4 text-zinc-400" />
                        <h2 className="text-sm font-semibold text-zinc-900">{t('cash_audit.shift_history')}</h2>
                        <span className="ml-auto tabular-nums text-[12px] text-zinc-500">{recentShifts.length} {t('cash_page.shifts')}</span>
                    </div>
                    {recentShifts.length === 0 ? (
                        <div className="p-5"><EmptyState icon={Wallet} title={t('cash_v2.no_shifts')} /></div>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[46rem] text-[13px] text-left">
                                <thead className="border-b border-line-soft text-[12px] text-zinc-500">
                                    <tr>
                                        <th className={th}>{t('cash_page.date')}</th>
                                        <th className={th}>{t('cash_v2.cashier')}</th>
                                        <th className={th}>{t('cash_page.status')}</th>
                                        <th className={`${th} text-right`}>{t('cash_page.opening_cash')}</th>
                                        <th className={`${th} text-right`}>{t('cash_page.expected')}</th>
                                        <th className={`${th} text-right`}>{t('cash_v2.counted')}</th>
                                        <th className={`${th} text-right`}>{t('cash_page.variance')}</th>
                                        <th className={th}><span className="sr-only">{t('cash_v2.actions')}</span></th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-line-soft">
                                    {recentShifts.map((s) => (
                                        <React.Fragment key={s.id}>
                                            <tr className="hover:bg-surface-muted/60 align-top">
                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    <div className="tabular-nums text-zinc-900">{formatDate(s.business_date, locale)}</div>
                                                    <div className="text-[12px] text-zinc-500 tabular-nums">
                                                        {timeOf(s.opened_at, locale)}{s.closed_at ? ` – ${timeOf(s.closed_at, locale)}` : ''}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3 text-zinc-800">
                                                    {s.cashier_name ?? '-'}
                                                    {s.notes && <div className="text-[12px] text-zinc-500 max-w-[16rem] break-words">{s.notes}</div>}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <Pill tone={s.status === 'open' ? 'success' : 'neutral'}>{statusLabel('shift', s.status)}</Pill>
                                                </td>
                                                <td className="px-4 py-3 text-right tabular-nums text-zinc-700">{formatMoney(s.opening_cash_minor)}</td>
                                                <td className="px-4 py-3 text-right tabular-nums text-zinc-800">
                                                    {s.expected_cash_minor !== null ? formatMoney(s.expected_cash_minor) : '-'}
                                                </td>
                                                <td className="px-4 py-3 text-right tabular-nums text-zinc-800">
                                                    {s.actual_cash_minor !== null ? formatMoney(s.actual_cash_minor) : '-'}
                                                </td>
                                                <td className="px-4 py-3 text-right"><Variance minor={s.variance_minor} t={t} /></td>
                                                <td className="px-4 py-3 text-right">
                                                    {s.can_close && s.id !== openShift?.id && (
                                                        <button type="button" onClick={() => setClosingId(closingId === s.id ? null : s.id)}
                                                            className="px-3 py-1.5 rounded-lg border border-line-strong bg-white hover:bg-surface-hover text-[12px] font-medium text-zinc-700 whitespace-nowrap">
                                                            {closingId === s.id ? t('cash_audit.cancel') : t('cash_v2.close_for')}
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                            {closingId === s.id && (
                                                <tr className="bg-surface-muted/60">
                                                    <td colSpan={8} className="px-4 py-3">
                                                        <p className="mb-2 text-[12px] text-zinc-600">
                                                            {t('cash_v2.close_for_hint').replace(':name', s.cashier_name ?? '-')}
                                                        </p>
                                                        <CloseShiftForm shift={s} t={t} compact onDone={() => setClosingId(null)} />
                                                    </td>
                                                </tr>
                                            )}
                                        </React.Fragment>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                {canRunAudit && (
                    <section className={`${card} overflow-hidden`}>
                        <div className="px-5 py-3.5 border-b border-line-soft flex items-center gap-2">
                            <MoonStar aria-hidden="true" className="w-4 h-4 text-zinc-400" />
                            <h2 className="text-sm font-semibold text-zinc-900">{t('cash_audit.audit_history')}</h2>
                            <span className="ml-auto tabular-nums text-[12px] text-zinc-500">{auditRuns.length} {t('cash_page.runs')}</span>
                        </div>
                        {auditRuns.length === 0 ? (
                            <div className="p-5"><EmptyState icon={MoonStar} title={t('cash_page.no_audits')} /></div>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[38rem] text-[13px] text-left">
                                    <thead className="border-b border-line-soft text-[12px] text-zinc-500">
                                        <tr>
                                            <th className={th}>{t('cash_page.business_date')}</th>
                                            <th className={th}>{t('cash_v2.run_by')}</th>
                                            <th className={th}>{t('cash_v2.mode')}</th>
                                            <th className={`${th} text-right`}>{t('cash_page.nights_posted')}</th>
                                            <th className={`${th} text-right`}>{t('cash_page.no_shows')}</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-line-soft">
                                        {auditRuns.map((a) => (
                                            <tr key={a.id} className="hover:bg-surface-muted/60">
                                                <td className="px-4 py-3 whitespace-nowrap">
                                                    <div className="tabular-nums text-zinc-900">{formatDate(a.business_date, locale)}</div>
                                                    {a.completed_at && <div className="text-[12px] text-zinc-500 tabular-nums">{t('cash_v2.done_at').replace(':time', timeOf(a.completed_at, locale))}</div>}
                                                </td>
                                                <td className="px-4 py-3 text-zinc-800">{a.run_by_name ?? t('cash_v2.system')}</td>
                                                <td className="px-4 py-3">
                                                    <Pill tone={a.mode === 'manual' ? 'neutral' : 'info'}>
                                                        {a.mode === 'manual' ? t('cash_v2.mode_manual') : t('cash_v2.mode_auto')}
                                                    </Pill>
                                                </td>
                                                <td className="px-4 py-3 text-right tabular-nums font-medium text-zinc-900">{a.room_nights_posted}</td>
                                                <td className={`px-4 py-3 text-right tabular-nums ${a.no_shows_marked > 0 ? 'font-medium text-amber-700' : 'text-zinc-500'}`}>{a.no_shows_marked}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
