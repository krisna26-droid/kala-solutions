import React, { useMemo, useRef } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, useI18n } from '../../i18n';

const inputCls =
    'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const btnGhost = 'px-2.5 py-1.5 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-zinc-700 text-xs font-medium disabled:opacity-50';
const btnPrimary = 'px-3.5 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 disabled:opacity-50';
const labelCls = 'block text-[11px] font-medium text-zinc-500 mb-1';

const WEEKDAYS = [1, 2, 3, 4, 5, 6, 7];
const FLAG_FIELDS = ['closed_to_arrival', 'closed_to_departure', 'stop_sell'];

const addDays = (iso, n) => {
    const d = new Date(`${iso}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + n);
    return d.toISOString().slice(0, 10);
};
const isoWeekday = (iso) => ((new Date(`${iso}T00:00:00Z`).getUTCDay() + 6) % 7) + 1;

/** Nights between start and end (inclusive) that fall on the chosen weekdays. */
function countNights(start, end, weekdays) {
    if (!start || !end || end < start) return 0;
    let n = 0;
    for (let d = start; d <= end && n < 400; d = addDays(d, 1)) {
        if (weekdays.includes(isoWeekday(d))) n += 1;
    }
    return n;
}

const initialEdits = {
    rate_override_minor: { mode: 'keep', value: '' },
    min_los: { mode: 'keep', value: 1 },
    max_los: { mode: 'keep', value: '' },
    closed_to_arrival: { mode: 'keep' },
    closed_to_departure: { mode: 'keep' },
    stop_sell: { mode: 'keep' },
};

/** Only fields the user chose to touch are sent; "clear" sends null. */
function buildChanges(edits) {
    const changes = {};
    ['rate_override_minor', 'min_los', 'max_los'].forEach((field) => {
        const { mode, value } = edits[field];
        if (mode === 'set') changes[field] = value === '' ? null : Number(value);
        if (mode === 'clear') changes[field] = null;
    });
    FLAG_FIELDS.forEach((field) => {
        const { mode } = edits[field];
        if (mode === 'on') changes[field] = true;
        if (mode === 'off') changes[field] = false;
    });
    return changes;
}

function Cell({ cell, currency, compact, selected, onPick, t }) {
    const tone = cell.stop_sell
        ? 'bg-rose-50 text-rose-800'
        : cell.override
          ? 'bg-amber-50 text-zinc-900'
          : 'text-zinc-800';
    const tips = [formatMoney(cell.rate_minor, currency)];
    if (cell.inherited) tips.push(t('rate_calendar.tip_inherited'));
    if (cell.override) tips.push(t('rate_calendar.tip_override'));
    if (cell.stop_sell) tips.push(t('rate_calendar.stop_sell'));

    return (
        <td className={`p-0 border-l border-line-soft ${selected ? 'ring-2 ring-inset ring-zinc-900' : ''}`}>
            <button
                type="button"
                onClick={onPick}
                title={tips.join(' · ')}
                className={`w-full min-w-[4.5rem] h-12 px-1.5 py-1 text-right hover:bg-zinc-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-zinc-400 ${tone}`}
            >
                <div className={`font-mono text-[11px] tabular-nums ${cell.override ? 'font-semibold' : ''}`}>{compact.format(cell.rate_minor)}</div>
                <div className="mt-0.5 flex justify-end gap-0.5 font-mono text-[9px] leading-none text-zinc-500">
                    {cell.stop_sell && <span className="font-semibold text-rose-700">SS</span>}
                    {cell.closed_to_arrival && <span>CTA</span>}
                    {cell.closed_to_departure && <span>CTD</span>}
                    {cell.min_los > 1 && <span>≥{cell.min_los}</span>}
                    {cell.max_los && <span>≤{cell.max_los}</span>}
                    {cell.inherited && <span aria-label={t('rate_calendar.tip_inherited')}>↳</span>}
                </div>
            </button>
        </td>
    );
}

function TriState({ label, field, edits, setEdit, t }) {
    return (
        <div>
            <span className={labelCls}>{label}</span>
            <select value={edits[field].mode} onChange={(e) => setEdit(field, { mode: e.target.value })} className={inputCls}>
                <option value="keep">{t('rate_calendar.keep')}</option>
                <option value="on">{t('rate_calendar.turn_on')}</option>
                <option value="off">{t('rate_calendar.turn_off')}</option>
            </select>
        </div>
    );
}

function NumberEdit({ label, field, edits, setEdit, canClear, min, step, t }) {
    const { mode, value } = edits[field];
    return (
        <div>
            <span className={labelCls}>{label}</span>
            <div className="flex gap-1.5">
                <select value={mode} onChange={(e) => setEdit(field, { mode: e.target.value })} className={`${inputCls} w-28 shrink-0`}>
                    <option value="keep">{t('rate_calendar.keep')}</option>
                    <option value="set">{t('rate_calendar.set')}</option>
                    {canClear && <option value="clear">{t('rate_calendar.clear')}</option>}
                </select>
                {mode === 'set' && (
                    <input type="number" required min={min} step={step} value={value}
                        onChange={(e) => setEdit(field, { value: e.target.value })} className={`${inputCls} font-mono`} />
                )}
            </div>
        </div>
    );
}

export default function RateCalendar({ businessDate, currencyCode, start, days, viewDays, dates, roomTypes }) {
    const { t, locale } = useI18n();
    const formRef = useRef(null);
    const compact = useMemo(
        () => new Intl.NumberFormat(locale === 'en' ? 'en-US' : 'id-ID', { notation: 'compact', maximumFractionDigits: 2 }),
        [locale],
    );
    const allPlans = roomTypes.flatMap((rt) => rt.plans);

    const form = useForm({
        rate_plan_ids: [],
        start_date: start,
        end_date: addDays(start, Math.min(days, 7) - 1),
        weekdays: [...WEEKDAYS],
        edits: initialEdits,
    });
    const { data } = form;
    const setEdit = (field, patch) => form.setData('edits', { ...data.edits, [field]: { ...data.edits[field], ...patch } });

    const go = (params) => router.get('/rates/calendar', { start, days, ...params }, { preserveState: true, preserveScroll: true });

    const togglePlan = (id) =>
        form.setData('rate_plan_ids', data.rate_plan_ids.includes(id) ? data.rate_plan_ids.filter((x) => x !== id) : [...data.rate_plan_ids, id]);
    const toggleType = (rt) => {
        const ids = rt.plans.map((p) => p.id);
        const allOn = ids.every((id) => data.rate_plan_ids.includes(id));
        form.setData('rate_plan_ids', allOn ? data.rate_plan_ids.filter((id) => !ids.includes(id)) : [...new Set([...data.rate_plan_ids, ...ids])]);
    };
    const toggleDay = (d) =>
        form.setData('weekdays', data.weekdays.includes(d) ? data.weekdays.filter((x) => x !== d) : [...data.weekdays, d].sort());

    const pick = (plan, cell) => {
        form.setData({ ...data, rate_plan_ids: [plan.id], start_date: cell.date, end_date: cell.date, weekdays: [...WEEKDAYS] });
        formRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    const isSelected = (plan, cell) =>
        data.rate_plan_ids.includes(plan.id) && cell.date >= data.start_date && cell.date <= data.end_date && data.weekdays.includes(isoWeekday(cell.date));

    const changes = buildChanges(data.edits);
    const nights = countNights(data.start_date, data.end_date, data.weekdays);
    const cells = nights * data.rate_plan_ids.length;
    const canSubmit = cells > 0 && Object.keys(changes).length > 0 && !form.processing;

    const submit = (e) => {
        e.preventDefault();
        if (!canSubmit) return;
        const message = t('rate_calendar.confirm').replace(':plans', data.rate_plan_ids.length).replace(':nights', nights);
        if (!window.confirm(message)) return;
        form.transform((d) => ({
            rate_plan_ids: d.rate_plan_ids,
            start_date: d.start_date,
            end_date: d.end_date,
            weekdays: d.weekdays,
            changes: buildChanges(d.edits),
        }));
        form.post('/rates/calendar/bulk', { preserveScroll: true, onSuccess: () => form.setData('edits', initialEdits) });
    };

    const errorList = Object.entries(form.errors);

    return (
        <AppLayout title={t('rate_calendar.title')}>
            <div className="space-y-4">
                <div className="flex flex-wrap items-end gap-2">
                    <Link href="/rates" className={btnGhost}>← {t('rates.title')}</Link>
                    <div className="ml-auto flex flex-wrap items-end gap-2">
                        <button type="button" onClick={() => go({ start: addDays(start, -days) })} className={btnGhost} aria-label={t('rate_calendar.previous')}>‹</button>
                        <input type="date" value={start} onChange={(e) => e.target.value && go({ start: e.target.value })} className={`${inputCls} w-40 font-mono`} aria-label={t('rate_calendar.start')} />
                        <button type="button" onClick={() => go({ start: addDays(start, days) })} className={btnGhost} aria-label={t('rate_calendar.next')}>›</button>
                        <button type="button" onClick={() => go({ start: businessDate })} className={btnGhost}>{t('rate_calendar.today')}</button>
                        <select value={days} onChange={(e) => go({ days: Number(e.target.value) })} className={`${inputCls} w-28`} aria-label={t('rate_calendar.days')}>
                            {viewDays.map((d) => <option key={d} value={d}>{t('rate_calendar.n_days').replace(':n', d)}</option>)}
                        </select>
                    </div>
                </div>

                <div className="bg-white rounded-lg border border-line overflow-x-auto">
                    <table className="text-xs border-collapse">
                        <thead>
                            <tr className="bg-surface-muted border-b border-line-soft">
                                <th className="sticky left-0 z-10 bg-surface-muted px-3 py-2 text-left text-[11px] font-medium text-zinc-500 min-w-[11rem]">{t('rate_calendar.plan')}</th>
                                {dates.map((d) => (
                                    <th key={d.date} className={`px-1.5 py-2 text-center font-medium border-l border-line-soft ${d.weekday >= 6 ? 'bg-zinc-100' : ''} ${d.date === businessDate ? 'text-zinc-900 underline underline-offset-4' : 'text-zinc-500'}`}>
                                        <div className="text-[10px] uppercase">{t(`rate_calendar.wd_${d.weekday}`)}</div>
                                        <div className="font-mono text-[11px]">{d.date.slice(8, 10)}/{d.date.slice(5, 7)}</div>
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {roomTypes.length === 0 && (
                                <tr><td colSpan={dates.length + 1} className="px-4 py-8 text-center text-zinc-400">{t('rates.no_room_types')}</td></tr>
                            )}
                            {roomTypes.map((rt) => (
                                <React.Fragment key={rt.id}>
                                    <tr className="border-t border-line-soft bg-surface-muted">
                                        <th className="sticky left-0 z-10 bg-surface-muted px-3 py-1.5 text-left text-[11px] font-semibold text-zinc-800">
                                            {rt.code} · {rt.name} {!rt.is_active && <span className="font-normal text-zinc-500">({t('rates.inactive')})</span>}
                                            <div className="font-normal text-[10px] text-zinc-500">{t('rate_calendar.available')}</div>
                                        </th>
                                        {rt.availability.map((a, i) => (
                                            <td key={dates[i].date} className={`px-1.5 py-1.5 text-center font-mono text-[11px] border-l border-line-soft ${a === 0 ? 'text-rose-700 font-semibold' : 'text-zinc-600'}`}>
                                                {a === null ? '–' : a}
                                            </td>
                                        ))}
                                    </tr>
                                    {rt.plans.length === 0 && (
                                        <tr><td colSpan={dates.length + 1} className="sticky left-0 px-3 py-2 text-[11px] text-zinc-400">{t('rate_calendar.no_plans')}</td></tr>
                                    )}
                                    {rt.plans.map((plan) => (
                                        <tr key={plan.id} className={`border-t border-line-soft ${plan.is_active ? '' : 'opacity-60'}`}>
                                            <th className="sticky left-0 z-10 bg-white px-3 py-1.5 text-left font-normal">
                                                <div className="font-mono text-[11px] font-semibold text-zinc-900">{plan.code}</div>
                                                <div className="text-[10px] text-zinc-500 truncate max-w-[10rem]">
                                                    {plan.parent_code ? t('rate_calendar.from_parent').replace(':parent', plan.parent_code) : plan.name}
                                                    {!plan.is_active && ` · ${t('rates.inactive')}`}
                                                </div>
                                            </th>
                                            {plan.cells.map((cell) => (
                                                <Cell key={cell.date} cell={cell} currency={currencyCode} compact={compact}
                                                    selected={isSelected(plan, cell)} onPick={() => pick(plan, cell)} t={t} />
                                            ))}
                                        </tr>
                                    ))}
                                </React.Fragment>
                            ))}
                        </tbody>
                    </table>
                </div>
                <p className="text-[11px] text-zinc-500">{t('rate_calendar.legend')}</p>

                <form ref={formRef} onSubmit={submit} className="bg-white rounded-lg border border-line p-4 space-y-4 text-xs scroll-mt-4">
                    <div>
                        <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('rate_calendar.bulk_title')}</h2>
                        <p className="mt-0.5 text-[11px] text-zinc-500">{t('rate_calendar.bulk_hint')}</p>
                    </div>

                    <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                        <fieldset className="space-y-2">
                            <legend className={labelCls}>{t('rate_calendar.plans')}</legend>
                            {roomTypes.filter((rt) => rt.plans.length > 0).map((rt) => (
                                <div key={rt.id}>
                                    <button type="button" onClick={() => toggleType(rt)} className="text-[11px] font-semibold text-zinc-700 hover:underline">{rt.code} · {rt.name}</button>
                                    <div className="mt-1 flex flex-wrap gap-1.5">
                                        {rt.plans.map((plan) => (
                                            <label key={plan.id} className={`inline-flex items-center gap-1.5 rounded-md border px-2 py-1 cursor-pointer ${data.rate_plan_ids.includes(plan.id) ? 'border-zinc-900 bg-zinc-900 text-white' : 'border-line-strong bg-white text-zinc-700'}`}>
                                                <input type="checkbox" className="sr-only" checked={data.rate_plan_ids.includes(plan.id)} onChange={() => togglePlan(plan.id)} />
                                                <span className="font-mono text-[11px]">{plan.code}</span>
                                            </label>
                                        ))}
                                    </div>
                                </div>
                            ))}
                            {allPlans.length === 0 && <p className="text-zinc-400">{t('rates.no_plans')}</p>}
                        </fieldset>

                        <div className="space-y-3">
                            <div className="grid grid-cols-2 gap-2">
                                <div>
                                    <label htmlFor="rc_start" className={labelCls}>{t('rate_calendar.from')}</label>
                                    <input id="rc_start" type="date" required value={data.start_date} onChange={(e) => form.setData('start_date', e.target.value)} className={`${inputCls} font-mono`} />
                                </div>
                                <div>
                                    <label htmlFor="rc_end" className={labelCls}>{t('rate_calendar.to')}</label>
                                    <input id="rc_end" type="date" required min={data.start_date} value={data.end_date} onChange={(e) => form.setData('end_date', e.target.value)} className={`${inputCls} font-mono`} />
                                </div>
                            </div>
                            <div>
                                <span className={labelCls}>{t('rate_calendar.weekdays')}</span>
                                <div className="flex flex-wrap gap-1">
                                    {WEEKDAYS.map((d) => (
                                        <button key={d} type="button" onClick={() => toggleDay(d)} aria-pressed={data.weekdays.includes(d)}
                                            className={`w-10 py-1 rounded-md border text-[11px] font-medium ${data.weekdays.includes(d) ? 'border-zinc-900 bg-zinc-900 text-white' : 'border-line-strong bg-white text-zinc-600'}`}>
                                            {t(`rate_calendar.wd_${d}`)}
                                        </button>
                                    ))}
                                </div>
                                <div className="mt-1.5 flex gap-1.5">
                                    <button type="button" onClick={() => form.setData('weekdays', [...WEEKDAYS])} className="text-[11px] text-zinc-600 hover:underline">{t('rate_calendar.all_days')}</button>
                                    <button type="button" onClick={() => form.setData('weekdays', [1, 2, 3, 4, 5])} className="text-[11px] text-zinc-600 hover:underline">{t('rate_calendar.weekdays_only')}</button>
                                    <button type="button" onClick={() => form.setData('weekdays', [5, 6])} className="text-[11px] text-zinc-600 hover:underline">{t('rate_calendar.weekend')}</button>
                                </div>
                            </div>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <div className="sm:col-span-2">
                                <NumberEdit label={`${t('rate_calendar.rate')} (${currencyCode})`} field="rate_override_minor" edits={data.edits} setEdit={setEdit} canClear min={0} step={1000} t={t} />
                            </div>
                            <NumberEdit label={t('rates.min_los')} field="min_los" edits={data.edits} setEdit={setEdit} canClear={false} min={1} step={1} t={t} />
                            <NumberEdit label={t('rates.max_los')} field="max_los" edits={data.edits} setEdit={setEdit} canClear min={1} step={1} t={t} />
                            <TriState label="CTA" field="closed_to_arrival" edits={data.edits} setEdit={setEdit} t={t} />
                            <TriState label="CTD" field="closed_to_departure" edits={data.edits} setEdit={setEdit} t={t} />
                            <TriState label={t('rate_calendar.stop_sell')} field="stop_sell" edits={data.edits} setEdit={setEdit} t={t} />
                        </div>
                    </div>

                    {errorList.length > 0 && (
                        <ul role="alert" className="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-[11px] text-rose-800 space-y-0.5">
                            {errorList.map(([key, message]) => <li key={key}>{message}</li>)}
                        </ul>
                    )}

                    <div className="flex flex-wrap items-center gap-3 border-t border-line-soft pt-3">
                        <span className="text-[11px] text-zinc-600">
                            {t('rate_calendar.summary').replace(':plans', data.rate_plan_ids.length).replace(':nights', nights)}
                        </span>
                        <button type="submit" disabled={!canSubmit} className={`ml-auto ${btnPrimary}`}>{t('rate_calendar.apply')}</button>
                    </div>
                </form>
            </div>
        </AppLayout>
    );
}
