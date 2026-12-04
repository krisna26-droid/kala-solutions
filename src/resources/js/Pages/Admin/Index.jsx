import React, { useState } from 'react';
import { router, useForm, usePage } from '@inertiajs/react';

export default function AdminIndex({ kpis, tenants }) {
    const { auth, flash } = usePage().props;
    const [showOnboard, setShowOnboard] = useState(false);

    const form = useForm({
        tenant_name: '',
        property_name: '',
        property_code: '',
        owner_name: '',
        owner_email: '',
        owner_password: '',
    });

    const handleOnboard = (e) => {
        e.preventDefault();
        form.post('/admin/tenants', {
            onSuccess: () => {
                form.reset();
                setShowOnboard(false);
            },
        });
    };

    return (
        <div className="min-h-screen bg-slate-100 text-slate-900">
            {/* Top Bar */}
            <header className="bg-[#0b192c] text-white px-6 py-4 flex items-center justify-between shadow">
                <div>
                    <div className="text-xs uppercase tracking-widest text-teal-400 font-bold">Kala Solutions SaaS</div>
                    <h1 className="text-lg font-bold">Platform Super Admin Control Plane</h1>
                </div>
                <div className="flex items-center gap-4 text-xs">
                    <span className="text-slate-300">{auth?.user?.email}</span>
                    <button
                        type="button"
                        onClick={() => router.post('/logout')}
                        className="px-3 py-1.5 rounded bg-slate-800 hover:bg-slate-700 text-slate-200 font-medium"
                    >
                        Logout
                    </button>
                </div>
            </header>

            <main className="max-w-7xl mx-auto p-6 space-y-6">
                {flash?.success && (
                    <div className="rounded-lg bg-emerald-50 border border-emerald-200 px-4 py-3 text-xs text-emerald-800 font-medium">
                        {flash.success}
                    </div>
                )}
                {flash?.error && (
                    <div className="rounded-lg bg-rose-50 border border-rose-200 px-4 py-3 text-xs text-rose-800 font-medium">
                        {flash.error}
                    </div>
                )}

                {/* KPIs */}
                <div className="grid grid-cols-2 sm:grid-cols-5 gap-4">
                    {[
                        ['Total Tenants', kpis.total_tenants, 'text-slate-900'],
                        ['Active Tenants', kpis.active_tenants, 'text-emerald-700'],
                        ['Suspended', kpis.suspended_tenants, 'text-rose-700'],
                        ['Total Properties', kpis.total_properties, 'text-sky-700'],
                        ['Platform Reservations', kpis.total_reservations, 'text-indigo-700'],
                    ].map(([label, val, color]) => (
                        <div key={label} className="bg-white rounded-xl border border-slate-200 p-4 shadow-sm">
                            <div className="text-[11px] uppercase tracking-wide text-slate-500 font-semibold">{label}</div>
                            <div className={`text-2xl font-bold mt-1 ${color}`}>{val}</div>
                        </div>
                    ))}
                </div>

                {/* Action Bar */}
                <div className="flex items-center justify-between">
                    <h2 className="text-base font-bold text-slate-800">Registered Hospitality Tenants</h2>
                    <button
                        type="button"
                        onClick={() => setShowOnboard((v) => !v)}
                        className="px-4 py-2 rounded-lg bg-teal-600 text-white text-xs font-semibold hover:bg-teal-700"
                    >
                        {showOnboard ? 'Close Onboarding Form' : '+ Onboard New Hotel / Villa'}
                    </button>
                </div>

                {/* Onboarding Form */}
                {showOnboard && (
                    <form onSubmit={handleOnboard} className="bg-white rounded-xl border border-slate-200 p-5 shadow-sm space-y-4 text-xs">
                        <h3 className="text-sm font-bold text-slate-800">1-Click Tenant Onboarding</h3>
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div>
                                <label className="block font-medium text-slate-600 mb-1">Tenant / Group Name *</label>
                                <input
                                    type="text"
                                    required
                                    placeholder="e.g. Ubud Serenity Group"
                                    value={form.data.tenant_name}
                                    onChange={(e) => form.setData('tenant_name', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2"
                                />
                            </div>
                            <div>
                                <label className="block font-medium text-slate-600 mb-1">First Property Name *</label>
                                <input
                                    type="text"
                                    required
                                    placeholder="e.g. Ubud Serenity Villas"
                                    value={form.data.property_name}
                                    onChange={(e) => form.setData('property_name', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2"
                                />
                            </div>
                            <div>
                                <label className="block font-medium text-slate-600 mb-1">Property Code *</label>
                                <input
                                    type="text"
                                    required
                                    maxLength={16}
                                    placeholder="e.g. USV"
                                    value={form.data.property_code}
                                    onChange={(e) => form.setData('property_code', e.target.value.toUpperCase())}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2 uppercase"
                                />
                            </div>
                            <div>
                                <label className="block font-medium text-slate-600 mb-1">Owner Full Name *</label>
                                <input
                                    type="text"
                                    required
                                    value={form.data.owner_name}
                                    onChange={(e) => form.setData('owner_name', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2"
                                />
                            </div>
                            <div>
                                <label className="block font-medium text-slate-600 mb-1">Owner Email *</label>
                                <input
                                    type="email"
                                    required
                                    value={form.data.owner_email}
                                    onChange={(e) => form.setData('owner_email', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2"
                                />
                            </div>
                            <div>
                                <label className="block font-medium text-slate-600 mb-1">Owner Password (min 8) *</label>
                                <input
                                    type="password"
                                    required
                                    minLength={8}
                                    value={form.data.owner_password}
                                    onChange={(e) => form.setData('owner_password', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2"
                                />
                            </div>
                        </div>
                        <div className="flex justify-end">
                            <button
                                type="submit"
                                disabled={form.processing}
                                className="px-5 py-2 rounded-lg bg-[#0b192c] text-white font-semibold hover:bg-slate-800 disabled:opacity-50"
                            >
                                Create Tenant & Property
                            </button>
                        </div>
                    </form>
                )}

                {/* Tenants Table */}
                <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                    <div className="overflow-x-auto">
                        <table className="w-full text-xs text-left">
                            <thead className="bg-slate-50 text-slate-500 uppercase">
                                <tr>
                                    <th className="px-4 py-3">Tenant</th>
                                    <th className="px-4 py-3">Primary Property</th>
                                    <th className="px-4 py-3">Stats</th>
                                    <th className="px-4 py-3">Status</th>
                                    <th className="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {tenants.map((t) => (
                                    <tr key={t.id} className="hover:bg-slate-50">
                                        <td className="px-4 py-3">
                                            <div className="font-bold text-slate-800">{t.name}</div>
                                            <div className="text-[11px] font-mono text-slate-400">{t.slug}</div>
                                        </td>
                                        <td className="px-4 py-3 text-slate-700">{t.primary_property}</td>
                                        <td className="px-4 py-3 text-slate-600">
                                            {t.properties_count} prop ? {t.users_count} staff ? {t.reservations_count} res
                                        </td>
                                        <td className="px-4 py-3">
                                            <span
                                                className={`px-2 py-0.5 rounded-full text-[10px] font-bold uppercase ${
                                                    t.status === 'active'
                                                        ? 'bg-emerald-50 text-emerald-700'
                                                        : 'bg-rose-50 text-rose-700'
                                                }`}
                                            >
                                                {t.status}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-right space-x-2 whitespace-nowrap">
                                            <button
                                                type="button"
                                                onClick={() => router.post(`/admin/tenants/${t.id}/impersonate`)}
                                                className="px-3 py-1.5 rounded bg-indigo-50 text-indigo-700 border border-indigo-200 hover:bg-indigo-100 font-semibold"
                                            >
                                                Login as Tenant
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => router.post(`/admin/tenants/${t.id}/toggle-status`)}
                                                className={`px-3 py-1.5 rounded border font-semibold ${
                                                    t.status === 'active'
                                                        ? 'bg-rose-50 text-rose-700 border-rose-200 hover:bg-rose-100'
                                                        : 'bg-emerald-50 text-emerald-700 border-emerald-200 hover:bg-emerald-100'
                                                }`}
                                            >
                                                {t.status === 'active' ? 'Suspend' : 'Activate'}
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            </main>
        </div>
    );
}