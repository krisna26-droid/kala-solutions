import React, { useMemo, useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import FormErrors from '../../Components/FormErrors';
import ReservationStatus from '../../Components/ReservationStatus';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, useI18n } from '../../i18n';

export default function ReservationsIndex({ reservations, rooms }) {
    const { t } = useI18n();
    const [query, setQuery] = useState('');
    const [statusFilter, setStatusFilter] = useState('all');

    const { activeProperty } = usePage().props;
    const defaultIn = activeProperty?.current_business_date || new Date().toISOString().slice(0, 10);
    const defaultOut = (() => { const d = new Date(`${defaultIn}T00:00:00Z`); d.setUTCDate(d.getUTCDate() + 2); return d.toISOString().slice(0, 10); })();

    const { data, setData, post, processing, reset, errors } = useForm({
        first_name: '',
        last_name: '',
        email: '',
        doc_type: 'PASSPORT',
        issuing_country: 'ID',
        id_number: '',
        room_id: rooms[0]?.id || '',
        check_in_date: defaultIn,
        check_out_date: defaultOut,
    });

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        return reservations.filter((r) => {
            if (statusFilter !== 'all' && r.status !== statusFilter) return false;
            if (!q) return true;
            return (
                String(r.confirmation_code || '').toLowerCase().includes(q) ||
                String(r.guest_name || '').toLowerCase().includes(q) ||
                String(r.room_number || '').toLowerCase().includes(q)
            );
        });
    }, [reservations, query, statusFilter]);

    const submit = (e) => {
        e.preventDefault();
        post('/reservations', { onSuccess: () => reset('first_name', 'last_name', 'email', 'id_number') });
    };

    const inputCls =
        'w-full px-2.5 py-1.5 rounded-md border border-[#DCD9D0] bg-white text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

    return (
        <AppLayout title={t('reservations.title')}>
            <div className="grid grid-cols-1 xl:grid-cols-12 gap-5 items-start">
                {/* New Booking Drawer Card */}
                <div className="xl:col-span-4 bg-white rounded-lg border border-[#E7E5E0] p-5">
                    <div className="flex items-center justify-between mb-4">
                        <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-800">
                            {t('reservations.new_booking')}
                        </h2>
                        <span className="text-[11px] text-zinc-400">Walk-in / Direct</span>
                    </div>
                    <form onSubmit={submit} className="space-y-3 text-xs">
                        <FormErrors errors={errors} />
                        <div className="grid grid-cols-2 gap-2">
                            <div>
                                <label className="block text-[11px] text-zinc-500 mb-1">First Name</label>
                                <input placeholder="e.g. Putu" value={data.first_name} onChange={(e) => setData('first_name', e.target.value)} className={inputCls} required />
                            </div>
                            <div>
                                <label className="block text-[11px] text-zinc-500 mb-1">Last Name</label>
                                <input placeholder="e.g. Mahendra" value={data.last_name} onChange={(e) => setData('last_name', e.target.value)} className={inputCls} required />
                            </div>
                        </div>
                        <div>
                            <label className="block text-[11px] text-zinc-500 mb-1">Guest Email</label>
                            <input type="email" placeholder="guest@domain.com (optional)" value={data.email} onChange={(e) => setData('email', e.target.value)} className={inputCls} />
                        </div>
                        <div className="grid grid-cols-3 gap-2">
                            <div>
                                <label className="block text-[11px] text-zinc-500 mb-1">ID Type</label>
                                <select value={data.doc_type} onChange={(e) => setData('doc_type', e.target.value)} className={inputCls}>
                                    <option value="PASSPORT">PASSPORT</option>
                                    <option value="KTP">KTP</option>
                                </select>
                            </div>
                            <div>
                                <label className="block text-[11px] text-zinc-500 mb-1">ISO2</label>
                                <input placeholder="ID" maxLength={2} value={data.issuing_country} onChange={(e) => setData('issuing_country', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                            </div>
                            <div>
                                <label className="block text-[11px] text-zinc-500 mb-1">Doc Number</label>
                                <input placeholder="Encrypted" value={data.id_number} onChange={(e) => setData('id_number', e.target.value)} className={`${inputCls} font-mono`} />
                            </div>
                        </div>
                        <div>
                            <label className="block text-[11px] text-zinc-500 mb-1">Assign Room</label>
                            <select value={data.room_id} onChange={(e) => setData('room_id', e.target.value)} className={inputCls}>
                                {rooms.map((r) => <option key={r.id} value={r.id}>{r.label}</option>)}
                            </select>
                        </div>
                        <div className="grid grid-cols-2 gap-2">
                            <div>
                                <label className="block text-[11px] text-zinc-500 mb-1">Check-in</label>
                                <input type="date" value={data.check_in_date} onChange={(e) => setData('check_in_date', e.target.value)} className={`${inputCls} font-mono`} required />
                            </div>
                            <div>
                                <label className="block text-[11px] text-zinc-500 mb-1">Check-out</label>
                                <input type="date" value={data.check_out_date} onChange={(e) => setData('check_out_date', e.target.value)} className={`${inputCls} font-mono`} required />
                            </div>
                        </div>
                        <button
                            type="submit"
                            disabled={processing}
                            className="w-full py-2 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-xs font-medium transition-colors disabled:opacity-50"
                        >
                            Create Reservation
                        </button>
                    </form>
                </div>

                {/* Reservation Ledger Table */}
                <div className="xl:col-span-8 bg-white rounded-lg border border-[#E7E5E0] overflow-hidden">
                    <div className="px-4 py-3 border-b border-[#ECEAE4] flex flex-wrap items-center justify-between gap-3">
                        <div className="flex flex-wrap items-center gap-1.5">
                            {[
                                ['all', t('reservations.all')],
                                ['checked_in', t('reservations.in_house')],
                                ['confirmed', t('reservations.confirmed')],
                                ['checked_out', t('reservations.checked_out')],
                                ['cancelled', t('reservations.cancelled')],
                            ].map(([val, lbl]) => (
                                <button
                                    key={val}
                                    type="button"
                                    onClick={() => setStatusFilter(val)}
                                    className={`px-2.5 py-1 rounded-md text-[11px] font-medium transition-colors ${
                                        statusFilter === val
                                            ? 'bg-zinc-900 text-white'
                                            : 'text-zinc-600 hover:bg-zinc-100'
                                    }`}
                                >
                                    {lbl}
                                </button>
                            ))}
                        </div>
                        <input
                            type="search"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder={t('reservations.search')}
                            className="w-56 px-2.5 py-1 rounded-md border border-[#DCD9D0] text-xs placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900"
                        />
                    </div>

                    <div className="overflow-x-auto">
                        <table className="w-full text-xs">
                            <thead>
                                <tr className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-left text-[11px] font-medium text-zinc-500">
                                    <th className="px-4 py-2.5">{t('reservations.col_code')}</th>
                                    <th className="px-4 py-2.5">{t('reservations.col_guest')}</th>
                                    <th className="px-4 py-2.5">{t('reservations.col_dates')}</th>
                                    <th className="px-4 py-2.5">{t('reservations.col_status')}</th>
                                    <th className="px-4 py-2.5 text-right">{t('reservations.col_balance')}</th>
                                    <th className="px-4 py-2.5 text-right">{t('reservations.col_actions')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[#F1EFEA]">
                                {filtered.length === 0 ? (
                                    <tr>
                                        <td colSpan="6" className="px-4 py-8 text-center text-zinc-400">
                                            No reservations match the current filter.
                                        </td>
                                    </tr>
                                ) : (
                                    filtered.map((r) => (
                                        <tr key={r.id} className="hover:bg-[#FAFAF8] transition-colors">
                                            <td className="px-4 py-2.5 font-mono text-[11px] font-medium whitespace-nowrap">
                                                <Link href={`/reservations/${r.id}`} className="text-zinc-800 underline-offset-2 hover:underline">
                                                    {r.confirmation_code}
                                                </Link>
                                            </td>
                                            <td className="px-4 py-2.5">
                                                <div className="font-medium text-zinc-900">
                                                    {r.guest_name}
                                                    {r.group_name && (
                                                        <span className="ml-1.5 px-1.5 py-0.5 rounded bg-indigo-50 text-indigo-700 border border-indigo-100 text-[10px] font-medium">
                                                            {r.group_name}
                                                        </span>
                                                    )}
                                                </div>
                                                <div className="text-[11px] text-zinc-500">
                                                    Room <span className="font-mono text-zinc-700">{r.room_number}</span> &middot; {r.room_type}
                                                    {r.rooms_count > 1 && <span className="ml-1 text-zinc-600">+{r.rooms_count - 1}</span>}
                                                </div>
                                            </td>
                                            <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-600 whitespace-nowrap tabular-nums">
                                                {r.check_in_date} &rarr; {r.check_out_date}
                                            </td>
                                            <td className="px-4 py-2.5 whitespace-nowrap">
                                                <ReservationStatus status={r.status} />
                                            </td>
                                            <td className={`px-4 py-2.5 text-right font-mono font-medium whitespace-nowrap tabular-nums ${r.balance_minor > 0 ? 'text-rose-700' : 'text-emerald-700'}`}>
                                                {formatMoney(r.balance_minor)}
                                            </td>
                                            <td className="px-4 py-2.5 text-right whitespace-nowrap">
                                                <div className="inline-flex items-center gap-1.5">
                                                    {r.status === 'confirmed' && (
                                                        <button
                                                            type="button"
                                                            onClick={() => router.post(`/reservations/${r.id}/check-in`)}
                                                            className="px-2 py-1 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-[11px] font-medium"
                                                        >
                                                            {t('reservations.check_in')}
                                                        </button>
                                                    )}
                                                    {r.status === 'checked_in' && (
                                                        <button
                                                            type="button"
                                                            onClick={() => router.post(`/reservations/${r.id}/check-out`)}
                                                            className="px-2 py-1 rounded-md bg-amber-600 hover:bg-amber-700 text-white text-[11px] font-medium"
                                                        >
                                                            {t('reservations.check_out')}
                                                        </button>
                                                    )}
                                                    <Link
                                                        href={`/folios/${r.folio_id}`}
                                                        className="px-2 py-1 rounded-md border border-[#DCD9D0] bg-white hover:bg-zinc-50 text-zinc-700 text-[11px] font-medium"
                                                    >
                                                        {t('reservations.folio')}
                                                    </Link>
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
