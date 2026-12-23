import React, { useState } from 'react';
import { useForm, usePage } from '@inertiajs/react';
import BookingConfirmation from './BookingConfirmation';

function fmtMoney(minor, currency = 'IDR') {
    return `${currency} ${Number(minor || 0).toLocaleString('en-US')}`;
}

/** Laravel's XSRF cookie, which a plain fetch has to send back as a header. */
function xsrfToken() {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

function addDays(date, days) {
    const d = new Date(`${date}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + days);
    return d.toISOString().slice(0, 10);
}

/**
 * C8.4 step 3: the guest picks new dates, sees what the stay costs at today's prices and what
 * deposit is still due, then confirms. Checking the price changes nothing.
 */
function DateChangePanel({ property, booking, dateChange, cancellationAllowed }) {
    const { errors = {} } = usePage().props;
    const [dates, setDates] = useState({ check_in_date: booking.check_in_date, check_out_date: booking.check_out_date });
    const [quote, setQuote] = useState(null);
    const [problem, setProblem] = useState(null);
    const [checking, setChecking] = useState(false);
    const form = useForm({});
    const money = (minor) => fmtMoney(minor, property.currency_code);

    if (!dateChange || booking.status === 'cancelled') return null;

    if (!dateChange.allowed) {
        // When cancelling online is refused too, that message already tells the guest to contact the property.
        if (!cancellationAllowed) return null;

        return (
            <div className="bg-white rounded-xl border border-[#E7E5E0] p-5 text-xs text-zinc-600">{dateChange.message}</div>
        );
    }

    const pick = (field) => (e) => {
        setDates((d) => ({ ...d, [field]: e.target.value }));
        setQuote(null);
        setProblem(null);
    };

    const check = async (e) => {
        e.preventDefault();
        setChecking(true);
        setProblem(null);
        setQuote(null);
        try {
            const response = await fetch(dateChange.quote_url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify(dates),
            });
            const body = await response.json().catch(() => ({}));
            if (response.ok) {
                setQuote(body);
            } else if (response.status === 419 || response.status === 403) {
                setProblem('This page has expired. Please reload it and try again.');
            } else {
                const firstError = body.errors ? Object.values(body.errors).flat()[0] : null;
                setProblem(body.message && !body.errors ? body.message : firstError || 'These dates cannot be checked right now. Please try again.');
            }
        } catch {
            setProblem('These dates cannot be checked right now. Please try again.');
        } finally {
            setChecking(false);
        }
    };

    const confirm = () => {
        form.transform(() => ({ ...dates, expected_total_minor: quote.total_minor }));
        form.post(dateChange.change_url, {
            // On success the page scrolls up to the message; a refusal stays at the form.
            preserveScroll: 'errors',
            onSuccess: () => setQuote(null),
        });
    };

    const difference = quote ? quote.total_minor - quote.previous_total_minor : 0;
    const minCheckOut = addDays(dates.check_in_date || dateChange.min_check_in, 1);

    return (
        <div className="bg-white rounded-xl border border-[#E7E5E0] overflow-hidden">
            <div className="px-6 py-4 border-b border-[#ECEAE4] bg-[#FAFAF8]">
                <h2 className="text-sm font-semibold text-zinc-900">Change your dates</h2>
                <p className="mt-0.5 text-[11px] text-zinc-500">
                    {dateChange.free_until
                        ? `You can move this booking online until ${dateChange.free_until}, while cancellation is still free.`
                        : 'You can move this booking online while cancellation is still free.'}{' '}
                    The new stay is priced at today&apos;s rates.
                </p>
            </div>

            <div className="p-6 space-y-4 text-xs">
                <form onSubmit={check} className="grid grid-cols-1 sm:grid-cols-[1fr_1fr_auto] gap-3 items-end">
                    <label className="block">
                        <span className="block text-[11px] font-medium text-zinc-600 mb-1">Check-in</span>
                        <input
                            type="date"
                            required
                            min={dateChange.min_check_in}
                            value={dates.check_in_date}
                            onChange={pick('check_in_date')}
                            className="w-full rounded-md border border-[#E7E5E0] px-3 py-2 text-xs"
                        />
                    </label>
                    <label className="block">
                        <span className="block text-[11px] font-medium text-zinc-600 mb-1">Check-out</span>
                        <input
                            type="date"
                            required
                            min={minCheckOut}
                            max={addDays(dates.check_in_date || dateChange.min_check_in, dateChange.max_nights)}
                            value={dates.check_out_date}
                            onChange={pick('check_out_date')}
                            className="w-full rounded-md border border-[#E7E5E0] px-3 py-2 text-xs"
                        />
                    </label>
                    <button
                        type="submit"
                        disabled={checking}
                        className="px-4 py-2 rounded-md border border-zinc-300 bg-white text-xs font-semibold text-zinc-800 hover:bg-zinc-50 disabled:opacity-50"
                    >
                        {checking ? 'Checking…' : 'Check price'}
                    </button>
                </form>

                {problem && <p className="text-[11px] text-rose-700">{problem}</p>}
                {errors.dates && !quote && <p className="text-[11px] text-rose-700">{errors.dates}</p>}

                {quote && (
                    <div className="space-y-3">
                        <div className="rounded-lg border border-[#ECEAE4] bg-[#FAFAF8] p-4 space-y-2 font-mono">
                            <div className="flex justify-between text-zinc-500">
                                <span>Current dates</span>
                                <span className="line-through">{quote.previous_check_in_date} → {quote.previous_check_out_date}</span>
                            </div>
                            <div className="flex justify-between text-zinc-900 font-semibold">
                                <span>New dates</span>
                                <span>{quote.check_in_date} → {quote.check_out_date} · {quote.nights} night{quote.nights === 1 ? '' : 's'}</span>
                            </div>
                            <div className="flex justify-between text-zinc-600 border-t border-[#E7E5E0] pt-2">
                                <span>Current total</span>
                                <span>{money(quote.previous_total_minor)}</span>
                            </div>
                            <div className="flex justify-between text-zinc-900 font-semibold">
                                <span>New total</span>
                                <span>
                                    {money(quote.total_minor)}
                                    {difference !== 0 && (
                                        <span className={`ml-2 text-[11px] ${difference > 0 ? 'text-amber-700' : 'text-emerald-700'}`}>
                                            ({difference > 0 ? '+' : '−'}{money(Math.abs(difference))})
                                        </span>
                                    )}
                                </span>
                            </div>
                            <div className="flex justify-between text-zinc-600">
                                <span>Deposit for the new total</span>
                                <span>{money(quote.deposit_minor)}</span>
                            </div>
                            <div className="flex justify-between text-zinc-600">
                                <span>Paid so far</span>
                                <span>{money(quote.paid_minor)}</span>
                            </div>
                            <div className={`flex justify-between font-semibold border-t border-[#E7E5E0] pt-2 ${quote.pay_now_minor > 0 ? 'text-amber-800' : 'text-emerald-700'}`}>
                                <span>To pay online now</span>
                                <span>{quote.pay_now_minor > 0 ? money(quote.pay_now_minor) : 'Nothing'}</span>
                            </div>
                        </div>

                        {quote.promo && (
                            <p className={`text-[11px] ${quote.promo.kept ? 'text-emerald-700' : 'text-amber-800'}`}>
                                {quote.promo.kept
                                    ? `Your promo ${quote.promo.code} still applies: ${money(quote.promo.discount_minor)} off.`
                                    : `Your promo ${quote.promo.code} does not apply to these dates, so its discount is removed.`}
                            </p>
                        )}
                        {quote.room_changed && (
                            <p className="text-[11px] text-zinc-600">Your room is taken on some of these nights, so you will get another {booking.room_type} room.</p>
                        )}
                        <p className="text-[11px] text-zinc-500">
                            {quote.pay_now_minor > 0
                                ? 'After confirming, a payment link for this amount appears on this page and in your email. The rest is paid at the property.'
                                : 'The rest is paid at the property.'}
                            {quote.free_until ? ` Free cancellation for the new dates until ${quote.free_until}.` : ''}
                        </p>
                        {errors.dates && <p className="text-[11px] text-rose-700">{errors.dates}</p>}

                        <button
                            type="button"
                            onClick={confirm}
                            disabled={form.processing}
                            className="w-full sm:w-auto px-5 py-2.5 rounded-md bg-[#14171A] text-white text-xs font-semibold hover:bg-black disabled:opacity-50"
                        >
                            {form.processing ? 'Changing…' : 'Confirm new dates'}
                        </button>
                    </div>
                )}
            </div>
        </div>
    );
}

