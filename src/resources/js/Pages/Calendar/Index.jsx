import React from 'react';
import { Link, router } from '@inertiajs/react';
import { BedDouble, CalendarRange, ChevronLeft, ChevronRight } from 'lucide-react';
import AppLayout from '../../Layouts/AppLayout';
import EmptyState from '../../Components/ui/EmptyState';
import Pill from '../../Components/ui/Pill';
import { formatDate } from '../../lib/dates';
import { useI18n } from '../../i18n';

const navBtn = 'inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-line-strong bg-white hover:bg-surface-hover text-[13px] font-medium text-zinc-700';

function addDays(iso, n) {
    const d = new Date(`${iso}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + n);
    return d.toISOString().slice(0, 10);
}

/** How full a night is for one room type: sold out, nearly sold out, or still open. */
function toneOf(night) {
    if (night.free === null) return 'unknown';
    const sellable = night.total - night.ooo;
    if (night.free === 0) return 'full';
    if (sellable > 0 && night.free / sellable <= 0.25) return 'low';
    return 'open';
}

const CELL_TONE = {
    open: 'bg-white text-zinc-900 hover:bg-surface-hover',
    low: 'bg-amber-50 text-amber-900 hover:bg-amber-100',
    full: 'bg-rose-50 text-rose-800 hover:bg-rose-100',
    unknown: 'bg-surface-muted text-zinc-400',
};

const SWATCH = {
    open: 'bg-white border border-line-strong',
    low: 'bg-amber-100 border border-amber-200',
    full: 'bg-rose-100 border border-rose-200',
    unknown: 'bg-surface-muted border border-line',
};

export default function CalendarIndex({ days, types, totals, startDate, businessDate, span, spans = [7, 14, 30] }) {
    const { t, locale } = useI18n();
    const tag = locale === 'en' ? 'en-GB' : 'id-ID';
    const weekday = (iso) => new Intl.DateTimeFormat(tag, { weekday: 'short', timeZone: 'UTC' }).format(new Date(`${iso}T00:00:00Z`));
    const go = (start, days = span) => router.get('/calendar', { start, days }, { preserveScroll: true, preserveState: true });
    const lastDay = days[days.length - 1]?.date;

    const breakdown = (night) => t('room_calendar_v2.breakdown')
        .replace(':total', night.total)
        .replace(':ooo', night.ooo)
        .replace(':booked', night.booked)
        .replace(':held', night.held)
        .replace(':free', night.free);

    return (
        <AppLayout title={t('calendar.title')}>
            <div className="space-y-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <p className="max-w-2xl text-[13px] text-zinc-600 leading-relaxed">{t('room_calendar_v2.subtitle')}</p>
                    <Link href={`/tape-chart?start_date=${startDate}`} className={navBtn}>
                        <CalendarRange aria-hidden="true" className="w-4 h-4" /> {t('room_calendar_v2.open_tape')}
                    </Link>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <button type="button" onClick={() => go(addDays(startDate, -span))} className={navBtn} aria-label={t('room_calendar_v2.prev')}>
                        <ChevronLeft aria-hidden="true" className="w-4 h-4" />
                    </button>
                    <button type="button" onClick={() => go(businessDate)} disabled={startDate === businessDate}
                        className={`${navBtn} disabled:opacity-50`}>
                        {t('room_calendar_v2.today')}
                    </button>
                    <button type="button" onClick={() => go(addDays(startDate, span))} className={navBtn} aria-label={t('room_calendar_v2.next')}>
                        <ChevronRight aria-hidden="true" className="w-4 h-4" />
                    </button>
                    <label className="sr-only" htmlFor="cal_start">{t('room_calendar_v2.start_date')}</label>
                    <input id="cal_start" type="date" value={startDate} onChange={(e) => e.target.value && go(e.target.value)}
                        className="px-3 py-1.5 rounded-lg border border-line-strong bg-white text-[13px] text-zinc-900 tabular-nums focus:outline-none focus:border-zinc-900" />
                    <span className="text-[13px] text-zinc-600">
                        {formatDate(startDate, locale, { day: 'numeric', month: 'short' })} – {formatDate(lastDay, locale)}
                    </span>
                    <div className="ml-auto inline-flex rounded-lg border border-line-strong bg-white p-0.5" role="group" aria-label={t('room_calendar_v2.span')}>
                        {spans.map((n) => (
                            <button key={n} type="button" onClick={() => go(startDate, n)} aria-pressed={n === span}
                                className={`px-3 py-1 rounded-md text-[13px] font-medium tabular-nums ${n === span ? 'bg-zinc-900 text-white' : 'text-zinc-600 hover:text-zinc-900'}`}>
                                {t('room_calendar_v2.days').replace(':n', n)}
                            </button>
                        ))}
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-x-4 gap-y-1.5 text-[12px] text-zinc-600">
                    {['open', 'low', 'full', 'unknown'].map((key) => (
                        <span key={key} className="inline-flex items-center gap-1.5">
                            <span aria-hidden="true" className={`w-3.5 h-3 rounded-[3px] ${SWATCH[key]}`} /> {t(`room_calendar_v2.legend_${key}`)}
                        </span>
                    ))}
                </div>

                {types.length === 0 ? (
                    <div className="bg-white rounded-card border border-line">
                        <EmptyState icon={BedDouble} title={t('room_calendar_v2.no_types')} />
                    </div>
                ) : (
                    <div className="bg-white rounded-card border border-line overflow-x-auto">
                        <table className="w-full border-collapse text-[13px]">
                            <thead>
                                <tr className="border-b border-line-soft">
                                    <th scope="col" className="sticky left-0 z-10 bg-white min-w-[11rem] px-4 py-2.5 text-left text-[12px] font-medium text-zinc-500 border-r border-line-soft">
                                        {t('room_calendar_v2.room_type')}
                                    </th>
                                    {days.map((d) => {
                                        const isToday = d.date === businessDate;
                                        const weekend = d.weekday >= 6;
                                        return (
                                            <th key={d.date} scope="col" className={`min-w-[3.5rem] px-1 py-2 text-center font-medium border-l border-line-soft ${weekend ? 'bg-surface-muted/70' : ''}`}>
                                                <div className={`text-[11px] ${weekend ? 'text-zinc-700' : 'text-zinc-500'}`}>{weekday(d.date)}</div>
                                                <div className={`mx-auto mt-0.5 w-7 h-7 rounded-full flex items-center justify-center tabular-nums text-[13px] ${isToday ? 'bg-zinc-900 text-white' : 'text-zinc-900'}`}>
                                                    {Number(d.date.slice(8, 10))}
                                                </div>
                                            </th>
                                        );
                                    })}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-line-soft">
                                {types.map((type) => (
                                    <tr key={type.id}>
                                        <th scope="row" className="sticky left-0 z-10 bg-white px-4 py-2.5 text-left font-normal border-r border-line-soft">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <span className="font-semibold text-zinc-900">{type.name}</span>
                                                {!type.is_active && <Pill>{t('room_calendar_v2.inactive')}</Pill>}
                                            </div>
                                            <div className="text-[12px] text-zinc-500">
                                                <span className="tabular-nums">{type.code}</span> · {t('room_calendar_v2.rooms_count').replace(':n', type.rooms)}
                                            </div>
                                        </th>
                                        {type.nights.map((night) => {
                                            const tone = toneOf(night);
                                            const label = tone === 'unknown' ? t('room_calendar_v2.legend_unknown') : breakdown(night);
                                            return (
                                                <td key={night.date} className="p-0 border-l border-line-soft">
                                                    {tone === 'unknown' ? (
                                                        <span title={label} className={`flex h-12 items-center justify-center ${CELL_TONE.unknown}`}>
                                                            <span aria-hidden="true">–</span><span className="sr-only">{label}</span>
                                                        </span>
                                                    ) : (
                                                        <Link href={`/tape-chart?start_date=${night.date}`} title={label} aria-label={`${type.name}, ${formatDate(night.date, locale)}: ${label}`}
                                                            className={`flex h-12 flex-col items-center justify-center ${CELL_TONE[tone]}`}>
                                                            <span className="tabular-nums text-[15px] font-semibold leading-none">{night.free}</span>
                                                            <span className="mt-1 text-[11px] leading-none opacity-70 tabular-nums">
                                                                {tone === 'full' ? t('room_calendar_v2.full') : t('room_calendar_v2.of').replace(':n', night.total - night.ooo)}
                                                            </span>
                                                        </Link>
                                                    )}
                                                </td>
                                            );
                                        })}
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot className="border-t-2 border-line">
                                <tr>
                                    <th scope="row" className="sticky left-0 z-10 bg-white px-4 py-2.5 text-left text-[12px] font-medium text-zinc-500 border-r border-line-soft">
                                        {t('room_calendar_v2.total_free')}
                                    </th>
                                    {totals.map((day) => (
                                        <td key={day.date} className="px-1 py-2.5 text-center border-l border-line-soft tabular-nums font-semibold text-zinc-900">
                                            {day.sellable === 0 && !day.complete ? <span className="text-zinc-400">–</span> : day.free}
                                        </td>
                                    ))}
                                </tr>
                                <tr className="border-t border-line-soft">
                                    <th scope="row" className="sticky left-0 z-10 bg-white px-4 py-2.5 text-left text-[12px] font-medium text-zinc-500 border-r border-line-soft">
                                        {t('room_calendar_v2.occupancy')}
                                    </th>
                                    {totals.map((day) => (
                                        <td key={day.date} className="px-1.5 py-2.5 border-l border-line-soft"
                                            title={day.complete ? undefined : t('room_calendar_v2.incomplete')}>
                                            {day.sellable === 0 && !day.complete ? (
                                                <div className="text-center text-zinc-400">–</div>
                                            ) : (
                                                <>
                                                    <div className={`text-center text-[12px] tabular-nums ${day.occupancy >= 90 ? 'font-semibold text-rose-700' : 'text-zinc-700'}`}>
                                                        {day.occupancy}%{!day.complete && <span className="text-zinc-400">*</span>}
                                                    </div>
                                                    <div className="mt-1 h-1 rounded-full bg-zinc-100 overflow-hidden" aria-hidden="true">
                                                        <div className={`h-full rounded-full ${day.occupancy >= 90 ? 'bg-rose-500' : day.occupancy >= 70 ? 'bg-amber-500' : 'bg-zinc-700'}`}
                                                            style={{ width: `${Math.min(100, day.occupancy)}%` }} />
                                                    </div>
                                                </>
                                            )}
                                        </td>
                                    ))}
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                )}
                {totals.some((day) => !day.complete) && (
                    <p className="text-[12px] text-zinc-500">* {t('room_calendar_v2.incomplete')}</p>
                )}
            </div>
        </AppLayout>
    );
}
