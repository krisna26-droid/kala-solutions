import React from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import FlashBanner from '../../Components/FlashBanner';

function fmtMoney(minor, currency = 'IDR') {
    return `${currency} ${Number(minor || 0).toLocaleString('en-US')}`;
}

const STATUS_TONE = {
    pending: 'bg-amber-50 text-amber-800 border-amber-200',
    paid: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    expired: 'bg-zinc-100 text-zinc-600 border-zinc-200',
};

/** Local demos and QA: stands in for the gateway's checkout when no gateway keys are set. */
export default function SimulatedPayment({ payment }) {
    const form = useForm({});
    const pending = payment.status === 'pending';
    const base = `/payments/simulated/${encodeURIComponent(payment.reference)}`;

    return (
        <div className="min-h-screen bg-surface-hover text-zinc-900">
            <Head title={`Payment ${payment.reference}`} />

            <div className="bg-amber-100 border-b border-amber-200 text-amber-900 text-[12px] text-center px-4 py-2">
                Simulated checkout for local demos. No real money moves and no card details are asked.
            </div>

            <main className="max-w-md mx-auto px-4 sm:px-6 py-10 space-y-4">
                <FlashBanner />

                <div className="bg-white rounded-xl border border-line overflow-hidden">
                    <div className="px-6 py-5 border-b border-line-soft bg-surface-muted flex items-start justify-between gap-3">
                        <div>
                            <div className="text-[12px] uppercase tracking-wider font-semibold text-zinc-500">{payment.provider} · test payment</div>
                            <div className="mt-0.5 text-sm font-semibold text-zinc-900">{payment.property_name}</div>
                            {payment.guest_name && <div className="text-xs text-zinc-500">{payment.guest_name}</div>}
                        </div>
                        <span className={`px-2.5 py-1 rounded-md border font-mono text-[12px] font-semibold uppercase ${STATUS_TONE[payment.status] ?? STATUS_TONE.expired}`}>
                            {payment.status}
                        </span>
                    </div>

                    <div className="p-6 space-y-5">
                        <div>
                            <div className="text-[12px] text-zinc-500">Amount</div>
                            <div className="text-2xl font-mono font-bold text-zinc-900">{fmtMoney(payment.amount_minor, payment.currency)}</div>
                            <div className="mt-1 text-[12px] text-zinc-500 font-mono">Ref {payment.reference}</div>
                            {payment.confirmation_code && (
                                <div className="text-[12px] text-zinc-500">Booking <span className="font-mono">{payment.confirmation_code}</span></div>
                            )}
                        </div>

                        {pending ? (
                            <div className="flex flex-col sm:flex-row gap-2">
                                <button
                                    type="button"
                                    disabled={form.processing}
                                    onClick={() => form.post(`${base}/pay`)}
                                    className="flex-1 py-2.5 rounded-md bg-zinc-900 text-white text-xs font-semibold hover:bg-zinc-800 disabled:opacity-50"
                                >
                                    {form.processing ? 'Processing…' : `Pay ${fmtMoney(payment.amount_minor, payment.currency)}`}
                                </button>
                                <button
                                    type="button"
                                    disabled={form.processing}
                                    onClick={() => form.post(`${base}/expire`, { preserveScroll: true })}
                                    className="py-2.5 px-4 rounded-md border border-line-strong text-xs font-medium text-zinc-700 hover:bg-surface-muted disabled:opacity-50"
                                >
                                    Let the link expire
                                </button>
                            </div>
                        ) : (
                            <p className="text-xs text-zinc-600">
                                {payment.status === 'paid' ? 'This payment has been received.' : 'This payment link is no longer open.'}
                            </p>
                        )}

                        {payment.return_url && (
                            <Link href={payment.return_url} className="inline-block text-xs text-zinc-900 font-medium underline underline-offset-2">
                                Back to the booking
                            </Link>
                        )}
                    </div>
                </div>
            </main>
        </div>
    );
}
