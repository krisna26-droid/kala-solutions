import React from 'react';
import { Link } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import ReservationStatus from '../../Components/ReservationStatus';
import { useI18n } from '../../i18n';

const card = 'bg-white rounded-lg border border-line';
const th = 'px-4 py-2.5 text-right font-medium';
const td = 'px-4 py-2 text-right font-mono tabular-nums';

export default function AllotmentShow({ businessDate, allotment, nights = [], reservations = [] }) {
    const { t } = useI18n();
    const summary = t('allotments.summary')
        .replace(':rooms', allotment.rooms)
        .replace(':start', allotment.start_date)
        .replace(':end', allotment.end_date)
        .replace(':days', allotment.release_days);

    return (
        <AppLayout title={`${t('allotments.title')} · ${allotment.code}`}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-base font-semibold text-zinc-900">
                            <span className="font-mono">{allotment.code}</span> · {allotment.name}
                            {!allotment.is_active && <span className="ml-2 px-2 py-0.5 rounded-md border bg-zinc-100 text-zinc-600 border-zinc-200 text-[12px] font-medium">{t('rates.inactive')}</span>}
                        </h1>
                        <p className="text-[12px] text-zinc-500">{allotment.room_type_name} · {summary}</p>
                        {allotment.notes && <p className="mt-1 text-[12px] text-zinc-600">{allotment.notes}</p>}
                    </div>
                    <Link href="/allotments" className="px-3 py-1.5 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-xs font-medium text-zinc-700">
                        {t('allotments.back')}
                    </Link>
                </div>

                <section className={`${card} overflow-x-auto`}>
                    <table className="w-full text-xs">
                        <thead className="bg-surface-muted border-b border-line-soft text-[12px] text-zinc-500">
                            <tr>
                                <th className="px-4 py-2.5 text-left font-medium">{t('allotments.date')}</th>
                                <th className={th}>{t('allotments.contracted')}</th>
                                <th className={th}>{t('allotments.picked_up')}</th>
                                <th className={th}>{t('allotments.held')}</th>
                                <th className={th}>{t('allotments.released')}</th>
                                <th className="px-4 py-2.5 text-left font-medium">{t('allotments.release_date')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line-soft">
                            {nights.map((night) => {
                                const past = night.release_date <= businessDate;
                                return (
                                    <tr key={night.date} className={past ? 'text-zinc-500' : ''}>
                                        <td className="px-4 py-2 font-mono text-zinc-900">{night.date}</td>
                                        <td className={td}>{night.rooms}</td>
                                        <td className={`${td} text-zinc-900`}>{night.picked_up}</td>
                                        <td className={`${td} ${night.held > 0 ? 'text-amber-800' : 'text-zinc-400'}`}>{night.held}</td>
                                        <td className={`${td} ${night.released > 0 ? 'text-zinc-700' : 'text-zinc-400'}`}>{night.released}</td>
                                        <td className="px-4 py-2 font-mono">
                                            {night.release_date}
                                            {past && <span className="ml-1.5 px-1.5 py-0.5 rounded border border-zinc-200 bg-zinc-50 text-[11px] font-sans">{t('allotments.released_badge')}</span>}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </section>

                <section className={`${card} overflow-x-auto`}>
                    <h2 className="px-4 py-3 border-b border-line-soft text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('allotments.bookings')}</h2>
                    {reservations.length === 0 ? (
                        <p className="px-4 py-6 text-center text-xs text-zinc-500">{t('allotments.no_bookings')}</p>
                    ) : (
                        <table className="w-full text-xs text-left">
                            <thead className="bg-surface-muted text-[12px] text-zinc-500">
                                <tr>
                                    <th className="px-4 py-2.5 font-medium">{t('reservations.col_code')}</th>
                                    <th className="px-4 py-2.5 font-medium">{t('allotments.guest')}</th>
                                    <th className="px-4 py-2.5 font-medium">{t('allotments.stay')}</th>
                                    <th className="px-4 py-2.5 font-medium">{t('allotments.status')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-line-soft">
                                {reservations.map((reservation) => (
                                    <tr key={reservation.id} className="hover:bg-surface-muted">
                                        <td className="px-4 py-2">
                                            <Link href={`/reservations/${reservation.id}`} className="font-mono font-semibold text-zinc-900 hover:underline">{reservation.confirmation_code}</Link>
                                        </td>
                                        <td className="px-4 py-2 text-zinc-800">{reservation.guest_name}</td>
                                        <td className="px-4 py-2 font-mono text-zinc-700">{reservation.check_in_date} → {reservation.check_out_date}</td>
                                        <td className="px-4 py-2"><ReservationStatus status={reservation.status} /></td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
