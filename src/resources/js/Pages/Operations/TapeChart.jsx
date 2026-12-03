import React, { useState } from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import TapeChartGrid from '../../Components/TapeChartGrid';
import LanguageSwitcher from '../../Components/LanguageSwitcher';
import { useTapeChartRealtime } from '../../hooks/useTapeChartRealtime';

export default function TapeChart({
    property,
    matrix,
    openTickets = [],
    recentPayments = [],
    channels = [],
    locale = 'id',
    translations = {},
}) {
    const [activeTab, setActiveTab] = useState('tape_chart');
    const t = (key, fallback) => translations[key] || fallback;

    const { status: realtimeStatus, lastEvent } = useTapeChartRealtime(
        property?.tenant_id,
        property?.id
    );

    const ticketForm = useForm({
        room_id: matrix?.rooms?.[0]?.room_id || '',
        title: '',
        priority: 'medium',
        blocks_room: true,
        ooo_start_date: matrix?.start_date || '',
        ooo_end_date: matrix?.dates?.[1] || '',
    });

    const paymentForm = useForm({
        provider: 'xendit',
        amount_minor: 1500000,
        currency: 'IDR',
        customer_name: '',
        customer_email: '',
    });

    const handleMoveReservation = (reservationRoomId, targetRoomId) => {
        router.post(
            '/tape-chart/move',
            { reservation_room_id: reservationRoomId, target_room_id: targetRoomId },
            { preserveScroll: true }
        );
    };

    const handleDaysChange = (days) => {
        router.get('/tape-chart', { start_date: matrix.start_date, days }, { preserveState: true });
    };

    const submitTicket = (e) => {
        e.preventDefault();
        ticketForm.post('/operations/maintenance', {
            preserveScroll: true,
            onSuccess: () => ticketForm.reset('title'),
        });
    };

    const resolveTicket = (ticketId) => {
        router.post(`/operations/maintenance/${ticketId}/resolve`, {}, { preserveScroll: true });
    };

    const submitPayment = (e) => {
        e.preventDefault();
        paymentForm.post('/operations/payments', {
            preserveScroll: true,
            onSuccess: () => paymentForm.reset('customer_name', 'customer_email'),
        });
    };

    const pushAri = (channelId) => {
        router.post(
            `/operations/channels/${channelId}/push-ari`,
            { start_date: matrix.start_date, days: 14 },
            { preserveScroll: true }
        );
    };

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            <Head title={`${t('nav.tape_chart', 'Tape Chart')} — ${property?.name || 'Kala PMS'}`} />

            <header className="bg-white border-b border-slate-200 px-6 py-3 flex flex-wrap items-center justify-between gap-4">
                <div>
                    <div className="flex items-center gap-2">
                        <h1 className="text-lg font-bold text-slate-900">
                            {t('app.name', 'Kala Solutions PMS')} · {property?.name}
                        </h1>
                        <span
                            className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold ${
                                realtimeStatus === 'connected'
                                    ? 'bg-emerald-100 text-emerald-700'
                                    : 'bg-slate-100 text-slate-600'
                            }`}
                            title={lastEvent ? `Last event: ${lastEvent.action}` : 'Reverb WebSocket status'}
                        >
                            <span
                                className={`h-1.5 w-1.5 rounded-full ${
                                    realtimeStatus === 'connected' ? 'bg-emerald-500 animate-pulse' : 'bg-slate-400'
                                }`}
                            />
                            {realtimeStatus === 'connected' ? 'Reverb Live' : 'Reverb Standby'}
                        </span>
                    </div>
                    <p className="text-xs text-slate-500">
                        {property?.code} · {matrix?.room_count || 0} rooms · {matrix?.days || 30} days
                    </p>
                </div>

                <div className="flex items-center gap-3">
                    <nav className="flex items-center gap-1 bg-slate-100 p-1 rounded-lg text-xs font-medium">
                        {[
                            ['tape_chart', t('nav.tape_chart', 'Tape Chart')],
                            ['maintenance', `${t('nav.maintenance', 'Maintenance')} (${openTickets.length})`],
                            ['payments', 'Payments (Xendit/Flywire)'],
                            ['channels', `OTA Sync (${channels.length})`],
                        ].map(([id, label]) => (
                            <button
                                key={id}
                                type="button"
                                onClick={() => setActiveTab(id)}
                                className={`px-3 py-1.5 rounded-md transition ${
                                    activeTab === id
                                        ? 'bg-white text-slate-900 shadow-sm'
                                        : 'text-slate-600 hover:text-slate-900'
                                }`}
                            >
                                {label}
                            </button>
                        ))}
                    </nav>

                    <LanguageSwitcher currentLocale={locale} />
                </div>
            </header>

            <main className="max-w-7xl mx-auto p-6 space-y-6">
                {activeTab === 'tape_chart' && (
                    <section className="space-y-3">
                        <div className="flex items-center justify-between">
                            <h2 className="text-sm font-semibold text-slate-700">
                                {t('nav.tape_chart', 'Tape Chart')} ({matrix?.start_date})
                            </h2>
                            <div className="flex items-center gap-2 text-xs">
                                {[14, 30, 90].map((d) => (
                                    <button
                                        key={d}
                                        type="button"
                                        onClick={() => handleDaysChange(d)}
                                        className={`px-2.5 py-1 rounded border ${
                                            matrix?.days === d
                                                ? 'bg-slate-900 text-white border-slate-900'
                                                : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-100'
                                        }`}
                                    >
                                        {d}d
                                    </button>
                                ))}
                            </div>
                        </div>

                        <TapeChartGrid
                            dates={matrix?.dates || []}
                            rooms={matrix?.rooms || []}
                            onMoveReservation={handleMoveReservation}
                        />
                    </section>
                )}

                {activeTab === 'maintenance' && (
                    <section className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                        <form onSubmit={submitTicket} className="bg-white p-4 rounded-lg border border-slate-200 space-y-3">
                            <h2 className="text-sm font-semibold">{t('nav.maintenance', 'Maintenance & OOO')}</h2>
                            <div>
                                <label className="block text-xs text-slate-600 mb-1">Room</label>
                                <select
                                    value={ticketForm.data.room_id}
                                    onChange={(e) => ticketForm.setData('room_id', e.target.value)}
                                    className="w-full rounded border-slate-300 text-sm"
                                >
                                    {(matrix?.rooms || []).map((r) => (
                                        <option key={r.room_id} value={r.room_id}>
                                            {r.room_number} ({r.room_type_code})
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-xs text-slate-600 mb-1">Issue Title</label>
                                <input
                                    type="text"
                                    required
                                    value={ticketForm.data.title}
                                    onChange={(e) => ticketForm.setData('title', e.target.value)}
                                    className="w-full rounded border-slate-300 text-sm"
                                    placeholder="e.g. AC Repair"
                                />
                            </div>
                            <div className="grid grid-cols-2 gap-2">
                                <div>
                                    <label className="block text-xs text-slate-600 mb-1">OOO Start</label>
                                    <input
                                        type="date"
                                        value={ticketForm.data.ooo_start_date}
                                        onChange={(e) => ticketForm.setData('ooo_start_date', e.target.value)}
                                        className="w-full rounded border-slate-300 text-sm"
                                    />
                                </div>
                                <div>
                                    <label className="block text-xs text-slate-600 mb-1">OOO End</label>
                                    <input
                                        type="date"
                                        value={ticketForm.data.ooo_end_date}
                                        onChange={(e) => ticketForm.setData('ooo_end_date', e.target.value)}
                                        className="w-full rounded border-slate-300 text-sm"
                                    />
                                </div>
                            </div>
                            <button
                                type="submit"
                                disabled={ticketForm.processing}
                                className="w-full py-2 bg-slate-900 text-white rounded text-xs font-semibold hover:bg-slate-800"
                            >
                                {t('action.save', 'Save')}
                            </button>
                        </form>

                        <div className="lg:col-span-2 bg-white p-4 rounded-lg border border-slate-200">
                            <h2 className="text-sm font-semibold mb-3">Open Tickets</h2>
                            <div className="divide-y divide-slate-100">
                                {openTickets.length === 0 && (
                                    <p className="text-xs text-slate-500 py-4">No open maintenance tickets.</p>
                                )}
                                {openTickets.map((ticket) => (
                                    <div key={ticket.id} className="py-2.5 flex items-center justify-between text-xs">
                                        <div>
                                            <div className="font-semibold text-slate-800">{ticket.title}</div>
                                            <div className="text-slate-500">
                                                Room #{ticket.room_id} · {ticket.blocks_room ? 'OOO Block' : 'Non-blocking'}
                                            </div>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => resolveTicket(ticket.id)}
                                            className="px-3 py-1 bg-emerald-600 text-white rounded font-medium hover:bg-emerald-700"
                                        >
                                            {t('action.resolve', 'Resolve')}
                                        </button>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </section>
                )}

                {activeTab === 'payments' && (
                    <section className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                        <form onSubmit={submitPayment} className="bg-white p-4 rounded-lg border border-slate-200 space-y-3">
                            <h2 className="text-sm font-semibold">Create Payment Link</h2>
                            <div>
                                <label className="block text-xs text-slate-600 mb-1">Provider</label>
                                <select
                                    value={paymentForm.data.provider}
                                    onChange={(e) => {
                                        const prov = e.target.value;
                                        paymentForm.setData({
                                            ...paymentForm.data,
                                            provider: prov,
                                            currency: prov === 'flywire' ? 'USD' : 'IDR',
                                        });
                                    }}
                                    className="w-full rounded border-slate-300 text-sm"
                                >
                                    <option value="xendit">Xendit (Domestic IDR)</option>
                                    <option value="flywire">Flywire (International USD)</option>
                                </select>
                            </div>
                            <div>
                                <label className="block text-xs text-slate-600 mb-1">Amount (minor units)</label>
                                <input
                                    type="number"
                                    min="1"
                                    required
                                    value={paymentForm.data.amount_minor}
                                    onChange={(e) => paymentForm.setData('amount_minor', Number(e.target.value))}
                                    className="w-full rounded border-slate-300 text-sm"
                                />
                            </div>
                            <div>
                                <label className="block text-xs text-slate-600 mb-1">Guest Name</label>
                                <input
                                    type="text"
                                    value={paymentForm.data.customer_name}
                                    onChange={(e) => paymentForm.setData('customer_name', e.target.value)}
                                    className="w-full rounded border-slate-300 text-sm"
                                />
                            </div>
                            <button
                                type="submit"
                                disabled={paymentForm.processing}
                                className="w-full py-2 bg-slate-900 text-white rounded text-xs font-semibold hover:bg-slate-800"
                            >
                                Generate Link
                            </button>
                        </form>

                        <div className="lg:col-span-2 bg-white p-4 rounded-lg border border-slate-200 overflow-x-auto">
                            <h2 className="text-sm font-semibold mb-3">Recent Payment Links</h2>
                            <table className="w-full text-xs text-left">
                                <thead className="text-slate-500 border-b border-slate-200">
                                    <tr>
                                        <th className="py-2">Reference</th>
                                        <th className="py-2">Provider</th>
                                        <th className="py-2">Amount</th>
                                        <th className="py-2">Status</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {recentPayments.map((tx) => (
                                        <tr key={tx.id}>
                                            <td className="py-2 font-mono">{tx.external_reference}</td>
                                            <td className="py-2 uppercase">{tx.provider}</td>
                                            <td className="py-2">
                                                {tx.currency} {tx.amount_minor.toLocaleString()}
                                            </td>
                                            <td className="py-2">
                                                <span
                                                    className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${
                                                        tx.status === 'paid'
                                                            ? 'bg-emerald-100 text-emerald-700'
                                                            : 'bg-amber-100 text-amber-700'
                                                    }`}
                                                >
                                                    {tx.status}
                                                </span>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                )}

                {activeTab === 'channels' && (
                    <section className="bg-white p-4 rounded-lg border border-slate-200 space-y-3">
                        <h2 className="text-sm font-semibold">Connected OTA Channels</h2>
                        {channels.length === 0 && (
                            <p className="text-xs text-slate-500">No OTA channel connections configured yet.</p>
                        )}
                        <div className="divide-y divide-slate-100">
                            {channels.map((ch) => (
                                <div key={ch.id} className="py-3 flex items-center justify-between text-xs">
                                    <div>
                                        <div className="font-semibold text-slate-800">{ch.name}</div>
                                        <div className="text-slate-500">
                                            Code: {ch.channel_code} · Last sync: {ch.last_synced_at || 'Never'}
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => pushAri(ch.id)}
                                        className="px-3 py-1.5 bg-indigo-600 text-white rounded font-medium hover:bg-indigo-700"
                                    >
                                        Push 14d ARI
                                    </button>
                                </div>
                            ))}
                        </div>
                    </section>
                )}
            </main>
        </div>
    );
}
