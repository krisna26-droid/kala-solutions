import React, { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';
import { TaskTypePill } from './Index';

const STATUS_CLS = {
    pending: 'bg-amber-50 text-amber-800 border-amber-200',
    in_progress: 'bg-sky-50 text-sky-800 border-sky-200',
    clean: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    inspected: 'bg-emerald-50 text-emerald-800 border-emerald-200',
};

function Stat({ label, value }) {
    return (
        <div className="bg-white rounded-lg border border-[#E7E5E0] px-4 py-3">
            <div className="text-[11px] text-zinc-500">{label}</div>
            <div className="text-xl font-semibold font-mono tabular-nums text-zinc-900">{value}</div>
        </div>
    );
}

/** C6.2: what was cleaned on a business day, by whom and when. */
export default function HousekeepingReport({ date, summary, rows }) {
    const { t } = useI18n();
    const [day, setDay] = useState(date);

    return (
        <AppLayout title={t('housekeeping.report_title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <form onSubmit={(e) => { e.preventDefault(); router.get('/housekeeping/report', { date: day }, { preserveState: true }); }}
                        className="flex items-end gap-2 text-xs">
                        <label className="space-y-1">
                            <span className="block text-[11px] font-medium text-zinc-500">{t('housekeeping.report_date')}</span>
                            <input type="date" required value={day} onChange={(e) => setDay(e.target.value)}
                                className="rounded-md border border-[#DCD9D0] bg-white px-2.5 py-1.5 text-xs font-mono focus:outline-none focus:border-zinc-900" />
                        </label>
                        <button type="submit" className="px-3 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800">{t('housekeeping.show')}</button>
                    </form>
                    <div className="flex items-center gap-2 text-xs">
                        <a href={`/housekeeping/report.csv?date=${encodeURIComponent(date)}`} className="px-3 py-1.5 rounded-md border border-[#DCD9D0] bg-white hover:bg-zinc-50 font-medium text-zinc-700">
                            {t('housekeeping.export_csv')}
                        </a>
                        <Link href="/housekeeping" className="px-3 py-1.5 rounded-md border border-[#DCD9D0] bg-white hover:bg-zinc-50 font-medium text-zinc-700">
                            {t('housekeeping.back_to_board')}
                        </Link>
                    </div>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <Stat label={t('housekeeping.total')} value={summary.total} />
                    <Stat label={t('housekeeping.done')} value={summary.done} />
                    <Stat label={t('housekeeping.open')} value={summary.open} />
                </div>

                <div className="grid grid-cols-1 lg:grid-cols-2 gap-3 text-xs">
                    <div className="bg-white rounded-lg border border-[#E7E5E0] p-4">
                        <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700 mb-2">{t('housekeeping.by_type')}</h2>
                        <ul className="space-y-1">
                            {Object.entries(summary.by_type).map(([type, count]) => (
                                <li key={type} className="flex items-center justify-between">
                                    <TaskTypePill type={type} t={t} />
                                    <span className="font-mono tabular-nums">{count}</span>
                                </li>
                            ))}
                        </ul>
                    </div>
                    <div className="bg-white rounded-lg border border-[#E7E5E0] p-4">
                        <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700 mb-2">{t('housekeeping.by_housekeeper')}</h2>
                        {summary.by_housekeeper.length === 0 ? (
                            <p className="text-zinc-500">{t('housekeeping.not_assigned')}</p>
                        ) : (
                            <table className="w-full text-left">
                                <thead className="text-[11px] text-zinc-500">
                                    <tr><th className="py-1">{t('housekeeping.col_assignee')}</th><th className="py-1 text-right">{t('housekeeping.assigned_count')}</th><th className="py-1 text-right">{t('housekeeping.done_count')}</th></tr>
                                </thead>
                                <tbody>
                                    {summary.by_housekeeper.map((h) => (
                                        <tr key={h.name}><td className="py-1">{h.name}</td><td className="py-1 text-right font-mono">{h.assigned}</td><td className="py-1 text-right font-mono">{h.done}</td></tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </div>
                </div>

                <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-x-auto">
                    {rows.length === 0 ? (
                        <p className="px-4 py-6 text-center text-xs text-zinc-500">{t('housekeeping.no_report_rows')}</p>
                    ) : (
                        <table className="w-full text-xs text-left">
                            <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                <tr>
                                    <th className="px-4 py-2.5">{t('housekeeping.col_room')}</th>
                                    <th className="px-4 py-2.5">{t('housekeeping.col_type')}</th>
                                    <th className="px-4 py-2.5">{t('housekeeping.col_task')}</th>
                                    <th className="px-4 py-2.5">{t('housekeeping.col_status')}</th>
                                    <th className="px-4 py-2.5">{t('housekeeping.col_assignee')}</th>
                                    <th className="px-4 py-2.5 text-right">{t('housekeeping.col_completed')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[#F1EFEA]">
                                {rows.map((r) => (
                                    <tr key={r.id}>
                                        <td className="px-4 py-2.5 font-mono font-semibold">{r.room_number}</td>
                                        <td className="px-4 py-2.5 text-zinc-600">{r.room_type}</td>
                                        <td className="px-4 py-2.5"><TaskTypePill type={r.task_type} t={t} /></td>
                                        <td className="px-4 py-2.5">
                                            <span className={`inline-flex px-2 py-0.5 rounded-md border text-[11px] font-medium ${STATUS_CLS[r.status] || STATUS_CLS.pending}`}>
                                                {t(`housekeeping.task_${r.status}`)}
                                            </span>
                                        </td>
                                        <td className="px-4 py-2.5">{r.assigned_to_name || <span className="text-zinc-400">{t('housekeeping.not_assigned')}</span>}</td>
                                        <td className="px-4 py-2.5 text-right font-mono tabular-nums">{r.completed_at || '-'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
