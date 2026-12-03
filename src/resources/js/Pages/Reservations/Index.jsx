import React from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, t } from '../../i18n';

export default function ReservationsIndex({ reservations, rooms }) {
    const { data, setData, post, processing, reset } = useForm({
        first_name: '',
        last_name: '',
        email: '',
        doc_type: 'PASSPORT',
        issuing_country: 'ID',
        id_number: '',
        room_id: rooms[0]?.id || '',
        check_in_date: '2026-12-03',
        check_out_date: '2026-12-05',
    });

    const submit = (e) => {
        e.preventDefault();
        post('/reservations', { onSuccess: () => reset('first_name', 'last_name', 'email', 'id_number') });
    };

    return (
        <AppLayout title={t('reservations.title')}>
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div className="bg-white rounded-lg border border-slate-200 p-5">
                    <h2 className="text-sm font-bold text-slate-800 mb-4">{t('reservations.new_booking')}</h2>
                    <form onSubmit={submit} className="space-y-3 text-xs">
                        <div className="grid grid-cols-2 gap-2">
                            <input placeholder="Nama Depan" value={data.first_name} onChange={(e) => setData('first_name', e.target.value)} className="px-2.5 py-2 border border-slate-300 rounded" required />
                            <input placeholder="Nama Belakang" value={data.last_name} onChange={(e) => setData('last_name', e.target.value)} className="px-2.5 py-2 border border-slate-300 rounded" required />
                        </div>
                        <input type="email" placeholder="Email Tamu (opsional)" value={data.email} onChange={(e) => setData('email', e.target.value)} className="w-full px-2.5 py-2 border border-slate-300 rounded" />
                        <div className="grid grid-cols-3 gap-2">
                            <select value={data.doc_type} onChange={(e) => setData('doc_type', e.target.value)} className="px-2 py-2 border border-slate-300 rounded">
                                <option value="PASSPORT">PASSPORT</option>
                                <option value="KTP">KTP</option>
                            </select>
                            <input placeholder="ISO2 (ID)" maxLength={2} value={data.issuing_country} onChange={(e) => setData('issuing_country', e.target.value.toUpperCase())} className="px-2 py-2 border border-slate-300 rounded" />
                            <input placeholder="No. ID (Terenkripsi)" value={data.id_number} onChange={(e) => setData('id_number', e.target.value)} className="px-2 py-2 border border-slate-300 rounded" />
                        </div>
                        <select value={data.room_id} onChange={(e) => setData('room_id', e.target.value)} className="w-full px-2.5 py-2 border border-slate-300 rounded">
                            {rooms.map((r) => <option key={r.id} value={r.id}>{r.label}</option>)}
                        </select>
                        <div className="grid grid-cols-2 gap-2">
                            <input type="date" value={data.check_in_date} onChange={(e) => setData('check_in_date', e.target.value)} className="px-2.5 py-2 border border-slate-300 rounded" required />
                            <input type="date" value={data.check_out_date} onChange={(e) => setData('check_out_date', e.target.value)} className="px-2.5 py-2 border border-slate-300 rounded" required />
                        </div>
                        <button type="submit" disabled={processing} className="w-full py-2 rounded bg-[#0f2942] hover:bg-slate-800 text-white font-semibold">
                            Simpan Reservasi
                        </button>
                    </form>
                </div>

                <div className="lg:col-span-2 bg-white rounded-lg border border-slate-200 overflow-x-auto">
                    <table className="w-full text-xs">
                        <thead>
                            <tr className="bg-slate-100 border-b border-slate-200 text-left text-slate-600">
                                <th className="p-3">Kode</th>
                                <th className="p-3">Tamu &amp; Kamar</th>
                                <th className="p-3">Tanggal</th>
                                <th className="p-3">Status</th>
                                <th className="p-3 text-right">Saldo Folio</th>
                                <th className="p-3">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            {reservations.map((r) => (
                                <tr key={r.id} className="border-b border-slate-100">
                                    <td className="p-3 font-mono font-semibold">{r.confirmation_code}</td>
                                    <td className="p-3">
                                        <div className="font-semibold text-slate-800">{r.guest_name}</div>
                                        <div className="text-slate-500">Kamar {r.room_number} ({r.room_type})</div>
                                    </td>
                                    <td className="p-3">{r.check_in_date} &rarr; {r.check_out_date}</td>
                                    <td className="p-3"><span className="px-2 py-0.5 rounded bg-slate-100 font-semibold uppercase">{r.status}</span></td>
                                    <td className="p-3 text-right font-semibold">{formatMoney(r.balance_minor)}</td>
                                    <td className="p-3 flex flex-wrap gap-1.5">
                                        {r.status === 'confirmed' && (
                                            <button type="button" onClick={() => router.post(`/reservations/${r.id}/check-in`)} className="px-2 py-1 rounded bg-teal-600 text-white font-medium">
                                                {t('reservations.check_in')}
                                            </button>
                                        )}
                                        {r.status === 'checked_in' && (
                                            <button type="button" onClick={() => router.post(`/reservations/${r.id}/check-out`)} className="px-2 py-1 rounded bg-amber-600 text-white font-medium">
                                                {t('reservations.check_out')}
                                            </button>
                                        )}
                                        <Link href={`/folios/${r.folio_id}`} className="px-2 py-1 rounded border border-slate-300 text-slate-700 font-medium">
                                            {t('reservations.folio')}
                                        </Link>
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
