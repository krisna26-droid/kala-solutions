import React from 'react';
import { router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';

const ROLES = [
    { value: 'owner', label: 'Owner (Full Access)' },
    { value: 'manager', label: 'Manager' },
    { value: 'front_desk', label: 'Front Desk' },
    { value: 'housekeeping', label: 'Housekeeping' },
    { value: 'finance', label: 'Finance' },
];

export default function SettingsIndex({ property, staff }) {
    const { t } = useI18n();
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
        role: 'front_desk',
    });

    const inputCls =
        'w-full rounded-md border border-[#DCD9D0] bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

    return (
        <AppLayout title={t('settings.title')}>
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start">
                {/* Property Profile */}
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        propForm.post('/settings/property');
                    }}
                    className="bg-white rounded-lg border border-[#E7E5E0] p-5 space-y-4 text-xs"
                >
                    <div>
                        <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('settings.profile')}</h2>
                        <p className="text-zinc-500 mt-1">
                            Code: <span className="font-mono font-medium text-zinc-800">{property.code}</span> &middot; Business Date:{' '}
                            <span className="font-mono font-medium text-zinc-800">{property.current_business_date}</span>
                        </p>
                    </div>
                    <div className="space-y-3">
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">Property Name</label>
                            <input type="text" required value={propForm.data.name} onChange={(e) => propForm.setData('name', e.target.value)} className={inputCls} />
                        </div>
                        <div className="grid grid-cols-3 gap-2.5">
                            <div>
                                <label className="block text-[11px] font-medium text-zinc-500 mb-1">Timezone</label>
                                <input type="text" required value={propForm.data.timezone} onChange={(e) => propForm.setData('timezone', e.target.value)} className={`${inputCls} font-mono`} />
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-zinc-500 mb-1">Currency</label>
                                <input type="text" required maxLength={3} value={propForm.data.currency_code} onChange={(e) => propForm.setData('currency_code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-zinc-500 mb-1">Night Audit Hour</label>
                                <input type="number" required min={0} max={23} value={propForm.data.night_audit_hour} onChange={(e) => propForm.setData('night_audit_hour', e.target.value)} className={`${inputCls} font-mono`} />
                            </div>
                        </div>
                    </div>
                    <button type="submit" disabled={propForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                        {t('settings.save_property')}
                    </button>
                </form>

                {/* Staff RBAC */}
                <div className="space-y-4">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            staffForm.post('/settings/staff', { onSuccess: () => staffForm.reset('name', 'email', 'password') });
                        }}
                        className="bg-white rounded-lg border border-[#E7E5E0] p-5 space-y-3 text-xs"
                    >
                        <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('settings.add_staff')}</h2>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <input type="text" required placeholder="Full Name" value={staffForm.data.name} onChange={(e) => staffForm.setData('name', e.target.value)} className={inputCls} />
                            <input type="email" required placeholder="Email" value={staffForm.data.email} onChange={(e) => staffForm.setData('email', e.target.value)} className={inputCls} />
                            <input type="password" required minLength={8} placeholder="Password (min 8)" value={staffForm.data.password} onChange={(e) => staffForm.setData('password', e.target.value)} className={inputCls} />
                            <select value={staffForm.data.role} onChange={(e) => staffForm.setData('role', e.target.value)} className={inputCls}>
                                {ROLES.map((r) => (
                                    <option key={r.value} value={r.value}>{r.label}</option>
                                ))}
                            </select>
                        </div>
                        <button type="submit" disabled={staffForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                            {t('settings.create_staff')}
                        </button>
                    </form>

                    <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-hidden">
                        <div className="px-4 py-2.5 border-b border-[#ECEAE4] flex items-center justify-between">
                            <span className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('settings.team')}</span>
                            <span className="font-mono text-[11px] text-zinc-400 tabular-nums">{staff.length} users</span>
                        </div>
                        <table className="w-full text-xs text-left">
                            <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                <tr>
                                    <th className="px-4 py-2.5">Staff</th>
                                    <th className="px-4 py-2.5">Role (RBAC)</th>
                                    <th className="px-4 py-2.5 text-right">Joined</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-[#F1EFEA]">
                                {staff.map((s) => (
                                    <tr key={s.id} className="hover:bg-[#FAFAF8]">
                                        <td className="px-4 py-2.5">
                                            <div className="font-medium text-zinc-900">{s.name}</div>
                                            <div className="text-[11px] text-zinc-500">{s.email}</div>
                                        </td>
                                        <td className="px-4 py-2.5">
                                            <select
                                                value={s.role}
                                                onChange={(e) => router.post(`/settings/staff/${s.id}/role`, { role: e.target.value }, { preserveScroll: true })}
                                                className="rounded-md border border-[#DCD9D0] bg-white px-2 py-1 text-xs font-medium text-zinc-800 focus:outline-none focus:border-zinc-900"
                                            >
                                                {ROLES.map((r) => (
                                                    <option key={r.value} value={r.value}>{r.value}</option>
                                                ))}
                                            </select>
                                        </td>
                                        <td className="px-4 py-2.5 text-right font-mono text-[11px] text-zinc-400 tabular-nums">{s.created_at}</td>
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
