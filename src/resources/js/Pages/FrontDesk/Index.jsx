import React, { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { GuestBadges } from '../../Components/GuestFlags';
import { formatMoney, sourceLabel, useI18n } from '../../i18n';

const TABS = ['arrivals', 'departures', 'in_house'];

/** The tab the desk was on survives a refresh and the reload after a check-in or check-out. */
function initialTab() {
    if (typeof window === 'undefined') return 'arrivals';
    const tab = new URLSearchParams(window.location.search).get('tab');
    return TABS.includes(tab) ? tab : 'arrivals';
}

function matches(row, q) {
    return !q
        || row.confirmation_code.toLowerCase().includes(q)
        || row.guest_name.toLowerCase().includes(q)
        || String(row.group_name ?? '').toLowerCase().includes(q)
        || row.rooms.some((room) => String(room.room_number ?? '').toLowerCase().includes(q));
}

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

function Tag({ tone, children }) {
    const tones = {
        warn: 'border-amber-200 bg-amber-50 text-amber-800',
        bad: 'border-rose-200 bg-rose-50 text-rose-700',
        ok: 'border-emerald-200 bg-emerald-50 text-emerald-800',
        info: 'border-sky-200 bg-sky-50 text-sky-800',
    };

    return <span className={`inline-block px-1.5 py-0.5 rounded border font-sans text-[10px] font-medium ${tones[tone]}`}>{children}</span>;
}

function Row({ row, tab, businessDate, t, locale }) {
    const [busy, setBusy] = useState(false);
    const roomList = row.rooms.map((r) => r.room_number).filter(Boolean).join(', ');
    const act = (action, question) => {
        if (!window.confirm(question)) return;
        setBusy(true);
        // State is kept, so the desk stays on this tab with its search after the page reloads.
        router.post(`/reservations/${row.id}/${action}`, {}, { preserveScroll: true, preserveState: true, onFinish: () => setBusy(false) });
    };

    const departsToday = row.check_out_date <= businessDate;
    const canCheckOut = tab !== 'arrivals' && row.balance_minor === 0;
    // A credit before the last night is money paid ahead for nights not posted yet; only at departure
    // is it an overpayment that must be handed back before the guest leaves.
    const credit = row.balance_minor < 0;
    const overpaid = credit && departsToday && tab !== 'arrivals';
    const balanceTone = row.balance_minor > 0 ? 'text-rose-700' : overpaid ? 'text-amber-700' : credit ? 'text-zinc-700' : 'text-emerald-700';

    return (
        <tr className="border-b border-line-soft last:border-0 align-top hover:bg-surface-muted/60">
            <td className="py-2.5 pl-4 pr-3">
                <Link href={`/reservations/${row.id}`} className="font-mono text-[11px] font-medium text-zinc-800 hover:underline underline-offset-2">
                    {row.confirmation_code}
                </Link>
                <div className="mt-0.5 text-[10px] text-zinc-500">{sourceLabel(row.source, locale)}</div>
                {row.group_name && <div className="mt-0.5 text-[10px] text-sky-800">{row.group_name}</div>}
            </td>
            <td className="py-2.5 pr-3 max-w-[18rem]">
                <div className="flex flex-wrap items-center gap-1.5">
                    <span className="text-xs font-medium text-zinc-900">{row.guest_name}</span>
                    <GuestBadges guest={row} t={t} />
                    {row.has_id
                        ? <Tag tone="ok">{t('front_desk.id_on_file')}</Tag>
                        : <Tag tone="warn">{t('front_desk.id_missing')}</Tag>}
                </div>
                <div className="text-[11px] text-zinc-500">
                    {row.adults} {t('reservation_detail.adults').toLowerCase()}
                    {row.children > 0 && ` · ${row.children} ${t('reservation_detail.children').toLowerCase()}`}
                </div>
                {row.notes && (
                    <p className="mt-1 text-[11px] text-zinc-600 line-clamp-2 whitespace-pre-line" title={row.notes}>{row.notes}</p>
                )}
            </td>
            <td className="py-2.5 pr-3"><RoomChips rooms={row.rooms} t={t} /></td>
            <td className="py-2.5 pr-3 font-mono text-[11px] text-zinc-600 whitespace-nowrap">
                {row.check_in_date} &rarr; {row.check_out_date}
                <div className="text-zinc-500 font-sans">{row.nights} {t('reservation_detail.nights').toLowerCase()}</div>
                {row.late && <div className="mt-0.5"><Tag tone="warn">{t('front_desk.late')}</Tag></div>}
                {row.overdue && <div className="mt-0.5"><Tag tone="bad">{t('front_desk.overdue')}</Tag></div>}
            </td>
            <td className={`py-2.5 pr-3 font-mono text-xs tabular-nums whitespace-nowrap ${balanceTone}`}>
                {formatMoney(row.balance_minor, row.currency_code)}
                {credit && (
                    <div className={`font-sans text-[10px] ${overpaid ? 'text-amber-700' : 'text-zinc-500'}`}>
                        {t(overpaid ? 'front_desk.credit' : 'front_desk.prepaid')}
                    </div>
                )}
            </td>
            <td className="py-2.5 pr-4 text-right whitespace-nowrap">
                {tab === 'arrivals' && (
                    <div className="inline-flex items-center gap-2">
                        {row.ready ? (
                            <button type="button" disabled={busy}
                                onClick={() => act('check-in', t('front_desk.confirm_check_in').replace(':guest', row.guest_name).replace(':rooms', roomList))}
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
                            <button type="button" disabled={busy}
                                onClick={() => act('check-out', t('front_desk.confirm_check_out').replace(':guest', row.guest_name).replace(':rooms', roomList))}
                                className="px-2.5 py-1 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-[11px] font-medium disabled:opacity-50">
                                {t('reservations.check_out')}
                            </button>
                        )}
                        {departsToday && !canCheckOut && (
                            <span className={`text-[11px] ${overpaid ? 'text-amber-700' : 'text-rose-700'}`}>
                                {t(overpaid ? 'front_desk.refund_first' : 'front_desk.settle_first')}
                            </span>
                        )}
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
    const { t, locale } = useI18n();
    const [tab, setTabState] = useState(initialTab);
    const [query, setQuery] = useState('');
    const lists = { arrivals, departures, in_house };

    const setTab = (key) => {
        setTabState(key);
        const url = new URL(window.location.href);
        if (key === 'arrivals') url.searchParams.delete('tab'); else url.searchParams.set('tab', key);
        window.history.replaceState(window.history.state, '', url);
    };

    const q = query.trim().toLowerCase();
    // The search runs over every tab, so the desk sees at once where a guest is.
    const found = useMemo(() => Object.fromEntries(TABS.map((key) => [key, lists[key].filter((row) => matches(row, q))])), [q, arrivals, departures, in_house]);
    const rows = found[tab];
    const notes = {
        arrivals: arrivals.filter((r) => !r.ready).length,
        departures: departures.filter((r) => r.overdue).length,
        in_house: 0,
    };

    return (
        <AppLayout title={t('front_desk.title')}>
            <div className="space-y-4">
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    {TABS.map((key) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => setTab(key)}
                            aria-pressed={tab === key}
                            className={`text-left px-4 py-3 rounded-lg border bg-white transition-colors ${
                                tab === key ? 'border-zinc-900 shadow-[inset_0_2px_0_0_var(--color-terracotta-400)]' : 'border-line hover:border-zinc-400'
                            }`}
                        >
                            <div className="text-[11px] uppercase tracking-wider text-zinc-500">{t(`front_desk.tabs.${key}`)}</div>
                            <div className="flex items-baseline gap-2">
                                <span className="text-2xl font-medium text-zinc-900 tabular-nums">{counts[key]}</span>
                                {q && <span className="text-[11px] text-zinc-500">{t('front_desk.found').replace(':count', found[key].length)}</span>}
                            </div>
                            {notes[key] > 0 && (
                                <div className="text-[11px] text-amber-700">
                                    {t(key === 'arrivals' ? 'front_desk.not_ready_count' : 'front_desk.overdue_count').replace(':count', notes[key])}
                                </div>
                            )}
                        </button>
                    ))}
                </div>

                <div className="bg-white rounded-lg border border-line overflow-hidden">
                    <div className="px-4 py-3 border-b border-line-soft flex flex-wrap items-center justify-between gap-3">
                        <div className="text-xs text-zinc-600">
                            {t('front_desk.business_date')}: <span className="font-mono text-zinc-900">{business_date}</span>
                        </div>
                        <input
                            type="search"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder={t('front_desk.search')}
                            aria-label={t('front_desk.search')}
                            className="w-72 px-2.5 py-1 rounded-md border border-line-strong text-xs placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900"
                        />
                    </div>
                    <div className="overflow-x-auto">
                        {rows.length === 0 ? (
                            <p className="py-8 text-center text-xs text-zinc-500">{q ? t('front_desk.no_match') : t(`front_desk.empty.${tab}`)}</p>
                        ) : (
                            <table className="w-full text-xs">
                                <thead>
                                    <tr className="text-left text-[11px] text-zinc-500 border-b border-line-soft bg-surface-muted">
                                        <th className="py-2 pl-4 pr-3 font-medium">{t('reservations.col_code')}</th>
                                        <th className="py-2 pr-3 font-medium">{t('front_desk.guest')}</th>
                                        <th className="py-2 pr-3 font-medium">{t('reservation_detail.room')}</th>
                                        <th className="py-2 pr-3 font-medium">{t('reservations.col_dates')}</th>
                                        <th className="py-2 pr-3 font-medium">{t('reservations.col_balance')}</th>
                                        <th className="py-2 pr-4 font-medium" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map((row) => (
                                        <Row key={row.id} row={row} tab={tab} businessDate={business_date} t={t} locale={locale} />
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
