import React from 'react';
import { Head, Link } from '@inertiajs/react';
import FlashBanner from '../../Components/FlashBanner';
import PublicPolicySummary from '../../Components/PublicPolicySummary';
import StayRules from '../../Components/StayRules';

function fmtMoney(minor, currency = 'IDR') {
    return `${currency} ${Number(minor || 0).toLocaleString('en-US')}`;
}

const PRICING_LABELS = {
    per_stay: 'per stay',
    per_night: 'per night',
    per_guest: 'per guest',
    per_guest_per_night: 'per guest per night',
};

/**
 * The guest's view of a booking. `mode="manage"` is the signed manage page (C8.4), which can add
 * guest actions below the summary through `children`.
 */
export default function BookingConfirmation({ property, booking, payment, policy = null, mode = 'confirmation', children = null }) {
    const managing = mode === 'manage';
    const isPaid = booking.is_paid;
    const depositMet = booking.deposit_minor > 0 && booking.paid_minor >= booking.deposit_minor;
    const badge = isPaid
        ? { text: 'Paid in Full', tone: 'bg-emerald-50 text-emerald-800 border-emerald-200' }
        : depositMet
            ? { text: 'Deposit Paid', tone: 'bg-emerald-50 text-emerald-800 border-emerald-200' }
            : booking.deposit_minor === 0
                ? { text: 'Pay at Property', tone: 'bg-zinc-50 text-zinc-700 border-zinc-200' }
                : { text: 'Awaiting Payment', tone: 'bg-amber-50 text-amber-800 border-amber-200' };

    return (
        <div className="min-h-screen bg-[#F6F5F1] text-zinc-900">
            <Head title={`${managing ? 'Manage booking' : 'Confirmation'} ${booking.confirmation_code} · ${property.name}`} />

            <header className="bg-[#14171A] text-white border-b border-zinc-800">
                <div className="max-w-3xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between">
                    <div>
                        <div className="text-sm sm:text-base font-semibold tracking-tight">{property.name}</div>
                        <div className="text-[11px] text-zinc-400">{managing ? 'Manage Your Booking' : 'Reservation Confirmation'}</div>
                    </div>
                    <Link
                        href={`/book/${property.code}`}
                        className="text-xs text-zinc-300 hover:text-white underline underline-offset-4"
                    >
                        Back to Rooms
                    </Link>
                </div>
            </header>

            <main className="max-w-3xl mx-auto px-4 sm:px-6 py-8 space-y-5">
                <FlashBanner />

                <div className="bg-white rounded-xl border border-[#E7E5E0] overflow-hidden">
                    <div className="px-6 py-5 border-b border-[#ECEAE4] flex flex-wrap items-center justify-between gap-3 bg-[#FAFAF8]">
                        <div>
                            <div className="text-[11px] uppercase tracking-wider font-semibold text-zinc-500">
                                Confirmation Code
                            </div>
                            <div className="text-xl font-mono font-bold text-zinc-900 mt-0.5">
                                {booking.confirmation_code}
                            </div>
                        </div>
                        <span
                            className={`px-3 py-1 rounded-md border font-mono text-xs font-semibold uppercase ${badge.tone}`}
                        >
                            {badge.text}
                        </span>
                    </div>

                    <div className="p-6 space-y-5 text-xs">
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <div className="text-[11px] text-zinc-500">Guest</div>
                                <div className="font-semibold text-zinc-900 mt-0.5">{booking.guest_name}</div>
                                <div className="text-zinc-500">{booking.guest_email}</div>
                            </div>
                            <div>
                                <div className="text-[11px] text-zinc-500">Accommodation</div>
                                <div className="font-semibold text-zinc-900 mt-0.5">{booking.room_type}</div>
                                <div className="text-zinc-500 font-mono">Room {booking.room_number}</div>
                            </div>
                            <div>
                                <div className="text-[11px] text-zinc-500">Stay Dates</div>
                                <div className="font-mono font-medium text-zinc-900 mt-0.5">
                                    {booking.check_in_date} &rarr; {booking.check_out_date} ({booking.nights} night{booking.nights > 1 ? 's' : ''})
                                </div>
                            </div>
                            <div>
                                <div className="text-[11px] text-zinc-500">Reservation Status</div>
                                <div className="font-mono uppercase font-medium text-zinc-900 mt-0.5">{booking.status}</div>
                            </div>
                        </div>

                        {booking.addons?.length > 0 && (
                            <div>
                                <div className="text-[11px] text-zinc-500 mb-1.5">Extras</div>
                                <ul className="divide-y divide-[#F1EFEA] rounded-lg border border-[#ECEAE4]">
                                    {booking.addons.map((addon) => (
                                        <li key={addon.id} className="flex items-center justify-between gap-3 px-3 py-2">
                                            <div>
                                                <div className="font-medium text-zinc-900">{addon.name}</div>
                                                <div className="text-[11px] text-zinc-500">
                                                    {addon.quantity} × {fmtMoney(addon.unit_price_minor, property.currency_code)} · {PRICING_LABELS[addon.pricing] ?? addon.pricing}
                                                </div>
                                            </div>
                                            <span className="font-mono text-zinc-900">{fmtMoney(addon.subtotal_minor, property.currency_code)}</span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}

                        {booking.promo && (
                            <div className="flex items-center justify-between gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-emerald-800">
                                <span>
                                    Promo <span className="font-mono font-semibold">{booking.promo.code}</span>
                                    {booking.promo.name ? ` (${booking.promo.name})` : ''}, already taken off the room price
                                </span>
                                <span className="font-mono">−{fmtMoney(booking.promo.discount_minor, property.currency_code)}</span>
                            </div>
                        )}

                        {/* Folio Summary */}
                        <div className="rounded-lg border border-[#ECEAE4] bg-[#FAFAF8] p-4 space-y-2 font-mono">
                            <div className="flex justify-between text-zinc-600">
                                <span>{booking.addons?.length > 0 ? 'Room & Extras' : 'Room Charges'}</span>
                                <span>{fmtMoney(booking.charges_minor, property.currency_code)}</span>
                            </div>
                            <div className="flex justify-between text-zinc-600">
                                <span>Taxes &amp; Service Charge</span>
                                <span>{fmtMoney(booking.taxes_minor, property.currency_code)}</span>
                            </div>
                            <div className="flex justify-between text-zinc-900 font-semibold border-t border-[#E7E5E0] pt-2">
                                <span>Grand Total</span>
                                <span>{fmtMoney(booking.total_minor, property.currency_code)}</span>
                            </div>
                            {booking.deposit_minor !== booking.total_minor && (
                                <div className="flex justify-between text-zinc-600">
                                    <span>Due when booking</span>
                                    <span>{fmtMoney(booking.deposit_minor, property.currency_code)}</span>
                                </div>
                            )}
                            <div className="flex justify-between text-emerald-700">
                                <span>Paid</span>
                                <span>{fmtMoney(booking.paid_minor, property.currency_code)}</span>
                            </div>
                            <div className="flex justify-between text-zinc-900 font-bold border-t border-[#E7E5E0] pt-2">
                                <span>Balance Due</span>
                                <span>{fmtMoney(booking.balance_minor, property.currency_code)}</span>
                            </div>
                        </div>

                        {/* Payment CTA */}
                        <PublicPolicySummary policy={policy} />
                        <StayRules rules={property.stay_rules} currency={property.currency_code} />

                        {!isPaid && payment?.checkout_url && payment.status !== 'paid' && (
                            <div className="pt-2 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
                                <div className="text-[11px] text-zinc-500">
                                    Ref: <span className="font-mono text-zinc-700">{payment.external_reference}</span>
                                </div>
                                <a
                                    href={payment.checkout_url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex items-center justify-center px-5 py-2.5 rounded-md bg-zinc-900 text-white text-xs font-semibold hover:bg-zinc-800"
                                >
                                    Pay Now via {payment.provider.toUpperCase()} &#8599;
                                </a>
                            </div>
                        )}
                    </div>
                </div>

                {children}

                {!managing && (
                    <p className="text-[11px] text-zinc-500 text-center">
                        Need to review this booking later?{' '}
                        <Link href={`/book/${property.code}/manage`} className="text-zinc-900 font-medium underline underline-offset-2">Manage your booking</Link>
                        {' '}with your confirmation code and email.
                    </p>
                )}
            </main>
        </div>
    );
}
