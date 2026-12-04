import React, { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';

const fmt = (amount, currency) => `${currency} ${Number(amount || 0).toLocaleString('id-ID')}`;

export default function RatesIndex({ businessDate, currencyCode, roomTypes, rooms, ratePlans, restrictions }) {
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

    return (
        <AppLayout title="Rates & Inventory">
            <div className="space-y-5">
                <div className="flex gap-2 border-b border-slate-200 pb-3">
                    {[
                        ['inventory', `Room Types & Rooms (${rooms.length})`],
                        ['plans', `Rate Plans (${ratePlans.length})`],
                        ['restrictions', `Seasonal Overrides & Restrictions (${restrictions.length})`],
                    ].map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => setTab(key)}
                            className={`px-4 py-2 rounded-lg text-xs font-semibold ${
                                tab === key ? 'bg-[#0f2942] text-white' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50'
                            }`}
                        >
                            {label}
                        </button>
                    ))}
                </div>

                {/* TAB 1: Room Types & Rooms */}
                {tab === 'inventory' && (
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-5">
                        <div className="space-y-4">
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    rtForm.post('/rates/room-types', { onSuccess: () => rtForm.reset('code', 'name') });
                                }}
                                className="bg-white rounded-xl border border-slate-200 p-4 shadow-sm space-y-3 text-xs"
                            >
                                <h2 className="text-sm font-semibold text-slate-800">Add Room Type</h2>
                                <div className="grid grid-cols-2 gap-2.5">
                                    <input
                                        type="text"
                                        required
                                        placeholder="Code (e.g. DLX)"
                                        value={rtForm.data.code}
                                        onChange={(e) => rtForm.setData('code', e.target.value.toUpperCase())}
                                        className="rounded-md border border-slate-300 px-3 py-2 uppercase"
                                    />
                                    <input
                                        type="text"
                                        required
                                        placeholder="Name (e.g. Deluxe Pool)"
                                        value={rtForm.data.name}
                                        onChange={(e) => rtForm.setData('name', e.target.value)}
                                        className="rounded-md border border-slate-300 px-3 py-2"
                                    />
                                    <input
                                        type="number"
                                        required
                                        min={1}
                                        placeholder="Max Occupancy"
                                        value={rtForm.data.max_occupancy}
                                        onChange={(e) => rtForm.setData('max_occupancy', e.target.value)}
                                        className="rounded-md border border-slate-300 px-3 py-2"
                                    />
                                    <input
                                        type="number"
                                        required
                                        min={0}
                                        placeholder="Base Rate"
                                        value={rtForm.data.base_rate_minor}
                                        onChange={(e) => rtForm.setData('base_rate_minor', e.target.value)}
                                        className="rounded-md border border-slate-300 px-3 py-2"
                                    />
                                </div>
                                <button type="submit" className="px-4 py-2 rounded-lg bg-[#0f2942] text-white font-semibold hover:bg-slate-800">
                                    Create Room Type
                                </button>
                            </form>

                            <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                                <table className="w-full text-xs text-left">
                                    <thead className="bg-slate-50 text-slate-500 uppercase">
                                        <tr>
                                            <th className="px-4 py-2.5">Code</th>
                                            <th className="px-4 py-2.5">Name</th>
                                            <th className="px-4 py-2.5">Max Pax</th>
                                            <th className="px-4 py-2.5">Base Rate</th>
                                            <th className="px-4 py-2.5">Rooms</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {roomTypes.map((rt) => (
                                            <tr key={rt.id}>
                                                <td className="px-4 py-2.5 font-mono font-semibold">{rt.code}</td>
                                                <td className="px-4 py-2.5">{rt.name}</td>
                                                <td className="px-4 py-2.5">{rt.max_occupancy}</td>
                                                <td className="px-4 py-2.5">{fmt(rt.base_rate_minor, rt.currency_code)}</td>
                                                <td className="px-4 py-2.5 font-semibold">{rt.rooms_count}</td>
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
                                className="bg-white rounded-xl border border-slate-200 p-4 shadow-sm space-y-3 text-xs"
                            >
                                <h2 className="text-sm font-semibold text-slate-800">Add Physical Room</h2>
                                <div className="grid grid-cols-3 gap-2.5">
                                    <select
                                        required
                                        value={roomForm.data.room_type_id}
                                        onChange={(e) => roomForm.setData('room_type_id', e.target.value)}
                                        className="rounded-md border border-slate-300 px-2.5 py-2"
                                    >
                                        <option value="">Select Type</option>
                                        {roomTypes.map((rt) => (
                                            <option key={rt.id} value={rt.id}>{rt.code} ? {rt.name}</option>
                                        ))}
                                    </select>
                                    <input
                                        type="text"
                                        required
                                        placeholder="Room # (e.g. 205)"
                                        value={roomForm.data.room_number}
                                        onChange={(e) => roomForm.setData('room_number', e.target.value)}
                                        className="rounded-md border border-slate-300 px-3 py-2"
                                    />
                                    <input
                                        type="text"
                                        placeholder="Floor"
                                        value={roomForm.data.floor}
                                        onChange={(e) => roomForm.setData('floor', e.target.value)}
                                        className="rounded-md border border-slate-300 px-3 py-2"
                                    />
                                </div>
                                <button type="submit" className="px-4 py-2 rounded-lg bg-teal-600 text-white font-semibold hover:bg-teal-700">
                                    Add Room
                                </button>
                            </form>

                            <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                                <table className="w-full text-xs text-left">
                                    <thead className="bg-slate-50 text-slate-500 uppercase">
                                        <tr>
                                            <th className="px-4 py-2.5">Room</th>
                                            <th className="px-4 py-2.5">Type</th>
                                            <th className="px-4 py-2.5">Floor</th>
                                            <th className="px-4 py-2.5">Status</th>
                                            <th className="px-4 py-2.5 text-right">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {rooms.map((r) => (
                                            <tr key={r.id}>
                                                <td className="px-4 py-2.5 font-mono font-semibold">{r.room_number}</td>
                                                <td className="px-4 py-2.5">{r.room_type_code}</td>
                                                <td className="px-4 py-2.5">{r.floor || '?'}</td>
                                                <td className="px-4 py-2.5">
                                                    <span className={`px-2 py-0.5 rounded-full text-[10px] font-semibold ${r.is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-200 text-slate-600'}`}>
                                                        {r.is_active ? 'Active' : 'Inactive'}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-2.5 text-right">
                                                    <button
                                                        type="button"
                                                        onClick={() => router.post(`/rates/rooms/${r.id}/toggle`)}
                                                        className="text-teal-700 hover:underline font-medium"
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
                            className="bg-white rounded-xl border border-slate-200 p-4 shadow-sm space-y-3 text-xs"
                        >
                            <h2 className="text-sm font-semibold text-slate-800">Create Rate Plan</h2>
                            <div className="grid grid-cols-1 sm:grid-cols-4 gap-3">
                                <select
                                    required
                                    value={rpForm.data.room_type_id}
                                    onChange={(e) => rpForm.setData('room_type_id', e.target.value)}
                                    className="rounded-md border border-slate-300 px-3 py-2"
                                >
                                    <option value="">Room Type</option>
                                    {roomTypes.map((rt) => (
                                        <option key={rt.id} value={rt.id}>{rt.code} ? {rt.name}</option>
                                    ))}
                                </select>
                                <input
                                    type="text"
                                    required
                                    placeholder="Code (e.g. BAR-BB)"
                                    value={rpForm.data.code}
                                    onChange={(e) => rpForm.setData('code', e.target.value.toUpperCase())}
                                    className="rounded-md border border-slate-300 px-3 py-2 uppercase"
                                />
                                <input
                                    type="text"
                                    required
                                    placeholder="Plan Name"
                                    value={rpForm.data.name}
                                    onChange={(e) => rpForm.setData('name', e.target.value)}
                                    className="rounded-md border border-slate-300 px-3 py-2"
                                />
                                <select
                                    value={rpForm.data.meal_plan}
                                    onChange={(e) => rpForm.setData('meal_plan', e.target.value)}
                                    className="rounded-md border border-slate-300 px-3 py-2"
                                >
                                    <option value="RO">RO (Room Only)</option>
                                    <option value="BB">BB (Bed & Breakfast)</option>
                                    <option value="HB">HB (Half Board)</option>
                                    <option value="FB">FB (Full Board)</option>
                                    <option value="AI">AI (All Inclusive)</option>
                                </select>
                                <input
                                    type="number"
                                    required
                                    min={0}
                                    placeholder="Base Rate"
                                    value={rpForm.data.base_rate_minor}
                                    onChange={(e) => rpForm.setData('base_rate_minor', e.target.value)}
                                    className="rounded-md border border-slate-300 px-3 py-2"
                                />
                                <input
                                    type="number"
                                    required
                                    min={1}
                                    placeholder="Base Occupancy"
                                    value={rpForm.data.base_occupancy}
                                    onChange={(e) => rpForm.setData('base_occupancy', e.target.value)}
                                    className="rounded-md border border-slate-300 px-3 py-2"
                                />
                                <input
                                    type="number"
                                    required
                                    min={0}
                                    placeholder="Extra Person Rate"
                                    value={rpForm.data.extra_person_rate_minor}
                                    onChange={(e) => rpForm.setData('extra_person_rate_minor', e.target.value)}
                                    className="rounded-md border border-slate-300 px-3 py-2"
                                />
                                <button type="submit" className="px-4 py-2 rounded-lg bg-[#0f2942] text-white font-semibold hover:bg-slate-800">
                                    Save Rate Plan
                                </button>
                            </div>
                        </form>

                        <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-slate-50 text-slate-500 uppercase">
                                    <tr>
                                        <th className="px-4 py-3">Code</th>
                                        <th className="px-4 py-3">Name</th>
                                        <th className="px-4 py-3">Room Type</th>
                                        <th className="px-4 py-3">Meal</th>
                                        <th className="px-4 py-3">Base Rate</th>
                                        <th className="px-4 py-3">Extra Pax</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {ratePlans.map((rp) => (
                                        <tr key={rp.id}>
                                            <td className="px-4 py-3 font-mono font-semibold">{rp.code}</td>
                                            <td className="px-4 py-3">{rp.name}</td>
                                            <td className="px-4 py-3">{rp.room_type_code}</td>
                                            <td className="px-4 py-3">{rp.meal_plan}</td>
                                            <td className="px-4 py-3 font-semibold">{fmt(rp.base_rate_minor, currencyCode)}</td>
                                            <td className="px-4 py-3">{fmt(rp.extra_person_rate_minor, currencyCode)}</td>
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
                            className="bg-white rounded-xl border border-slate-200 p-4 shadow-sm space-y-3 text-xs"
                        >
                            <h2 className="text-sm font-semibold text-slate-800">Apply Seasonal Override / Restrictions</h2>
                            <div className="grid grid-cols-1 sm:grid-cols-6 gap-3">
                                <select
                                    required
                                    value={resForm.data.rate_plan_id}
                                    onChange={(e) => resForm.setData('rate_plan_id', e.target.value)}
                                    className="rounded-md border border-slate-300 px-3 py-2 sm:col-span-2"
                                >
                                    <option value="">Select Rate Plan</option>
                                    {ratePlans.map((rp) => (
                                        <option key={rp.id} value={rp.id}>{rp.code} ? {rp.name}</option>
                                    ))}
                                </select>
                                <input
                                    type="date"
                                    required
                                    value={resForm.data.start_date}
                                    onChange={(e) => resForm.setData('start_date', e.target.value)}
                                    className="rounded-md border border-slate-300 px-3 py-2"
                                />
                                <input
                                    type="date"
                                    required
                                    value={resForm.data.end_date}
                                    onChange={(e) => resForm.setData('end_date', e.target.value)}
                                    className="rounded-md border border-slate-300 px-3 py-2"
                                />
                                <input
                                    type="number"
                                    placeholder="Rate Override"
                                    value={resForm.data.rate_override_minor}
                                    onChange={(e) => resForm.setData('rate_override_minor', e.target.value)}
                                    className="rounded-md border border-slate-300 px-3 py-2"
                                />
                                <div className="grid grid-cols-2 gap-1.5">
                                    <input
                                        type="number"
                                        min={1}
                                        placeholder="Min LOS"
                                        value={resForm.data.min_los}
                                        onChange={(e) => resForm.setData('min_los', e.target.value)}
                                        className="rounded-md border border-slate-300 px-2 py-2"
                                    />
                                    <input
                                        type="number"
                                        min={1}
                                        placeholder="Max LOS"
                                        value={resForm.data.max_los}
                                        onChange={(e) => resForm.setData('max_los', e.target.value)}
                                        className="rounded-md border border-slate-300 px-2 py-2"
                                    />
                                </div>
                            </div>
                            <div className="flex flex-wrap items-center gap-5 pt-1">
                                <label className="flex items-center gap-1.5">
                                    <input type="checkbox" checked={resForm.data.closed_to_arrival} onChange={(e) => resForm.setData('closed_to_arrival', e.target.checked)} />
                                    Closed to Arrival (CTA)
                                </label>
                                <label className="flex items-center gap-1.5">
                                    <input type="checkbox" checked={resForm.data.closed_to_departure} onChange={(e) => resForm.setData('closed_to_departure', e.target.checked)} />
                                    Closed to Departure (CTD)
                                </label>
                                <label className="flex items-center gap-1.5 text-rose-700 font-semibold">
                                    <input type="checkbox" checked={resForm.data.stop_sell} onChange={(e) => resForm.setData('stop_sell', e.target.checked)} />
                                    Stop Sell
                                </label>
                                <button type="submit" className="ml-auto px-4 py-2 rounded-lg bg-[#0f2942] text-white font-semibold hover:bg-slate-800">
                                    Apply Restrictions
                                </button>
                            </div>
                        </form>

                        <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-slate-50 text-slate-500 uppercase">
                                    <tr>
                                        <th className="px-4 py-3">Date</th>
                                        <th className="px-4 py-3">Rate Plan</th>
                                        <th className="px-4 py-3">Override Rate</th>
                                        <th className="px-4 py-3">LOS</th>
                                        <th className="px-4 py-3">Flags</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {restrictions.length === 0 ? (
                                        <tr><td colSpan="5" className="px-4 py-6 text-center text-slate-400">No restrictions configured yet.</td></tr>
                                    ) : (
                                        restrictions.map((r) => (
                                            <tr key={r.id}>
                                                <td className="px-4 py-3 font-mono font-semibold">{r.stay_date}</td>
                                                <td className="px-4 py-3">{r.rate_plan_code}</td>
                                                <td className="px-4 py-3">{r.rate_override_minor !== null ? fmt(r.rate_override_minor, currencyCode) : '?'}</td>
                                                <td className="px-4 py-3">{r.min_los || '-'} / {r.max_los || '-'}</td>
                                                <td className="px-4 py-3 space-x-1.5">
                                                    {r.closed_to_arrival && <span className="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 font-semibold">CTA</span>}
                                                    {r.closed_to_departure && <span className="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 font-semibold">CTD</span>}
                                                    {r.stop_sell && <span className="px-1.5 py-0.5 rounded bg-rose-100 text-rose-800 font-semibold">STOP SELL</span>}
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