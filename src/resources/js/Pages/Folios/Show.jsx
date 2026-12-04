import React, { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';

export default function Show({ folio, siblingFolios = [], entries = [], hasOpenShift, paymentLinks = [] }) {
    const [transferTarget, setTransferTarget] = useState({});
    const [reverseReason, setReverseReason] = useState({});

    const addonForm = useForm({
        description: '',
        amount_minor: '',
        apply_taxes: true,
    });

    const payForm = useForm({
        method: hasOpenShift ? 'cash' : 'edc',
        amount_minor: folio.balance_minor > 0 ? String(folio.balance_minor) : '',
        note: '',
    });

    const linkForm = useForm({
        provider: 'xendit',
        amount_minor: folio.balance_minor > 0 ? String(folio.balance_minor) : '',
    });

    const fmt = (val) => `${folio.currency_code} ${Number(val || 0).toLocaleString('id-ID')}`;

    const submitAddon = (e) => {
        e.preventDefault();
        addonForm.post(`/folios/${folio.id}/charges`, {
            preserveScroll: true,
            onSuccess: () => addonForm.reset('description', 'amount_minor'),
        });
    };

    const submitPayment = (e) => {
        e.preventDefault();
        payForm.post(`/folios/${folio.id}/payments`, {
            preserveScroll: true,
            onSuccess: () => payForm.reset('amount_minor', 'note'),
        });
    };

    const submitPaymentLink = (e) => {
        e.preventDefault();
        linkForm.post(`/folios/${folio.id}/payment-links`, {
            preserveScroll: true,
        });
    };

    const createSplit = () => router.post(`/folios/${folio.id}/split`);

    const transferEntry = (entryId) => {
        const targetId = transferTarget[entryId];
        if (!targetId) return;
        router.post(`/folios/entries/${entryId}/transfer`, { target_folio_id: targetId }, { preserveScroll: true });
    };

    const reverseEntry = (entryId) => {
        const reason = (reverseReason[entryId] || '').trim();
        if (reason.length < 3) return;
        router.post(`/folio-entries/${entryId}/reverse`, { reason }, { preserveScroll: true });
    };

    const otherFolios = siblingFolios.filter((f) => f.id !== folio.id);

    return (
        <AppLayout title={`Folio ${folio.folio_number}`}>
            <div className="space-y-6">
                {/* Header */}
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <div className="flex items-center gap-3">
                            <h2 className="text-xl font-bold text-slate-900">{folio.folio_number}</h2>
                            <span className={`rounded-full px-2.5 py-0.5 text-xs font-semibold uppercase ${
                                folio.status === 'settled' || folio.status === 'closed'
                                    ? 'bg-emerald-100 text-emerald-700'
                                    : 'bg-amber-100 text-amber-700'
                            }`}>
                                {folio.status}
                            </span>
                        </div>
                        <p className="mt-1 text-sm text-slate-500">
                            Guest: <strong className="text-slate-700">{folio.guest_name}</strong> &middot; Res: <strong>{folio.reservation_code}</strong>
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <Link href="/tape-chart" className="rounded border border-slate-300 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-100">
                            &larr; Tape Chart
                        </Link>
                        <button onClick={createSplit} type="button" className="rounded border border-indigo-300 bg-indigo-50 px-3 py-1.5 text-sm font-medium text-indigo-700 hover:bg-indigo-100">
                            + Split Folio
                        </button>
                        <a href={`/folios/${folio.id}/invoice`} target="_blank" rel="noreferrer" className="rounded bg-slate-900 px-4 py-1.5 text-sm font-medium text-white hover:bg-slate-800">
                            Print / PDF Invoice
                        </a>
                    </div>
                </div>

                {/* Split Folio Tabs */}
                {siblingFolios.length > 1 && (
                    <div className="flex flex-wrap gap-2 border-b border-slate-200 pb-2">
                        {siblingFolios.map((f) => (
                            <Link
                                key={f.id}
                                href={`/folios/${f.id}`}
                                className={`rounded-t px-4 py-2 text-sm font-medium ${
                                    f.id === folio.id
                                        ? 'bg-slate-900 text-white'
                                        : 'bg-white text-slate-600 hover:bg-slate-100 border border-slate-200'
                                }`}
                            >
                                {f.folio_number} ({fmt(f.balance_minor)})
                            </Link>
                        ))}
                    </div>
                )}

                {/* Balance & Forms */}
                <div className="grid grid-cols-1 gap-4 lg:grid-cols-4">
                    {/* Balance Card */}
                    <div className="rounded-lg border border-slate-200 bg-white p-5 flex flex-col justify-between">
                        <div>
                            <div className="text-xs font-semibold uppercase text-slate-500">Current Balance Due</div>
                            <div className={`mt-2 text-2xl font-bold ${folio.balance_minor > 0 ? 'text-rose-600' : 'text-emerald-600'}`}>
                                {fmt(folio.balance_minor)}
                            </div>
                        </div>
                        <p className="mt-4 text-xs text-slate-500">
                            Append-only ledger. Gunakan reversal atau transfer untuk koreksi.
                        </p>
                    </div>

                    {/* Add-on / Extra Charge Form */}
                    <form onSubmit={submitAddon} className="rounded-lg border border-slate-200 bg-white p-4 space-y-3">
                        <div className="text-sm font-semibold text-slate-900">Add-on / Extra Charge</div>
                        <input
                            type="text"
                            placeholder="e.g. Airport Pickup, Spa"
                            value={addonForm.data.description}
                            onChange={(e) => addonForm.setData('description', e.target.value)}
                            className="w-full rounded border border-slate-300 px-3 py-1.5 text-sm"
                            required
                        />
                        <div className="flex items-center gap-2">
                            <input
                                type="number"
                                min="1"
                                placeholder={`Amount (${folio.currency_code})`}
                                value={addonForm.data.amount_minor}
                                onChange={(e) => addonForm.setData('amount_minor', e.target.value)}
                                className="w-full rounded border border-slate-300 px-3 py-1.5 text-sm"
                                required
                            />
                            <label className="flex items-center gap-1.5 text-xs text-slate-600 whitespace-nowrap">
                                <input
                                    type="checkbox"
                                    checked={addonForm.data.apply_taxes}
                                    onChange={(e) => addonForm.setData('apply_taxes', e.target.checked)}
                                />
                                + Tax
                            </label>
                        </div>
                        <button type="submit" disabled={addonForm.processing} className="w-full rounded bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50">
                            Post Add-on
                        </button>
                    </form>

                    {/* Record Payment Form */}
                    <form onSubmit={submitPayment} className="rounded-lg border border-slate-200 bg-white p-4 space-y-3">
                        <div className="text-sm font-semibold text-slate-900">Record Offline Payment</div>
                        <div className="flex gap-2">
                            <select
                                value={payForm.data.method}
                                onChange={(e) => payForm.setData('method', e.target.value)}
                                className="rounded border border-slate-300 px-2 py-1.5 text-sm"
                            >
                                <option value="edc">EDC / Card</option>
                                <option value="cash" disabled={!hasOpenShift}>
                                    Cash {!hasOpenShift ? '(No Shift)' : ''}
                                </option>
                            </select>
                            <input
                                type="number"
                                min="1"
                                placeholder="Amount"
                                value={payForm.data.amount_minor}
                                onChange={(e) => payForm.setData('amount_minor', e.target.value)}
                                className="w-full rounded border border-slate-300 px-3 py-1.5 text-sm"
                                required
                            />
                        </div>
                        <input
                            type="text"
                            placeholder="Note (optional)"
                            value={payForm.data.note}
                            onChange={(e) => payForm.setData('note', e.target.value)}
                            className="w-full rounded border border-slate-300 px-3 py-1.5 text-sm"
                        />
                        <button type="submit" disabled={payForm.processing} className="w-full rounded bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-700 disabled:opacity-50">
                            Record Payment
                        </button>
                    </form>

                    {/* Online Payment Link Form (Xendit / Flywire) */}
                    <form onSubmit={submitPaymentLink} className="rounded-lg border border-slate-200 bg-white p-4 space-y-3">
                        <div className="text-sm font-semibold text-slate-900">Online Payment Link</div>
                        <select
                            value={linkForm.data.provider}
                            onChange={(e) => linkForm.setData('provider', e.target.value)}
                            className="w-full rounded border border-slate-300 px-2.5 py-1.5 text-sm"
                        >
                            <option value="xendit">Xendit (IDR / QRIS / VA)</option>
                            <option value="flywire">Flywire (International)</option>
                        </select>
                        <input
                            type="number"
                            min="1"
                            placeholder={`Amount (${folio.currency_code})`}
                            value={linkForm.data.amount_minor}
                            onChange={(e) => linkForm.setData('amount_minor', e.target.value)}
                            className="w-full rounded border border-slate-300 px-3 py-1.5 text-sm"
                            required
                        />
                        <button type="submit" disabled={linkForm.processing} className="w-full rounded bg-teal-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-teal-700 disabled:opacity-50">
                            Generate Payment Link
                        </button>
                    </form>
                </div>

                {/* Online Payment Links List */}
                {paymentLinks.length > 0 && (
                    <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                        <div className="border-b border-slate-200 px-4 py-2.5 text-sm font-semibold text-slate-800">
                            Generated Online Payment Links
                        </div>
                        <table className="w-full text-left text-sm">
                            <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-500">
                                <tr>
                                    <th className="px-4 py-2">Provider</th>
                                    <th className="px-4 py-2">Reference</th>
                                    <th className="px-4 py-2 text-right">Amount</th>
                                    <th className="px-4 py-2">Status</th>
                                    <th className="px-4 py-2 text-right">Checkout URL</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {paymentLinks.map((tx) => (
                                    <tr key={tx.id}>
                                        <td className="px-4 py-2 uppercase font-semibold text-xs">{tx.provider}</td>
                                        <td className="px-4 py-2 font-mono text-xs">{tx.external_reference}</td>
                                        <td className="px-4 py-2 text-right font-mono">{tx.currency} {Number(tx.amount_minor).toLocaleString('id-ID')}</td>
                                        <td className="px-4 py-2">
                                            <span className={`rounded px-2 py-0.5 text-xs font-semibold uppercase ${
                                                tx.status === 'paid' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'
                                            }`}>
                                                {tx.status}
                                            </span>
                                        </td>
                                        <td className="px-4 py-2 text-right">
                                            {tx.checkout_url ? (
                                                <a href={tx.checkout_url} target="_blank" rel="noreferrer" className="text-teal-700 underline text-xs font-medium">
                                                    Open Checkout &nearr;
                                                </a>
                                            ) : '-'}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {/* Ledger Table */}
                <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-500">
                            <tr>
                                <th className="px-4 py-3">Date</th>
                                <th className="px-4 py-3">Type</th>
                                <th className="px-4 py-3">Description</th>
                                <th className="px-4 py-3 text-right">Amount</th>
                                <th className="px-4 py-3 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {entries.length === 0 && (
                                <tr>
                                    <td colSpan="5" className="px-4 py-6 text-center text-slate-400">Belum ada entri pada folio ini.</td>
                                </tr>
                            )}
                            {entries.map((e) => (
                                <tr key={e.id} className="hover:bg-slate-50">
                                    <td className="px-4 py-2.5 whitespace-nowrap">{e.business_date}</td>
                                    <td className="px-4 py-2.5">
                                        <span className="rounded bg-slate-100 px-2 py-0.5 text-xs font-medium uppercase text-slate-600">
                                            {e.entry_type}
                                        </span>
                                    </td>
                                    <td className="px-4 py-2.5">
                                        <div>{e.description}</div>
                                        {e.reason && <div className="text-xs text-slate-400">Reason: {e.reason}</div>}
                                    </td>
                                    <td className={`px-4 py-2.5 text-right font-mono font-medium ${e.amount_minor < 0 ? 'text-emerald-600' : 'text-slate-900'}`}>
                                        {fmt(e.amount_minor)}
                                    </td>
                                    <td className="px-4 py-2.5 text-right">
                                        <div className="flex flex-wrap items-center justify-end gap-2">
                                            {otherFolios.length > 0 && e.amount_minor > 0 && e.entry_type !== 'reversal' && (
                                                <div className="flex items-center gap-1">
                                                    <select
                                                        value={transferTarget[e.id] || ''}
                                                        onChange={(ev) => setTransferTarget({ ...transferTarget, [e.id]: ev.target.value })}
                                                        className="rounded border border-slate-300 px-1.5 py-1 text-xs"
                                                    >
                                                        <option value="">Transfer to...</option>
                                                        {otherFolios.map((of) => (
                                                            <option key={of.id} value={of.id}>{of.folio_number}</option>
                                                        ))}
                                                    </select>
                                                    <button
                                                        type="button"
                                                        onClick={() => transferEntry(e.id)}
                                                        className="rounded bg-slate-200 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-300"
                                                    >
                                                        Move
                                                    </button>
                                                </div>
                                            )}
                                            {e.entry_type !== 'reversal' && !e.reversed_entry_id && (
                                                <div className="flex items-center gap-1">
                                                    <input
                                                        type="text"
                                                        placeholder="Reverse reason"
                                                        value={reverseReason[e.id] || ''}
                                                        onChange={(ev) => setReverseReason({ ...reverseReason, [e.id]: ev.target.value })}
                                                        className="w-28 rounded border border-slate-300 px-2 py-1 text-xs"
                                                    />
                                                    <button
                                                        type="button"
                                                        onClick={() => reverseEntry(e.id)}
                                                        className="rounded bg-rose-100 px-2 py-1 text-xs font-medium text-rose-700 hover:bg-rose-200"
                                                    >
                                                        Reverse
                                                    </button>
                                                </div>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}