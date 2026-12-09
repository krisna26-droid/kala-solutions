import React, { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, useI18n } from '../../i18n';

const TABS = ['arrivals', 'departures', 'in_house'];

function RoomChips({ rooms, t }) {
    return (
        <div className="flex flex-wrap gap-1">
            {rooms.map((room, i) => (
                <span
                    key={`${room.room_number ?? 'u'}-${i}`}
                    title={room.housekeeping_status ? t(`front_desk.hk.${room.housekeeping_status}`) : t('reservation_detail.unassigned')}
                    className={`px-1.5 py-0.5 rounded border font-mono text-[10px] ${
                        room.room_number === null
                            ? 'border-amber-200 bg-amber-50 text-amber-800'
                            : ['clean', 'inspected'].includes(room.housekeeping_status)
                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                : 'border-rose-200 bg-rose-50 text-rose-800'
                    }`}
                >
                    {room.room_number ?? t('reservation_detail.unassigned')}
                    <span className="ml-1 font-sans text-zinc-500">{room.room_type}</span>
                </span>
            ))}
        </div>
    );
}

function Row({ row, tab, businessDate, t }) {
    const [busy, setBusy] = useState(false);
    const post = (action) => {
        setBusy(true);
        router.post(`/reservations/${row.id}/${action}`, {}, { preserveScroll: true, onFinish: () => setBusy(false) });
    };

    const departsToday = row.check_out_date <= businessDate;
    const canCheckOut = tab !== 'arrivals' && row.balance_minor === 0;

    return (
        <tr className="border-b border-[#F4F2EE] last:border-0 align-top">
            <td className="py-2.5 pr-3">
                <Link href={`/reservations/${row.id}`} className="font-mono text-[11px] font-medium text-zinc-800 hover:underline underline-offset-2">
                    {row.confirmation_code}
                </Link>
                {row.group_name && (
                    <div className="mt-0.5 text-[10px] text-indigo-700">{row.group_name}</div>
                )}
            </td>
            <td className="py-2.5 pr-3">
                <div className="text-xs font-medium text-zinc-900">{row.guest_name}</div>
                <div className="text-[11px] text-zinc-500">
                    {row.adults} {t('reservation_detail.adults').toLowerCase()}
                    {row.children > 0 && ` · ${row.children} ${t('reservation_detail.children').toLowerCase()}`}
                </div>
            </td>
            <td className="py-2.5 pr-3"><RoomChips rooms={row.rooms} t={t} /></td>
            <td className="py-2.5 pr-3 font-mono text-[11px] text-zinc-600 whitespace-nowrap">
                {row.check_in_date} &rarr; {row.check_out_date}
                <div className="text-zinc-400">{row.nights} {t('reservation_detail.nights').toLowerCase()}</div>
            </td>
            <td className={`py-2.5 pr-3 font-mono text-xs tabular-nums whitespace-nowrap ${row.balance_minor > 0 ? 'text-rose-700' : 'text-emerald-700'}`}>
                {formatMoney(row.balance_minor, row.currency_code)}
            </td>
            <td className="py-2.5 text-right whitespace-nowrap">
                {tab === 'arrivals' && (
                    <div className="inline-flex items-center gap-2">
                        {row.ready ? (
                            <button type="button" disabled={busy} onClick={() => post('check-in')}
                                className="px-2.5 py-1 rounded-md bg-emerald-700 hover:bg-emerald-800 text-white text-[11px] font-medium disabled:opacity-50">
                                {t('reservations.check_in')}
                            </button>
                        ) : (
                            <span className="text-[11px] text-amber-700">{t(`front_desk.blockers.${row.blocker}`)}</span>
                        )}
                        <Link href={`/reservations/${row.id}/check-in`} className="text-[11px] text-zinc-700 underline underline-offset-2 hover:text-zinc-900">
                            {t('front_desk.open_wizard')}
                        </Link>
                    </div>
                )}
                {tab !== 'arrivals' && (
                    <div className="inline-flex items-center gap-2">
                        {departsToday && canCheckOut && (
                            <button type="button" disabled={busy} onClick={() => post('check-out')}
                                className="px-2.5 py-1 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-[11px] font-medium disabled:opacity-50">
                                {t('reservations.check_out')}
                            </button>
                        )}
                        {departsToday && !canCheckOut && <span className="text-[11px] text-rose-700">{t('front_desk.settle_first')}</span>}
                        <Link href={`/reservations/${row.id}/check-out`} className="text-[11px] text-zinc-700 underline underline-offset-2 hover:text-zinc-900">
                            {t('front_desk.open_wizard')}
                        </Link>
                    </div>
                )}
            </td>
        </tr>
    );
}

export default function FrontDeskIndex({ business_date, counts, arrivals, departures, in_house }) {
    const { t } = useI18n();
    const [tab, setTab] = useState('arrivals');
    const [query, setQuery] = useState('');
    const lists = { arrivals, departures, in_house };

    const q = query.trim().toLowerCase();
    const rows = lists[tab].filter((row) =>
        !q ||
        row.confirmation_code.toLowerCase().includes(q) ||
        row.guest_name.toLowerCase().includes(q) ||
        String(row.group_name ?? '').toLowerCase().includes(q) ||
        row.rooms.some((room) => String(room.room_number ?? '').toLowerCase().includes(q))
    );

    return (
        <AppLayout title={t('front_desk.title')}>
            <div className="space-y-4">
                <div className="grid grid-cols-3 gap-3">
                    {TABS.map((key) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => setTab(key)}
                            aria-pressed={tab === key}
                            className={`text-left px-4 py-3 rounded-lg border transition-colors ${
                                tab === key ? 'border-zinc-900 bg-white' : 'border-[#E7E5E0] bg-white hover:border-zinc-400'
                            }`}
                        >
                            <div className="text-[11px] uppercase tracking-wider text-zinc-500">{t(`front_desk.tabs.${key}`)}</div>
                            <div className="text-2xl font-semibold text-zinc-900 tabular-nums">{counts[key]}</div>
                        </button>
                    ))}
                </div>

                <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-hidden">
                    <div className="px-4 py-3 border-b border-[#ECEAE4] flex flex-wrap items-center justify-between gap-3">
                        <div className="text-xs text-zinc-600">
                            {t('front_desk.business_date')}: <span className="font-mono text-zinc-900">{business_date}</span>
                        </div>
                        <input
                            type="search"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder={t('front_desk.search')}
                            aria-label={t('front_desk.search')}
                            className="w-64 px-2.5 py-1 rounded-md border border-[#DCD9D0] text-xs placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900"
                        />
                    </div>
                    <div className="px-4 overflow-x-auto">
                        {rows.length === 0 ? (
                            <p className="py-8 text-center text-xs text-zinc-500">{t(`front_desk.empty.${tab}`)}</p>
                        ) : (
                            <table className="w-full text-xs">
                                <thead>
                                    <tr className="text-left text-[11px] text-zinc-500 border-b border-[#EFEDE8]">
                                        <th className="py-2 pr-3 font-medium">{t('reservations.col_code')}</th>
                                        <th className="py-2 pr-3 font-medium">{t('front_desk.guest')}</th>
                                        <th className="py-2 pr-3 font-medium">{t('reservation_detail.room')}</th>
                                        <th className="py-2 pr-3 font-medium">{t('reservations.col_dates')}</th>
                                        <th className="py-2 pr-3 font-medium">{t('reservations.col_balance')}</th>
                                        <th className="py-2 font-medium" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map((row) => (
                                        <Row key={row.id} row={row} tab={tab} businessDate={business_date} t={t} />
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