/** C8.4: what cancelling costs today, and the guest's confirmation to go ahead. */
function CancellationPanel({ property, booking, cancellation }) {
    const { errors = {} } = usePage().props;
    const form = useForm({ confirm: false });
    const money = (minor) => fmtMoney(minor, property.currency_code);

    if (!cancellation) return null;

    if (!cancellation.allowed) {
        if (booking.status === 'cancelled') return null;

        return (
            <div className="bg-white rounded-xl border border-[#E7E5E0] p-5 text-xs text-zinc-600">
                {cancellation.message}
                {errors.cancel && <p className="mt-2 text-rose-700">{errors.cancel}</p>}
            </div>
        );
    }

    const submit = (e) => {
        e.preventDefault();
        form.post(cancellation.url, { preserveScroll: 'errors' });
    };

    return (
        <form onSubmit={submit} className="bg-white rounded-xl border border-[#E7E5E0] overflow-hidden">
            <div className="px-6 py-4 border-b border-[#ECEAE4] bg-[#FAFAF8]">
                <h2 className="text-sm font-semibold text-zinc-900">Cancel this booking</h2>
                <p className="mt-0.5 text-[11px] text-zinc-500">
                    {cancellation.free
                        ? cancellation.free_until
                            ? `Free cancellation until ${cancellation.free_until}.`
                            : 'This booking can be cancelled free of charge.'
                        : 'The free cancellation period has passed. The fee below follows the terms of your booking.'}
                </p>
            </div>
            <div className="p-6 space-y-4 text-xs">
                <div className="rounded-lg border border-[#ECEAE4] bg-[#FAFAF8] p-4 space-y-2 font-mono">
                    <div className="flex justify-between text-zinc-700">
                        <span>Cancellation fee</span>
                        <span>{cancellation.fee_minor > 0 ? money(cancellation.fee_minor) : 'Free'}</span>
                    </div>
                    <div className="flex justify-between text-zinc-600">
                        <span>Paid so far</span>
                        <span>{money(cancellation.paid_minor)}</span>
                    </div>
                    {cancellation.refund_due_minor > 0 && (
                        <div className="flex justify-between text-emerald-700 font-semibold border-t border-[#E7E5E0] pt-2">
                            <span>To be refunded to you</span>
                            <span>{money(cancellation.refund_due_minor)}</span>
                        </div>
                    )}
                    {cancellation.owed_minor > 0 && (
                        <div className="flex justify-between text-amber-800 font-semibold border-t border-[#E7E5E0] pt-2">
                            <span>Fee still to be paid</span>
                            <span>{money(cancellation.owed_minor)}</span>
                        </div>
                    )}
                </div>
                {cancellation.refund_due_minor > 0 && (
                    <p className="text-[11px] text-zinc-500">
                        {property.name} returns this amount to you. Refunds are handled by the property, usually to the method you paid with.
                    </p>
                )}

                <label className="flex items-start gap-2 text-zinc-700">
                    <input type="checkbox" className="mt-0.5" checked={form.data.confirm} onChange={(e) => form.setData('confirm', e.target.checked)} />
                    <span>
                        I want to cancel booking <span className="font-mono font-semibold">{booking.confirmation_code}</span>
                        {cancellation.fee_minor > 0 ? ` and accept the cancellation fee of ${money(cancellation.fee_minor)}.` : '.'} This cannot be undone.
                    </span>
                </label>
                {(form.errors.confirm || errors.confirm) && <p className="text-[11px] text-rose-700">{form.errors.confirm || errors.confirm}</p>}
                {(form.errors.cancel || errors.cancel) && <p className="text-[11px] text-rose-700">{form.errors.cancel || errors.cancel}</p>}

                <button
                    type="submit"
                    disabled={!form.data.confirm || form.processing}
                    className="w-full sm:w-auto px-5 py-2.5 rounded-md bg-rose-700 text-white text-xs font-semibold hover:bg-rose-800 disabled:opacity-50"
                >
                    {form.processing ? 'Cancelling…' : 'Cancel booking'}
                </button>
            </div>
        </form>
    );
}

/** C8.4: the guest's own booking, opened through a signed link. */
export default function ManageBooking({ cancellation = null, date_change: dateChange = null, ...props }) {
    return (
        <BookingConfirmation {...props} mode="manage">
            <DateChangePanel
                property={props.property}
                booking={props.booking}
                dateChange={dateChange}
                cancellationAllowed={Boolean(cancellation?.allowed)}
            />
            <CancellationPanel property={props.property} booking={props.booking} cancellation={cancellation} />
            <p className="text-[11px] text-zinc-500 text-center">
                This page was opened with a personal link. Please do not share it.
            </p>
        </BookingConfirmation>
    );
}
