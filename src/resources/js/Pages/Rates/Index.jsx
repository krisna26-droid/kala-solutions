import React, { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';

const fmt = (amount, currency) => `${currency} ${Number(amount || 0).toLocaleString('id-ID')}`;

export default function RatesIndex({ businessDate, currencyCode, roomTypes, rooms, ratePlans, restrictions }) {
    const { t } = useI18n();
    const [tab, setTab] = useState('inventory');

    const rtForm = useForm({ code: '', name: '', max_occupancy: 2, base_rate_minor: 1500000 });
    const roomForm = useForm({ room_type_id: roomTypes[0]?.id || '', room_number: '', floor: '1' });
    const rpForm = useForm({
        room_type_id: roomTypes[0]?.id || '',
        code: '',
        name: '',
        meal_plan: 'BB',
        base_rate_minor: 1500000,
        base_occupancy: 2,
        extra_person_rate_minor: 350000,
    });
    const resForm = useForm({
        rate_plan_id: ratePlans[0]?.id || '',
        start_date: businessDate,
        end_date: businessDate,
        rate_override_minor: '',
        min_los: '',
        max_los: '',
        closed_to_arrival: false,
        closed_to_departure: false,
        stop_sell: false,
    });

    const inputCls =
        'w-full rounded-md border border-[#DCD9D0] bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

    return (
        <AppLayout title={t('rates.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap gap-1.5 border-b border-[#E7E5E0] pb-3">
                    {[
                        ['inventory', 'Room Types & Units', rooms.length],
                        ['plans', 'Rate Plans', ratePlans.length],
                        ['restrictions', 'Seasonal Overrides & Restrictions', restrictions.length],
                    ].map(([key, label, count]) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => setTab(key)}
                            className={`px-3.5 py-1.5 rounded-md text-xs font-medium transition-colors ${
                                tab === key
                                    ? 'bg-zinc-900 text-white'
                                    : 'bg-white border border-[#E7E5E0] text-zinc-600 hover:bg-zinc-50'
                            }`}
                        >
                            {label} <span className="ml-1 font-mono text-[11px] opacity-75 tabular-nums">({count})</span>
                        </button>
                    ))}
                </div>

                {/* TAB 1: Room Types & Physical Rooms */}
                {tab === 'inventory' && (
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start">
                        <div className="space-y-4">
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    rtForm.post('/rates/room-types', { onSuccess: () => rtForm.reset('code', 'name') });
                                }}
                                className="bg-white rounded-lg border border-[#E7E5E0] p-4 space-y-3 text-xs"
                            >
                                <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">Add Room Type</h2>
                                <div className="grid grid-cols-2 gap-2.5">
                                    <input type="text" required placeholder="Code (e.g. DLX)" value={rtForm.data.code} onChange={(e) => rtForm.setData('code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                                    <input type="text" required placeholder="Name (e.g. Deluxe Pool)" value={rtForm.data.name} onChange={(e) => rtForm.setData('name', e.target.value)} className={inputCls} />
                                    <input type="number" required min={1} placeholder="Max Occupancy" value={rtForm.data.max_occupancy} onChange={(e) => rtForm.setData('max_occupancy', e.target.value)} className={`${inputCls} font-mono`} />
                                    <input type="number" required min={0} placeholder="Base Rate" value={rtForm.data.base_rate_minor} onChange={(e) => rtForm.setData('base_rate_minor', e.target.value)} className={`${inputCls} font-mono`} />
                                </div>
                                <button type="submit" disabled={rtForm.processing} className="px-3.5 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                                    Create Room Type
                                </button>
                            </form>

                            <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-hidden">
                                <table className="w-full text-xs text-left">
                                    <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                        <tr>
                                            <th className="px-4 py-2.5">Code</th>
                                            <th className="px-4 py-2.5">Name</th>
                                            <th className="px-4 py-2.5 text-right">Pax</th>
                                            <th className="px-4 py-2.5 text-right">Base Rate</th>
                                            <th className="px-4 py-2.5 text-right">Units</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-[#F1EFEA]">
                                        {roomTypes.map((rt) => (
                                            <tr key={rt.id} className="hover:bg-[#FAFAF8]">
                                                <td className="px-4 py-2.5 font-mono font-semibold text-zinc-900">{rt.code}</td>
                                                <td className="px-4 py-2.5 text-zinc-800">{rt.name}</td>
                                                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-600">{rt.max_occupancy}</td>
                                                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-900">{fmt(rt.base_rate_minor, rt.currency_code)}</td>
                                                <td className="px-4 py-2.5 text-right font-mono font-semibold tabular-nums text-zinc-800">{rt.rooms_count}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div className="space-y-4">
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    roomForm.post('/rates/rooms', { onSuccess: () => roomForm.reset('room_number') });
                                }}
                                className="bg-white rounded-lg border border-[#E7E5E0] p-4 space-y-3 text-xs"
                            >
                                <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">Add Physical Room</h2>
                                <div className="grid grid-cols-3 gap-2.5">
                                    <select required value={roomForm.data.room_type_id} onChange={(e) => roomForm.setData('room_type_id', e.target.value)} className={inputCls}>
                                        <option value="">Select Type</option>
                                        {roomTypes.map((rt) => (
                                            <option key={rt.id} value={rt.id}>{rt.code} - {rt.name}</option>
                                        ))}
                                    </select>
                                    <input type="text" required placeholder="Room # (e.g. 205)" value={roomForm.data.room_number} onChange={(e) => roomForm.setData('room_number', e.target.value)} className={`${inputCls} font-mono`} />
                                    <input type="text" placeholder="Floor" value={roomForm.data.floor} onChange={(e) => roomForm.setData('floor', e.target.value)} className={inputCls} />
                                </div>
                                <button type="submit" disabled={roomForm.processing} className="px-3.5 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                                    Add Room
                                </button>
                            </form>

                            <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-hidden">
                                <table className="w-full text-xs text-left">
                                    <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                        <tr>
                                            <th className="px-4 py-2.5">Room</th>
                                            <th className="px-4 py-2.5">Type</th>
                                            <th className="px-4 py-2.5">Floor</th>
                                            <th className="px-4 py-2.5">Status</th>
                                            <th className="px-4 py-2.5 text-right">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-[#F1EFEA]">
                                        {rooms.map((r) => (
                                            <tr key={r.id} className="hover:bg-[#FAFAF8]">
                                                <td className="px-4 py-2.5 font-mono font-semibold text-zinc-900">{r.room_number}</td>
                                                <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-600">{r.room_type_code}</td>
                                                <td className="px-4 py-2.5 text-zinc-600">{r.floor || '-'}</td>
                                                <td className="px-4 py-2.5">
                                                    <span className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md border text-[11px] font-medium ${
                                                        r.is_active
                                                            ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                            : 'bg-zinc-100 text-zinc-600 border-zinc-200'
                                                    }`}>
                                                        <span className={`w-1.5 h-1.5 rounded-full ${r.is_active ? 'bg-emerald-500' : 'bg-zinc-400'}`} />
                                                        {r.is_active ? 'Active' : 'Inactive'}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-2.5 text-right">
                                                    <button
                                                        type="button"
                                                        onClick={() => router.post(`/rates/rooms/${r.id}/toggle`, {}, { preserveScroll: true })}
                                                        className="px-2 py-1 rounded-md border border-[#DCD9D0] bg-white hover:bg-zinc-50 text-zinc-700 text-[11px] font-medium"
                                                    >
                                                        {r.is_active ? 'Deactivate' : 'Activate'}
                                                    </button>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                )}

                {/* TAB 2: Rate Plans */}
                {tab === 'plans' && (
                    <div className="space-y-4">
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                rpForm.post('/rates/plans', { onSuccess: () => rpForm.reset('code', 'name') });
                            }}
                            className="bg-white rounded-lg border border-[#E7E5E0] p-4 space-y-3 text-xs"
                        >
                            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">Create Rate Plan</h2>
                            <div className="grid grid-cols-1 sm:grid-cols-4 gap-2.5">
                                <select required value={rpForm.data.room_type_id} onChange={(e) => rpForm.setData('room_type_id', e.target.value)} className={inputCls}>
                                    <option value="">Room Type</option>
                                    {roomTypes.map((rt) => (
                                        <option key={rt.id} value={rt.id}>{rt.code} - {rt.name}</option>
                                    ))}
                                </select>
                                <input type="text" required placeholder="Code (e.g. BAR-BB)" value={rpForm.data.code} onChange={(e) => rpForm.setData('code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                                <input type="text" required placeholder="Plan Name" value={rpForm.data.name} onChange={(e) => rpForm.setData('name', e.target.value)} className={inputCls} />
                                <select value={rpForm.data.meal_plan} onChange={(e) => rpForm.setData('meal_plan', e.target.value)} className={inputCls}>
                                    <option value="RO">RO (Room Only)</option>
                                    <option value="BB">BB (Bed &amp; Breakfast)</option>
                                    <option value="HB">HB (Half Board)</option>
                                    <option value="FB">FB (Full Board)</option>
                                    <option value="AI">AI (All Inclusive)</option>
                                </select>
                                <input type="number" required min={0} placeholder="Base Rate" value={rpForm.data.base_rate_minor} onChange={(e) => rpForm.setData('base_rate_minor', e.target.value)} className={`${inputCls} font-mono`} />
                                <input type="number" required min={1} placeholder="Base Occupancy" value={rpForm.data.base_occupancy} onChange={(e) => rpForm.setData('base_occupancy', e.target.value)} className={`${inputCls} font-mono`} />
                                <input type="number" required min={0} placeholder="Extra Person Rate" value={rpForm.data.extra_person_rate_minor} onChange={(e) => rpForm.setData('extra_person_rate_minor', e.target.value)} className={`${inputCls} font-mono`} />
                                <button type="submit" disabled={rpForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                                    Save Rate Plan
                                </button>
                            </div>
                        </form>

                        <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-hidden">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                    <tr>
                                        <th className="px-4 py-2.5">Code</th>
                                        <th className="px-4 py-2.5">Name</th>
                                        <th className="px-4 py-2.5">Room Type</th>
                                        <th className="px-4 py-2.5">Meal</th>
                                        <th className="px-4 py-2.5 text-right">Base Rate</th>
                                        <th className="px-4 py-2.5 text-right">Extra Pax</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#F1EFEA]">
                                    {ratePlans.map((rp) => (
                                        <tr key={rp.id} className="hover:bg-[#FAFAF8]">
                                            <td className="px-4 py-2.5 font-mono font-semibold text-zinc-900">{rp.code}</td>
                                            <td className="px-4 py-2.5 text-zinc-800">{rp.name}</td>
                                            <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-600">{rp.room_type_code}</td>
                                            <td className="px-4 py-2.5">
                                                <span className="px-2 py-0.5 rounded-md border border-[#E7E5E0] bg-[#FAFAF8] font-mono text-[10px] font-medium text-zinc-700">
                                                    {rp.meal_plan}
                                                </span>
                                            </td>
                                            <td className="px-4 py-2.5 text-right font-mono font-medium tabular-nums text-zinc-900">{fmt(rp.base_rate_minor, currencyCode)}</td>
                                            <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-600">{fmt(rp.extra_person_rate_minor, currencyCode)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {/* TAB 3: Seasonal Overrides & Restrictions */}
                {tab === 'restrictions' && (
                    <div className="space-y-4">
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                resForm.post('/rates/restrictions');
                            }}
                            className="bg-white rounded-lg border border-[#E7E5E0] p-4 space-y-3 text-xs"
                        >
                            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">
                                Apply Seasonal Override / Restrictions
                            </h2>
                            <div className="grid grid-cols-1 sm:grid-cols-6 gap-2.5">
                                <select required value={resForm.data.rate_plan_id} onChange={(e) => resForm.setData('rate_plan_id', e.target.value)} className={`${inputCls} sm:col-span-2`}>
                                    <option value="">Select Rate Plan</option>
                                    {ratePlans.map((rp) => (
                                        <option key={rp.id} value={rp.id}>{rp.code} - {rp.name}</option>
                                    ))}
                                </select>
                                <input type="date" required value={resForm.data.start_date} onChange={(e) => resForm.setData('start_date', e.target.value)} className={`${inputCls} font-mono`} />
                                <input type="date" required value={resForm.data.end_date} onChange={(e) => resForm.setData('end_date', e.target.value)} className={`${inputCls} font-mono`} />
                                <input type="number" placeholder="Rate Override" value={resForm.data.rate_override_minor} onChange={(e) => resForm.setData('rate_override_minor', e.target.value)} className={`${inputCls} font-mono`} />
                                <div className="grid grid-cols-2 gap-1.5">
                                    <input type="number" min={1} placeholder="Min LOS" value={resForm.data.min_los} onChange={(e) => resForm.setData('min_los', e.target.value)} className={`${inputCls} font-mono`} />
                                    <input type="number" min={1} placeholder="Max LOS" value={resForm.data.max_los} onChange={(e) => resForm.setData('max_los', e.target.value)} className={`${inputCls} font-mono`} />
                                </div>
                            </div>
                            <div className="flex flex-wrap items-center gap-5 pt-1">
                                <label className="flex items-center gap-1.5 text-zinc-700">
                                    <input type="checkbox" checked={resForm.data.closed_to_arrival} onChange={(e) => resForm.setData('closed_to_arrival', e.target.checked)} />
                                    Closed to Arrival (CTA)
                                </label>
                                <label className="flex items-center gap-1.5 text-zinc-700">
                                    <input type="checkbox" checked={resForm.data.closed_to_departure} onChange={(e) => resForm.setData('closed_to_departure', e.target.checked)} />
                                    Closed to Departure (CTD)
                                </label>
                                <label className="flex items-center gap-1.5 text-rose-700 font-medium">
                                    <input type="checkbox" checked={resForm.data.stop_sell} onChange={(e) => resForm.setData('stop_sell', e.target.checked)} />
                                    Stop Sell
                                </label>
                                <button type="submit" disabled={resForm.processing} className="ml-auto px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                                    Apply Restrictions
                                </button>
                            </div>
                        </form>

                        <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-hidden">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                    <tr>
                                        <th className="px-4 py-2.5">Date</th>
                                        <th className="px-4 py-2.5">Rate Plan</th>
                                        <th className="px-4 py-2.5 text-right">Override Rate</th>
                                        <th className="px-4 py-2.5 text-right">Min / Max LOS</th>
                                        <th className="px-4 py-2.5">Flags</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#F1EFEA]">
                                    {restrictions.length === 0 ? (
                                        <tr><td colSpan="5" className="px-4 py-8 text-center text-zinc-400">No restrictions configured yet.</td></tr>
                                    ) : (
                                        restrictions.map((r) => (
                                            <tr key={r.id} className="hover:bg-[#FAFAF8]">
                                                <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-700 tabular-nums">{r.stay_date}</td>
                                                <td className="px-4 py-2.5 font-mono font-medium text-zinc-900">{r.rate_plan_code}</td>
                                                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-900">
                                                    {r.rate_override_minor !== null ? fmt(r.rate_override_minor, currencyCode) : '-'}
                                                </td>
                                                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-600">{r.min_los || '-'} / {r.max_los || '-'}</td>
                                                <td className="px-4 py-2.5 space-x-1.5">
                                                    {r.closed_to_arrival && <span className="px-1.5 py-0.5 rounded-md border border-amber-200 bg-amber-50 text-amber-800 font-mono text-[10px] font-medium">CTA</span>}
                                                    {r.closed_to_departure && <span className="px-1.5 py-0.5 rounded-md border border-amber-200 bg-amber-50 text-amber-800 font-mono text-[10px] font-medium">CTD</span>}
                                                    {r.stop_sell && <span className="px-1.5 py-0.5 rounded-md border border-rose-200 bg-rose-50 text-rose-700 font-mono text-[10px] font-medium">STOP SELL</span>}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
