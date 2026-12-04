import React from 'react';
import { useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';

export default function SettingsIndex({ property, staff }) {
    const propForm = useForm({
        name: property.name || '',
        timezone: property.timezone || 'Asia/Makassar',
        currency_code: property.currency_code || 'IDR',
        night_audit_hour: property.night_audit_hour ?? 2,
    });

    const staffForm = useForm({
        name: '',
        email: '',
        password: '',
    });

    return (
        <AppLayout title="Property Settings">
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Property Profile */}
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        propForm.post('/settings/property');
                    }}
                    className="bg-white rounded-xl border border-slate-200 p-5 shadow-sm space-y-4 text-xs"
                >
                    <div>
                        <h2 className="text-sm font-semibold text-slate-800">Property Profile</h2>
                        <p className="text-slate-500 mt-0.5">Code: <span className="font-mono font-semibold">{property.code}</span> ? Business Date: {property.current_business_date}</p>
                    </div>
                    <div className="space-y-3">
                        <div>
                            <label className="block font-medium text-slate-600 mb-1">Property Name</label>
                            <input
                                type="text"
                                required
                                value={propForm.data.name}
                                onChange={(e) => propForm.setData('name', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-3 py-2"
                            />
                        </div>
                        <div className="grid grid-cols-3 gap-3">
                            <div>
                                <label className="block font-medium text-slate-600 mb-1">Timezone</label>
                                <input
                                    type="text"
                                    required
                                    value={propForm.data.timezone}
                                    onChange={(e) => propForm.setData('timezone', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2"
                                />
                            </div>
                            <div>
                                <label className="block font-medium text-slate-600 mb-1">Currency</label>
                                <input
                                    type="text"
                                    required
                                    maxLength={3}
                                    value={propForm.data.currency_code}
                                    onChange={(e) => propForm.setData('currency_code', e.target.value.toUpperCase())}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2 uppercase"
                                />
                            </div>
                            <div>
                                <label className="block font-medium text-slate-600 mb-1">Night Audit Hour</label>
                                <input
                                    type="number"
                                    required
                                    min={0}
                                    max={23}
                                    value={propForm.data.night_audit_hour}
                                    onChange={(e) => propForm.setData('night_audit_hour', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2"
                                />
                            </div>
                        </div>
                    </div>
                    <button type="submit" disabled={propForm.processing} className="px-4 py-2 rounded-lg bg-[#0f2942] text-white font-semibold hover:bg-slate-800">
                        Save Property Settings
                    </button>
                </form>

                {/* Staff Management */}
                <div className="space-y-4">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            staffForm.post('/settings/staff', { onSuccess: () => staffForm.reset() });
                        }}
                        className="bg-white rounded-xl border border-slate-200 p-5 shadow-sm space-y-3 text-xs"
                    >
                        <h2 className="text-sm font-semibold text-slate-800">Add Staff Account</h2>
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                            <input
                                type="text"
                                required
                                placeholder="Full Name"
                                value={staffForm.data.name}
                                onChange={(e) => staffForm.setData('name', e.target.value)}
                                className="rounded-md border border-slate-300 px-3 py-2"
                            />
                            <input
                                type="email"
                                required
                                placeholder="Email"
                                value={staffForm.data.email}
                                onChange={(e) => staffForm.setData('email', e.target.value)}
                                className="rounded-md border border-slate-300 px-3 py-2"
                            />
                            <input
                                type="password"
                                required
                                minLength={8}
                                placeholder="Password (min 8)"
                                value={staffForm.data.password}
                                onChange={(e) => staffForm.setData('password', e.target.value)}
                                className="rounded-md border border-slate-300 px-3 py-2"
                            />
                        </div>
                        <button type="submit" disabled={staffForm.processing} className="px-4 py-2 rounded-lg bg-teal-600 text-white font-semibold hover:bg-teal-700">
                            Create Staff Account
                        </button>
                    </form>

                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                        <table className="w-full text-xs text-left">
                            <thead className="bg-slate-50 text-slate-500 uppercase">
                                <tr>
                                    <th className="px-4 py-2.5">Name</th>
                                    <th className="px-4 py-2.5">Email</th>
                                    <th className="px-4 py-2.5">Joined</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {staff.map((s) => (
                                    <tr key={s.id}>
                                        <td className="px-4 py-2.5 font-semibold text-slate-800">{s.name}</td>
                                        <td className="px-4 py-2.5 text-slate-600">{s.email}</td>
                                        <td className="px-4 py-2.5 text-slate-400">{s.created_at}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}