import React from 'react';
import { router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, t } from '../../i18n';

export default function FolioShow({ folio, entries, hasOpenShift }) {
    const { data, setData, post, processing } = useForm({
        method: hasOpenShift ? 'cash' : 'edc',
        amount_minor: folio.balance_minor > 0 ? folio.balance_minor : 0,
        note: '',
    });

    const submitPayment = (e) => {
        e.preventDefault();
        post(`/folios/${folio.id}/payments`);
    };

    const triggerReverse = (entryId) => {
        const reason = window.prompt('Alasan reversal wajib diisi:');
        if (reason && reason.trim().length >= 3) {
            router.post(`/folio-entries/${entryId}/reverse`, { reason });
        }
    };

    return (
        <AppLayout title={`${t('folio.title')} — ${folio.folio_number}`}>
            <div className="mb-5 grid grid-cols-1 md:grid-cols-3 gap-4">
                <div className="bg-white p-4 rounded-lg border border-slate-200">
                    <div className="text-xs text-slate-500">Tamu / Reservasi</div>
                    <div className="text-sm font-bold mt-1">{folio.guest_name} ({folio.reservation_code})</div>
                </div>
                <div className="bg-white p-4 rounded-lg border border-slate-200">
                    <div className="text-xs text-slate-500">{t('folio.balance')}</div>
                    <div className="text-lg font-bold text-teal-700 mt-0.5">{formatMoney(folio.balance_minor, folio.currency_code)}</div>
                </div>
                <div className="bg-white p-4 rounded-lg border border-slate-200">
                    <form onSubmit={submitPayment} className="space-y-2 text-xs">
                        <div className="flex gap-2">
                            <select value={data.method} onChange={(e) => setData('method', e.target.value)} className="px-2 py-1.5 border border-slate-300 rounded">
                                <option value="cash">Cash {hasOpenShift ? '(Shift Terbuka)' : '(Buka Shift Dulu)'}</option>
                                <option value="edc">EDC / Kartu</option>
                            </select>
                            <input type="number" min="1" value={data.amount_minor} onChange={(e) => setData('amount_minor', e.target.value)} className="flex-1 px-2 py-1.5 border border-slate-300 rounded" required />
                        </div>
                        <button type="submit" disabled={processing} className="w-full py-1.5 rounded bg-[#0f2942] text-white font-semibold">
                            {t('folio.record_payment')}
                        </button>
                    </form>
                </div>
            </div>

            <div className="bg-white rounded-lg border border-slate-200 overflow-x-auto">
                <table className="w-full text-xs">
                    <thead>
                        <tr className="bg-slate-100 border-b border-slate-200 text-left text-slate-600">
                            <th className="p-3">Tanggal</th>
                            <th className="p-3">Tipe</th>
                            <th className="p-3">Deskripsi</th>
                            <th className="p-3 text-right">Nominal</th>
                            <th className="p-3">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        {entries.map((e) => (
                            <tr key={e.id} className="border-b border-slate-100">
                                <td className="p-3">{e.business_date}</td>
                                <td className="p-3 font-mono">{e.entry_type}</td>
                                <td className="p-3">{e.description}{e.reason ? ` (${e.reason})` : ''}</td>
                                <td className="p-3 text-right font-semibold">{formatMoney(e.amount_minor, folio.currency_code)}</td>
                                <td className="p-3">
                                    {e.entry_type !== 'reversal' && (
                                        <button type="button" onClick={() => triggerReverse(e.id)} className="px-2 py-1 rounded border border-rose-300 text-rose-700 font-medium">
                                            {t('folio.reverse')}
                                        </button>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </AppLayout>
    );
}
