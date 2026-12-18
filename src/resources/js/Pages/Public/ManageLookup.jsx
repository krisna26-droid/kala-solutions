import React from 'react';
import { Head, Link, useForm } from '@inertiajs/react';

const inputCls =
    'w-full rounded-md border border-[#DCD9D0] bg-white px-3 py-2 text-base sm:text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

/** C8.4: a guest finds their booking with the confirmation code and the email they booked with. */
export default function ManageLookup({ property }) {
    const form = useForm({ confirmation_code: '', email: '' });

    const submit = (e) => {
        e.preventDefault();
        form.post(`/book/${property.code}/manage`, { preserveScroll: true });
    };

    return (
        <div className="min-h-screen bg-[#F6F5F1] text-zinc-900">
            <Head title={`Manage your booking · ${property.name}`} />

            <header className="bg-[#14171A] text-white border-b border-zinc-800">
                <div className="max-w-3xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between">
                    <div>
                        <div className="text-sm sm:text-base font-semibold tracking-tight">{property.name}</div>
                        <div className="text-[11px] text-zinc-400">Manage Your Booking</div>
                    </div>
                    <Link href={`/book/${property.code}`} className="text-xs text-zinc-300 hover:text-white underline underline-offset-4">
                        Back to Rooms
                    </Link>
                </div>
            </header>

            <main className="max-w-md mx-auto px-4 sm:px-6 py-10">
                <form onSubmit={submit} className="bg-white rounded-xl border border-[#E7E5E0] p-6 space-y-4">
                    <div>
                        <h1 className="text-sm font-semibold text-zinc-900">Find your booking</h1>
                        <p className="mt-1 text-xs text-zinc-500">
                            Enter the confirmation code from your booking email and the email address you booked with.
                        </p>
                    </div>
                    <div>
                        <label htmlFor="confirmation_code" className="block text-[11px] font-medium text-zinc-500 mb-1">Confirmation code</label>
                        <input
                            id="confirmation_code"
                            type="text"
                            required
                            maxLength={40}
                            autoComplete="off"
                            placeholder={`${property.code}-XXXXXXXX`}
                            value={form.data.confirmation_code}
                            onChange={(e) => form.setData('confirmation_code', e.target.value.toUpperCase())}
                            className={`${inputCls} font-mono uppercase`}
                        />
                        {form.errors.confirmation_code && <p className="mt-1 text-[11px] text-rose-700">{form.errors.confirmation_code}</p>}
                    </div>
                    <div>
                        <label htmlFor="email" className="block text-[11px] font-medium text-zinc-500 mb-1">Email</label>
                        <input
                            id="email"
                            type="email"
                            required
                            maxLength={190}
                            autoComplete="email"
                            value={form.data.email}
                            onChange={(e) => form.setData('email', e.target.value)}
                            className={inputCls}
                        />
                        {form.errors.email && <p className="mt-1 text-[11px] text-rose-700">{form.errors.email}</p>}
                    </div>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="w-full py-2.5 rounded-md bg-zinc-900 text-white text-xs font-semibold hover:bg-zinc-800 disabled:opacity-50"
                    >
                        {form.processing ? 'Looking up…' : 'Find my booking'}
                    </button>
                </form>
            </main>
        </div>
    );
}
