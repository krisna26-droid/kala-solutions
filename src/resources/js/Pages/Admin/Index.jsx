import React, { useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import Modal from '../../Components/Modal';
import FlashBanner from '../../Components/FlashBanner';
import LanguageSwitcher from '../../Components/LanguageSwitcher';
import { statusLabel, useI18n } from '../../i18n';

export default function AdminIndex({ kpis, tenants }) {
    const { t } = useI18n();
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

    const inputCls =
        'w-full rounded-md border border-[#DCD9D0] bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

    return (
        <div className="min-h-screen bg-[#F7F6F3] text-zinc-900">
            <header className="h-14 bg-[#14171A] text-white px-6 flex items-center justify-between border-b border-zinc-800">
                <div className="flex items-center gap-3">
                    <div className="w-7 h-7 rounded-md bg-emerald-500/15 border border-emerald-400/30 flex items-center justify-center text-xs font-bold text-emerald-300">
                        K
                    </div>
                    <div>
                        <div className="text-[13px] font-semibold tracking-tight leading-tight">
                            {t('admin.title')}
                        </div>
                        <div className="text-[11px] text-zinc-400 leading-tight">
                            Kala Solutions SaaS &middot; Super Admin
                        </div>
                    </div>
                </div>
                <div className="flex items-center gap-3 text-xs">
                    <LanguageSwitcher />
                    <span className="font-mono text-[11px] text-zinc-400 hidden sm:inline">{auth?.user?.email}</span>
                    <Link href="/account/security" className="text-zinc-300 hover:text-white">
                        {t('nav.account_security')}
                    </Link>
                    <button
                        type="button"
                        onClick={() => router.post('/logout')}
                        className="px-2.5 py-1.5 rounded-md bg-white/10 hover:bg-white/15 text-zinc-100 text-xs font-medium transition-colors"
                    >
                        Logout
                    </button>
                </div>
            </header>

            <main className="max-w-7xl mx-auto p-6 space-y-5">
                <FlashBanner flash={flash} />

                <div className="grid grid-cols-2 sm:grid-cols-5 gap-3">
                    {[
                        ['Total Tenants', kpis.total_tenants, 'text-zinc-900'],
                        ['Active Tenants', kpis.active_tenants, 'text-emerald-700'],
                        ['Suspended', kpis.suspended_tenants, 'text-rose-700'],
                        ['Total Properties', kpis.total_properties, 'text-zinc-900'],
                        ['Reservations', kpis.total_reservations, 'text-zinc-900'],
                    ].map(([label, val, color]) => (
                        <div key={label} className="bg-white rounded-lg border border-[#E7E5E0] px-4 py-3.5">
                            <div className="text-[11px] uppercase tracking-wider text-zinc-500 font-medium">{label}</div>
                            <div className={`text-2xl font-semibold mt-1.5 tabular-nums ${color}`}>{val}</div>
                        </div>
                    ))}
                </div>

                <div className="flex items-center justify-between">
                    <div>
                        <h2 className="text-sm font-semibold text-zinc-900">{t('admin.tenants_heading')}</h2>
                        <p className="text-xs text-zinc-500 mt-0.5">Onboard new hotels, manage status, or impersonate tenant workspaces.</p>
                    </div>
                    <button
                        type="button"
                        onClick={() => setShowOnboard(true)}
                        className="px-3.5 py-2 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 transition-colors"
                    >
                        {t('admin.onboard_btn')}
                    </button>
                </div>

                <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-hidden">
                    <div className="overflow-x-auto">
                        <table className="w-full text-xs text-left">
                            <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                <tr>
                                    <th className="px-4 py-2.5">Tenant</th>
                                    <th className="px-4 py-2.5">Primary Property</th>
                                    <th className="px-4 py-2.5">Usage</th>
                                    <th className="px-4 py-2.5">Status</th>
                                    <th className="px-4 py-2.5 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[#F1EFEA]">
                                {tenants.map((t) => (
                                    <tr key={t.id} className="hover:bg-[#FAFAF8]">
                                        <td className="px-4 py-3">
                                            <div className="font-medium text-zinc-900">{t.name}</div>
                                            <div className="text-[11px] font-mono text-zinc-400">{t.slug}</div>
                                        </td>
                                        <td className="px-4 py-3 text-zinc-700">{t.primary_property}</td>
                                        <td className="px-4 py-3 font-mono text-[11px] text-zinc-600 tabular-nums">
                                            {t.properties_count} prop &middot; {t.users_count} staff &middot; {t.reservations_count} res
                                        </td>
                                        <td className="px-4 py-3">
                                            <span className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md border text-[11px] font-medium uppercase ${
                                                t.status === 'active'
                                                    ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                    : 'bg-rose-50 text-rose-700 border-rose-200'
                                            }`}>
                                                <span className={`w-1.5 h-1.5 rounded-full ${t.status === 'active' ? 'bg-emerald-500' : 'bg-rose-500'}`} />
                                                {statusLabel('tenant', t.status)}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-right space-x-1.5 whitespace-nowrap">
                                            <button
                                                type="button"
                                                onClick={() => router.post(`/admin/tenants/${t.id}/impersonate`)}
                                                className="px-2.5 py-1 rounded-md border border-[#DCD9D0] bg-white hover:bg-zinc-50 text-zinc-800 font-medium"
                                            >
                                                Login as Tenant
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => router.post(`/admin/tenants/${t.id}/toggle-status`)}
                                                className={`px-2.5 py-1 rounded-md border font-medium ${
                                                    t.status === 'active'
                                                        ? 'bg-rose-50 text-rose-700 border-rose-200 hover:bg-rose-100'
                                                        : 'bg-emerald-50 text-emerald-800 border-emerald-200 hover:bg-emerald-100'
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

            <Modal
                open={showOnboard}
                onClose={() => setShowOnboard(false)}
                title="1-Click Tenant Onboarding"
                subtitle="Creates an isolated tenant, primary property, and owner account."
                maxWidth="max-w-xl"
            >
                <form onSubmit={handleOnboard} className="space-y-4 text-xs">
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-600 mb-1">Tenant / Group Name *</label>
                            <input type="text" required placeholder="e.g. Ubud Serenity Group" value={form.data.tenant_name} onChange={(e) => form.setData('tenant_name', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-600 mb-1">First Property Name *</label>
                            <input type="text" required placeholder="e.g. Ubud Serenity Villas" value={form.data.property_name} onChange={(e) => form.setData('property_name', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-600 mb-1">Property Code *</label>
                            <input type="text" required maxLength={16} placeholder="e.g. USV" value={form.data.property_code} onChange={(e) => form.setData('property_code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-600 mb-1">Owner Full Name *</label>
                            <input type="text" required value={form.data.owner_name} onChange={(e) => form.setData('owner_name', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-600 mb-1">Owner Email *</label>
                            <input type="email" required value={form.data.owner_email} onChange={(e) => form.setData('owner_email', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-600 mb-1">Owner Password (min 8) *</label>
                            <input type="password" required minLength={8} value={form.data.owner_password} onChange={(e) => form.setData('owner_password', e.target.value)} className={inputCls} />
                        </div>
                    </div>
                    <div className="flex justify-end gap-2 pt-1">
                        <button type="button" onClick={() => setShowOnboard(false)} className="px-3.5 py-1.5 rounded-md border border-[#DCD9D0] bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                            Cancel
                        </button>
                        <button type="submit" disabled={form.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                            Create Tenant &amp; Property
                        </button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}
