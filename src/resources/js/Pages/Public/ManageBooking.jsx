import React from 'react';
import { useForm, usePage } from '@inertiajs/react';
import BookingConfirmation from './BookingConfirmation';

function fmtMoney(minor, currency = 'IDR') {
    return `${currency} ${Number(minor || 0).toLocaleString('en-US')}`;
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
        form.post(cancellation.url, { preserveScroll: true });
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
export default function ManageBooking({ cancellation = null, ...props }) {
    return (
        <BookingConfirmation {...props} mode="manage">
            <CancellationPanel property={props.property} booking={props.booking} cancellation={cancellation} />
            <p className="text-[11px] text-zinc-500 text-center">
                This page was opened with a personal link. Please do not share it. To change your dates, contact {props.property.name}.
            </p>
        </BookingConfirmation>
    );
}
