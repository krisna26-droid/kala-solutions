import React, { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { TriangleAlert, ArrowRight, BadgeCheck, Clock, CreditCard, IdCard, LogIn, LogOut, Search, StickyNote, Users } from 'lucide-react';
import AppLayout from '../../Layouts/AppLayout';
import Avatar from '../../Components/ui/Avatar';
import EmptyState from '../../Components/ui/EmptyState';
import Pill from '../../Components/ui/Pill';
import { formatStay } from '../../lib/dates';
import { formatMoney, sourceLabel, useI18n } from '../../i18n';

const TABS = ['arrivals', 'departures', 'in_house'];
const TAB_ICONS = { arrivals: LogIn, departures: LogOut, in_house: Users };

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

function RoomTag({ room, t }) {
    const unassigned = room.room_number === null;
    const ready = ['clean', 'inspected'].includes(room.housekeeping_status);
    const dot = unassigned ? 'bg-amber-400' : ready ? 'bg-emerald-500' : 'bg-rose-500';
    const status = room.housekeeping_status ? t(`front_desk.hk.${room.housekeeping_status}`) : t('reservation_detail.unassigned');

    return (
        <span className="inline-flex items-center gap-1.5 rounded-lg border border-line bg-white px-2 py-1 text-[12px] text-zinc-700" title={status}>
            <span aria-hidden="true" className={`w-1.5 h-1.5 rounded-full ${dot}`} />
            <span className="font-semibold text-zinc-900 tabular-nums">{room.room_number ?? t('reservation_detail.unassigned')}</span>
            <span className="text-zinc-500 truncate max-w-[9rem]">{room.room_type}</span>
            <span className="sr-only">{status}</span>
        </span>
    );
}

function Balance({ row, tab, departsToday, t }) {
    const credit = row.balance_minor < 0;
    // A credit before the last night is money paid ahead; only at departure is it an overpayment.
    const overpaid = credit && departsToday && tab !== 'arrivals';
    const amount = formatMoney(Math.abs(row.balance_minor), row.currency_code);

    if (row.balance_minor === 0) {
        return <span className="text-[13px] font-medium text-emerald-700">{t('front_desk.settled')}</span>;
    }

    return (
        <span className="text-left lg:text-right">
            <span className={`block text-[13px] font-semibold tabular-nums ${row.balance_minor > 0 ? 'text-rose-700' : overpaid ? 'text-amber-700' : 'text-zinc-800'}`}>
                {amount}
            </span>
            <span className="block text-[12px] text-zinc-500">
                {row.balance_minor > 0 ? t('front_desk.owed') : t(overpaid ? 'front_desk.credit' : 'front_desk.prepaid')}
            </span>
        </span>
    );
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
    const overpaid = row.balance_minor < 0 && departsToday && tab !== 'arrivals';
    const people = `${row.adults} ${t('reservation_detail.adults').toLowerCase()}${row.children > 0 ? `, ${row.children} ${t('reservation_detail.children').toLowerCase()}` : ''}`;

    const primaryBtn = 'inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-[13px] font-medium text-white disabled:opacity-50 transition-colors';

    return (
        <li className="group px-4 sm:px-5 py-4 hover:bg-surface-muted/60 transition-colors">
            <div className="flex flex-col lg:flex-row lg:items-center gap-3 lg:gap-5">
                <div className="flex items-start gap-3 min-w-0 flex-1">
                    <Avatar name={row.guest_name} />
                    <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-1.5">
                            <Link href={`/reservations/${row.id}`} className="text-sm font-semibold text-zinc-950 hover:underline underline-offset-2">
                                {row.guest_name}
                            </Link>
                            {row.is_vip && <Pill tone="warning" icon={BadgeCheck}>{t('guests.vip')}</Pill>}
                            {row.is_blacklisted && <Pill tone="danger" icon={TriangleAlert}>{t('guests.blacklisted')}</Pill>}
                            {row.has_id
                                ? <Pill tone="success" icon={IdCard}>{t('front_desk.id_on_file')}</Pill>
                                : <Pill tone="warning" icon={IdCard}>{t('front_desk.id_missing')}</Pill>}
                            {row.late && <Pill tone="warning" icon={Clock}>{t('front_desk.late')}</Pill>}
                            {row.overdue && <Pill tone="danger" icon={Clock}>{t('front_desk.overdue')}</Pill>}
                        </div>
                        <p className="mt-0.5 text-[13px] text-zinc-500">
                            <span className="tabular-nums">{formatStay(row.check_in_date, row.check_out_date, locale)}</span>
                            {' · '}{row.nights} {t('reservation_detail.nights').toLowerCase()}
                            {' · '}{people}
                            {' · '}{sourceLabel(row.source, locale)}
                            {' · '}<span className="tabular-nums">{row.confirmation_code}</span>
                            {row.group_name && <>{' · '}<span className="text-sky-800">{row.group_name}</span></>}
                        </p>
                        {row.notes && (
                            <p className="mt-1.5 flex items-start gap-1.5 text-[13px] text-zinc-600" title={row.notes}>
                                <StickyNote aria-hidden="true" className="w-3.5 h-3.5 mt-0.5 shrink-0 text-zinc-400" />
                                <span className="line-clamp-2 whitespace-pre-line">{row.notes}</span>
                            </p>
                        )}
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-1.5 lg:w-56 lg:justify-start pl-12 lg:pl-0">
                    {row.rooms.map((room, i) => <RoomTag key={`${room.room_number ?? 'u'}-${i}`} room={room} t={t} />)}
                </div>

                <div className="flex items-center justify-between lg:justify-end gap-4 pl-12 lg:pl-0 lg:w-[22rem] shrink-0">
                    <Balance row={row} tab={tab} departsToday={departsToday} t={t} />

                    <div className="flex items-center gap-2">
                        {tab === 'arrivals' && (row.ready ? (
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() => act('check-in', t('front_desk.confirm_check_in').replace(':guest', row.guest_name).replace(':rooms', roomList))}
                                className={`${primaryBtn} bg-emerald-700 hover:bg-emerald-800`}
                            >
                                <LogIn aria-hidden="true" className="w-4 h-4" /> {t('reservations.check_in')}
                            </button>
                        ) : (
                            <span className="inline-flex items-center gap-1 text-[12px] text-amber-800 max-w-[10rem] text-right">
                                <TriangleAlert aria-hidden="true" className="w-3.5 h-3.5 shrink-0" /> {t(`front_desk.blockers.${row.blocker}`)}
                            </span>
                        ))}
                        {tab !== 'arrivals' && departsToday && (canCheckOut ? (
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() => act('check-out', t('front_desk.confirm_check_out').replace(':guest', row.guest_name).replace(':rooms', roomList))}
                                className={`${primaryBtn} bg-zinc-900 hover:bg-zinc-800`}
                            >
                                <LogOut aria-hidden="true" className="w-4 h-4" /> {t('reservations.check_out')}
                            </button>
                        ) : (
                            <span className={`inline-flex items-center gap-1 text-[12px] ${overpaid ? 'text-amber-800' : 'text-rose-700'}`}>
                                <CreditCard aria-hidden="true" className="w-3.5 h-3.5 shrink-0" /> {t(overpaid ? 'front_desk.refund_first' : 'front_desk.settle_first')}
                            </span>
                        ))}
                        <Link
                            href={`/reservations/${row.id}/${tab === 'arrivals' ? 'check-in' : 'check-out'}`}
                            className="inline-flex items-center gap-1 rounded-lg border border-line-strong bg-white px-3 py-1.5 text-[13px] font-medium text-zinc-800 hover:bg-surface-hover"
                        >
                            {t('front_desk.open_wizard')} <ArrowRight aria-hidden="true" className="w-3.5 h-3.5" />
                        </Link>
                    </div>
                </div>
            </div>
        </li>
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
    const EmptyIcon = TAB_ICONS[tab];

    return (
        <AppLayout title={t('front_desk.title')}>
            <div className="space-y-5">
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    {TABS.map((key) => {
                        const Icon = TAB_ICONS[key];
                        const active = tab === key;
                        return (
                            <button
                                key={key}
                                type="button"
                                onClick={() => setTab(key)}
                                aria-pressed={active}
                                className={`text-left rounded-card border bg-white px-4 py-3.5 transition-colors ${
                                    active ? 'border-zinc-900 ring-1 ring-zinc-900' : 'border-line hover:border-line-strong'
                                }`}
                            >
                                <div className="flex items-center justify-between">
                                    <span className="text-[13px] font-medium text-zinc-600">{t(`front_desk.tabs.${key}`)}</span>
                                    <Icon aria-hidden="true" className={`w-4 h-4 ${active ? 'text-terracotta-500' : 'text-zinc-400'}`} strokeWidth={1.75} />
                                </div>
                                <div className="mt-1 flex items-baseline gap-2">
                                    <span className="text-2xl font-semibold tracking-tight text-zinc-950 tabular-nums">{counts[key]}</span>
                                    {q && <span className="text-[12px] text-zinc-500">{t('front_desk.found').replace(':count', found[key].length)}</span>}
                                </div>
                                <div className="h-5 text-[12px] text-amber-700">
                                    {notes[key] > 0 && t(key === 'arrivals' ? 'front_desk.not_ready_count' : 'front_desk.overdue_count').replace(':count', notes[key])}
                                </div>
                            </button>
                        );
                    })}
                </div>

                <section className="bg-white rounded-card border border-line" aria-label={t(`front_desk.tabs.${tab}`)}>
                    <div className="px-4 sm:px-5 py-3 border-b border-line-soft flex flex-wrap items-center justify-between gap-3">
                        <h2 className="text-sm font-semibold text-zinc-900">
                            {t(`front_desk.tabs.${tab}`)} <span className="ml-1 text-zinc-400 font-normal tabular-nums">{rows.length}</span>
                        </h2>
                        <label className="relative w-full sm:w-80">
                            <span className="sr-only">{t('front_desk.search')}</span>
                            <Search aria-hidden="true" className="w-4 h-4 text-zinc-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                            <input
                                type="search"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder={t('front_desk.search')}
                                className="w-full rounded-lg border border-line-strong bg-white pl-9 pr-3 py-2 text-[13px] placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900"
                            />
                        </label>
                    </div>
                    {rows.length === 0 ? (
                        <EmptyState
                            icon={q ? Search : EmptyIcon}
                            title={q ? t('front_desk.no_match') : t(`front_desk.empty.${tab}`)}
                        />
                    ) : (
                        <ul className="divide-y divide-line-soft">
                            {rows.map((row) => (
                                <Row key={row.id} row={row} tab={tab} businessDate={business_date} t={t} locale={locale} />
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
