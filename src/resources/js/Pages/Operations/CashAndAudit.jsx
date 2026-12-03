import React from 'react';
import { router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, t } from '../../i18n';

export default function CashAndAudit({ openShift, recentShifts, auditRuns }) {
    const openForm = useForm({ opening_cash_minor: 500000 });
    const closeForm = useForm({ actual_cash_minor: 500000, notes: '' });

    return (
        <AppLayout title={t('cash_audit.title')}>
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
                <div className="bg-white rounded-lg border border-slate-200 p-5">
                    <h2 className="text-sm font-bold text-slate-800 mb-3">Shift Kasir Aktif</h2>
                    {!openShift ? (
                        <form onSubmit={(e) => { e.preventDefault(); openForm.post('/cash-shifts/open'); }} className="space-y-3 text-xs">
                            <input type="number" min="0" value={openForm.data.opening_cash_minor} onChange={(e) => openForm.setData('opening_cash_minor', e.target.value)} className="w-full px-3 py-2 border border-slate-300 rounded" placeholder="Saldo Kas Awal (IDR)" required />
                            <button type="submit" className="px-4 py-2 rounded bg-teal-700 text-white font-semibold">{t('cash_audit.open_shift')}</button>
                        </form>
                    ) : (
                        <form onSubmit={(e) => { e.preventDefault(); closeForm.post(`/cash-shifts/${openShift.id}/close`); }} className="space-y-3 text-xs">
                            <div className="text-slate-600">Kas Awal: <strong>{formatMoney(openShift.opening_cash_minor)}</strong></div>
                            <input type="number" min="0" value={closeForm.data.actual_cash_minor} onChange={(e) => closeForm.setData('actual_cash_minor', e.target.value)} className="w-full px-3 py-2 border border-slate-300 rounded" placeholder="Kas Fisik Aktual Saat Tutup (IDR)" required />
                            <input type="text" value={closeForm.data.notes} onChange={(e) => closeForm.setData('notes', e.target.value)} className="w-full px-3 py-2 border border-slate-300 rounded" placeholder="Catatan selisih (opsional)" />
                            <button type="submit" className="px-4 py-2 rounded bg-amber-600 text-white font-semibold">{t('cash_audit.close_shift')}</button>
                        </form>
                    )}
                </div>

                <div className="bg-white rounded-lg border border-slate-200 p-5">
                    <h2 className="text-sm font-bold text-slate-800 mb-2">Night Audit Manual</h2>
                    <p className="text-xs text-slate-600 mb-4">
                        Memposting biaya kamar + pajak Bali untuk seluruh tamu In-House hari ini, menandai booking belum tiba sebagai No-Show, dan menggeser Business Date properti ke hari berikutnya.
                    </p>
                    <button type="button" onClick={() => router.post('/night-audit/run')} className="px-4 py-2.5 rounded bg-[#0f2942] hover:bg-slate-800 text-white text-xs font-semibold">
                        {t('cash_audit.run_audit')}
                    </button>
                </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div className="bg-white rounded-lg border border-slate-200 p-4">
                    <h3 className="text-xs font-bold uppercase text-slate-500 mb-3">Riwayat Shift Kasir</h3>
                    <table className="w-full text-xs">
                        <thead><tr className="border-b"><th className="py-1.5 text-left">Tanggal</th><th className="py-1.5 text-left">Status</th><th className="py-1.5 text-right">Expected</th><th className="py-1.5 text-right">Selisih</th></tr></thead>
                        <tbody>
                            {recentShifts.map((s) => (
                                <tr key={s.id} className="border-b border-slate-100">
                                    <td className="py-2">{String(s.business_date).slice(0, 10)}</td>
                                    <td className="py-2 uppercase font-semibold">{s.status}</td>
                                    <td className="py-2 text-right">{s.expected_cash_minor !== null ? formatMoney(s.expected_cash_minor) : '-'}</td>
                                    <td className="py-2 text-right">{s.variance_minor !== null ? formatMoney(s.variance_minor) : '-'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                <div className="bg-white rounded-lg border border-slate-200 p-4">
                    <h3 className="text-xs font-bold uppercase text-slate-500 mb-3">Riwayat Night Audit</h3>
                    <table className="w-full text-xs">
                        <thead><tr className="border-b"><th className="py-1.5 text-left">Business Date</th><th className="py-1.5 text-right">Malam Diposting</th><th className="py-1.5 text-right">No-Show</th></tr></thead>
                        <tbody>
                            {auditRuns.map((a) => (
                                <tr key={a.id} className="border-b border-slate-100">
                                    <td className="py-2">{String(a.business_date).slice(0, 10)}</td>
                                    <td className="py-2 text-right">{a.room_nights_posted}</td>
                                    <td className="py-2 text-right">{a.no_shows_marked}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}
