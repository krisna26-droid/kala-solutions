import React, { useState } from 'react';
import { router, useForm, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import Modal from '../../Components/Modal';
import FormErrors from '../../Components/FormErrors';
import BookingPolicyList from '../../Components/BookingPolicyList';
import TaxSettingsForm from '../../Components/TaxSettingsForm';
import BillingIdentityForm from '../../Components/BillingIdentityForm';
import StayRulesForm from '../../Components/StayRulesForm';
import GuestEmailSettingsForm from '../../Components/GuestEmailSettingsForm';
import { useI18n } from '../../i18n';

const ROLES = [{ value: 'owner' }, { value: 'manager' }, { value: 'front_desk' }, { value: 'housekeeping' }, { value: 'finance' }];

export default function SettingsIndex({ property, paymentGateways = [], staff, bookingPolicies = [], taxSettings = null, billingIdentity = null, stayRules = null, guestEmailSettings = null }) {
    const { t } = useI18n();
    const { properties = [], errors: pageErrors = {} } = usePage().props;
    const [showBranchModal, setShowBranchModal] = useState(false);
    const [editingStaff, setEditingStaff] = useState(null);
    const [passwordStaff, setPasswordStaff] = useState(null);

    const xenditGw = paymentGateways.find((g) => g.provider === 'xendit') || {
        provider: 'xendit',
        mode: 'simulated',
        base_url: 'https://api.xendit.co',
        is_active: true,
        has_secret_key: false,
        has_webhook_token: false,
        webhook_url: `/webhooks/payments/xendit/${property.code}`,
    };

    const propForm = useForm({
        name: property.name || '',
        timezone: property.timezone || 'Asia/Makassar',
        currency_code: property.currency_code || 'IDR',
        night_audit_hour: property.night_audit_hour ?? 2,
        require_id_at_check_in: Boolean(property.require_id_at_check_in),
        auto_night_audit: Boolean(property.auto_night_audit),
    });

    const branchForm = useForm({
        name: '',
        code: '',
        timezone: property.timezone || 'Asia/Makassar',
        currency_code: property.currency_code || 'IDR',
        night_audit_hour: 2,
    });

    const xenditForm = useForm({
        provider: 'xendit',
        mode: xenditGw.mode || 'simulated',
        base_url: xenditGw.base_url || 'https://api.xendit.co',
        secret_key: '',
        webhook_token: '',
        is_active: xenditGw.is_active ?? true,
    });

    const flywireGw = paymentGateways.find((g) => g.provider === 'flywire') || {
        provider: 'flywire',
        mode: 'simulated',
        base_url: 'https://payment-api.flywire.com',
        is_active: true,
        has_secret_key: false,
        has_webhook_token: false,
        webhook_url: `/webhooks/payments/flywire/${property.code}`,
    };

    const flywireForm = useForm({
        provider: 'flywire',
        mode: flywireGw.mode || 'simulated',
        base_url: flywireGw.base_url || 'https://payment-api.flywire.com',
        secret_key: '',
        webhook_token: '',
        is_active: flywireGw.is_active ?? true,
    });

    const staffForm = useForm({
        name: '',
        email: '',
        password: '',
        role: 'front_desk',
    });

    const editStaffForm = useForm({ name: '', email: '' });
    const passwordForm = useForm({ password: '' });

    const openEditStaff = (member) => {
        editStaffForm.clearErrors();
        editStaffForm.setData({ name: member.name, email: member.email });
        setEditingStaff(member);
    };

    const openPasswordStaff = (member) => {
        passwordForm.clearErrors();
        passwordForm.reset();
        setPasswordStaff(member);
    };

    const toggleStaffActive = (member) => {
        if (member.active && !window.confirm(t('settings.staff_deactivate_confirm').replace(':name', member.name))) return;
        router.post(`/settings/staff/${member.id}/${member.active ? 'deactivate' : 'reactivate'}`, {}, { preserveScroll: true });
    };

    const inputCls =
        'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

    return (
        <AppLayout title={t('settings.title')}>
            <div className="space-y-5">
                {/* Multi-Property Strip */}
                <div className="bg-white rounded-lg border border-line px-4 py-3 flex flex-wrap items-center justify-between gap-3 text-xs">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="text-[11px] font-semibold uppercase tracking-wider text-zinc-500">
                            {t('settings_page.tenant_properties')} ({properties.length || 1})
                        </span>
                        {properties.map((p) => (
                            <button
                                key={p.id}
                                type="button"
                                onClick={() => router.post('/properties/switch', { property_id: p.id })}
                                className={`px-2.5 py-1 rounded-md font-mono text-[11px] border transition-colors ${
                                    p.id === property.id
                                        ? 'bg-zinc-900 text-white border-zinc-900'
                                        : 'bg-surface-muted text-zinc-700 border-line hover:bg-zinc-100'
                                }`}
                            >
                                {p.code} &middot; {p.name}
                            </button>
                        ))}
                    </div>
                    <div className="flex items-center gap-2">
                        {property.direct_booking_url && (
                            <a
                                href={property.direct_booking_url}
                                target="_blank"
                                rel="noreferrer"
                                className="px-3 py-1.5 rounded-md border border-line-strong bg-surface-muted text-zinc-700 text-xs font-medium hover:bg-zinc-100"
                            >
                                {t('settings_page.booking_page')} &#8599;
                            </a>
                        )}
                        <button
                            type="button"
                            onClick={() => setShowBranchModal(true)}
                            className="px-3 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800"
                        >
                            {t('settings_page.add_branch')}
                        </button>
                    </div>
                </div>

                <div className="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start">
                    {/* Left Column: Property Profile + Per-Property Xendit Gateway */}
                    <div className="space-y-5">
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                propForm.post('/settings/property');
                            }}
                            className="bg-white rounded-lg border border-line p-5 space-y-4 text-xs"
                        >
                            <div>
                                <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('settings.profile')}</h2>
                                <p className="text-zinc-500 mt-1">
                                    {t('settings_page.code')} <span className="font-mono font-medium text-zinc-800">{property.code}</span> &middot; {t('settings_page.business_date')}{' '}
                                    <span className="font-mono font-medium text-zinc-800">{property.current_business_date}</span>
                                </p>
                            </div>
                            <FormErrors errors={propForm.errors} />
                            <div className="space-y-3">
                                <div>
                                    <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings_page.property_name')}</label>
                                    <input type="text" required value={propForm.data.name} onChange={(e) => propForm.setData('name', e.target.value)} className={inputCls} />
                                </div>
                                <div className="grid grid-cols-3 gap-2.5">
                                    <div>
                                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings_page.timezone')}</label>
                                        <input type="text" required value={propForm.data.timezone} onChange={(e) => propForm.setData('timezone', e.target.value)} className={`${inputCls} font-mono`} />
                                    </div>
                                    <div>
                                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings_page.currency')}</label>
                                        <input type="text" required maxLength={3} value={propForm.data.currency_code} onChange={(e) => propForm.setData('currency_code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                                    </div>
                                    <div>
                                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings_page.night_audit_hour')}</label>
                                        <input type="number" required min={0} max={23} value={propForm.data.night_audit_hour} onChange={(e) => propForm.setData('night_audit_hour', e.target.value)} className={`${inputCls} font-mono`} />
                                    </div>
                                </div>
                            </div>
                            <label className="flex items-start gap-2 text-[11px] text-zinc-700">
                                <input type="checkbox" className="mt-0.5" checked={propForm.data.require_id_at_check_in}
                                    onChange={(e) => propForm.setData('require_id_at_check_in', e.target.checked)} />
                                <span>
                                    {t('settings.require_id')}
                                    <span className="block text-zinc-500">{t('settings.require_id_hint')}</span>
                                </span>
                            </label>
                            <label className="flex items-start gap-2 text-[11px] text-zinc-700">
                                <input type="checkbox" className="mt-0.5" checked={propForm.data.auto_night_audit}
                                    onChange={(e) => propForm.setData('auto_night_audit', e.target.checked)} />
                                <span>
                                    {t('settings.auto_night_audit')}
                                    <span className="block text-zinc-500">{t('settings.auto_night_audit_hint')}</span>
                                </span>
                            </label>
                            <button type="submit" disabled={propForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                                {t('settings.save_property')}
                            </button>
                        </form>

                        <StayRulesForm rules={stayRules} currency={property.currency_code} />

                        <GuestEmailSettingsForm settings={guestEmailSettings} />

                        <BookingPolicyList policies={bookingPolicies} />

                        <TaxSettingsForm settings={taxSettings} />

                        <BillingIdentityForm identity={billingIdentity} propertyName={property.name} />

                        {/* Per-Property Xendit Gateway Credentials */}
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                xenditForm.post('/settings/payment-gateways', {
                                    preserveScroll: true,
                                    onSuccess: () => xenditForm.reset('secret_key', 'webhook_token'),
                                });
                            }}
                            className="bg-white rounded-lg border border-line p-5 space-y-4 text-xs"
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div>
                                    <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">
                                        {t('settings_page.xendit_title')} ({property.code})
                                    </h2>
                                    <p className="text-[11px] text-zinc-500 mt-0.5">
                                        {t('settings_page.gateway_hint')}
                                    </p>
                                </div>
                                <span className={`px-2 py-0.5 rounded-md border font-mono text-[10px] uppercase font-medium ${
                                    xenditGw.has_secret_key
                                        ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                        : 'bg-zinc-100 text-zinc-600 border-zinc-200'
                                }`}>
                                    {xenditGw.has_secret_key ? t('settings_page.key_set') : t('settings_page.simulated')}
                                </span>
                            </div>

                            <FormErrors errors={xenditForm.errors} />

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings_page.mode')}</label>
                                    <select value={xenditForm.data.mode} onChange={(e) => xenditForm.setData('mode', e.target.value)} className={inputCls}>
                                        <option value="simulated">{t('settings_page.mode_simulated')}</option>
                                        <option value="sandbox">{t('settings_page.xendit_sandbox')}</option>
                                        <option value="live">{t('settings_page.xendit_live')}</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings_page.api_base_url')}</label>
                                    <input type="url" value={xenditForm.data.base_url} onChange={(e) => xenditForm.setData('base_url', e.target.value)} className={`${inputCls} font-mono`} />
                                </div>
                                <div>
                                    <label className="block text-[11px] font-medium text-zinc-500 mb-1">
                                        {t('settings_page.secret_key')} {xenditGw.has_secret_key ? '(Configured)' : ''}
                                    </label>
                                    <input
                                        type="password"
                                        autoComplete="new-password"
                                        placeholder={xenditGw.has_secret_key ? '•••••••• (enter to rotate)' : 'xnd_development_...'}
                                        value={xenditForm.data.secret_key}
                                        onChange={(e) => xenditForm.setData('secret_key', e.target.value)}
                                        className={`${inputCls} font-mono`}
                                    />
                                </div>
                                <div>
                                    <label className="block text-[11px] font-medium text-zinc-500 mb-1">
                                        {t('settings_page.webhook_token')} {xenditGw.has_webhook_token ? '(Configured)' : ''}
                                    </label>
                                    <input
                                        type="password"
                                        autoComplete="new-password"
                                        placeholder={xenditGw.has_webhook_token ? '•••••••• (enter to rotate)' : 'X-Callback-Token'}
                                        value={xenditForm.data.webhook_token}
                                        onChange={(e) => xenditForm.setData('webhook_token', e.target.value)}
                                        className={`${inputCls} font-mono`}
                                    />
                                </div>
                            </div>

                            <div className="p-2.5 rounded-md bg-surface-muted border border-line-soft">
                                <div className="text-[10px] font-semibold uppercase tracking-wider text-zinc-500">
                                    {t('settings_page.xendit_webhook')}
                                </div>
                                <div className="mt-1 font-mono text-[11px] text-zinc-800 break-all select-all">
                                    {xenditGw.webhook_url}
                                </div>
                            </div>

                            <button type="submit" disabled={xenditForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                                {t('settings_page.save_xendit')}
                            </button>
                        </form>

                        {/* Per-Property Flywire International Gateway Credentials */}
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                flywireForm.post('/settings/payment-gateways', {
                                    preserveScroll: true,
                                    onSuccess: () => flywireForm.reset('secret_key', 'webhook_token'),
                                });
                            }}
                            className="bg-white rounded-lg border border-line p-5 space-y-4 text-xs"
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div>
                                    <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">
                                        {t('settings_page.flywire_title')} ({property.code})
                                    </h2>
                                    <p className="text-[11px] text-zinc-500 mt-0.5">
                                        {t('settings_page.flywire_hint')}
                                    </p>
                                </div>
                                <span className={`px-2 py-0.5 rounded-md border font-mono text-[10px] uppercase font-medium ${
                                    flywireGw.has_secret_key
                                        ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                        : 'bg-zinc-100 text-zinc-600 border-zinc-200'
                                }`}>
                                    {flywireGw.has_secret_key ? t('settings_page.key_set') : t('settings_page.simulated')}
                                </span>
                            </div>

                            <FormErrors errors={flywireForm.errors} />

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings_page.mode')}</label>
                                    <select value={flywireForm.data.mode} onChange={(e) => flywireForm.setData('mode', e.target.value)} className={inputCls}>
                                        <option value="simulated">{t('settings_page.mode_simulated')}</option>
                                        <option value="sandbox">{t('settings_page.flywire_sandbox')}</option>
                                        <option value="live">{t('settings_page.flywire_live')}</option>
                                    </select>
                                </div>
                                <div>
                                    <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings_page.api_base_url')}</label>
                                    <input type="url" value={flywireForm.data.base_url} onChange={(e) => flywireForm.setData('base_url', e.target.value)} className={`${inputCls} font-mono`} />
                                </div>
                                <div>
                                    <label className="block text-[11px] font-medium text-zinc-500 mb-1">
                                        {t('settings_page.api_secret_key')} {flywireGw.has_secret_key ? '(Configured)' : ''}
                                    </label>
                                    <input
                                        type="password"
                                        autoComplete="new-password"
                                        placeholder={flywireGw.has_secret_key ? '•••••••• (enter to rotate)' : 'fw_live_or_test_...'}
                                        value={flywireForm.data.secret_key}
                                        onChange={(e) => flywireForm.setData('secret_key', e.target.value)}
                                        className={`${inputCls} font-mono`}
                                    />
                                </div>
                                <div>
                                    <label className="block text-[11px] font-medium text-zinc-500 mb-1">
                                        {t('settings_page.hmac_secret')} {flywireGw.has_webhook_token ? '(Configured)' : ''}
                                    </label>
                                    <input
                                        type="password"
                                        autoComplete="new-password"
                                        placeholder={flywireGw.has_webhook_token ? '•••••••• (enter to rotate)' : 'HMAC-SHA256 Secret'}
                                        value={flywireForm.data.webhook_token}
                                        onChange={(e) => flywireForm.setData('webhook_token', e.target.value)}
                                        className={`${inputCls} font-mono`}
                                    />
                                </div>
                            </div>

                            <div className="p-2.5 rounded-md bg-surface-muted border border-line-soft">
                                <div className="text-[10px] font-semibold uppercase tracking-wider text-zinc-500">
                                    {t('settings_page.flywire_webhook')}
                                </div>
                                <div className="mt-1 font-mono text-[11px] text-zinc-800 break-all select-all">
                                    {flywireGw.webhook_url}
                                </div>
                            </div>

                            <button type="submit" disabled={flywireForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                                {t('settings_page.save_flywire')}
                            </button>
                        </form>
                    </div>

                    {/* Right Column: Staff RBAC */}
                    <div className="space-y-4">
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                staffForm.post('/settings/staff', { onSuccess: () => staffForm.reset('name', 'email', 'password') });
                            }}
                            className="bg-white rounded-lg border border-line p-5 space-y-3 text-xs"
                        >
                            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('settings.add_staff')}</h2>
                            <FormErrors errors={staffForm.errors} />
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                <input type="text" required placeholder={t('settings_page.full_name')} value={staffForm.data.name} onChange={(e) => staffForm.setData('name', e.target.value)} className={inputCls} />
                                <input type="email" required placeholder="Email" value={staffForm.data.email} onChange={(e) => staffForm.setData('email', e.target.value)} className={inputCls} />
                                <input type="password" required minLength={8} placeholder={t('settings_page.password_min')} value={staffForm.data.password} onChange={(e) => staffForm.setData('password', e.target.value)} className={inputCls} />
                                <select value={staffForm.data.role} onChange={(e) => staffForm.setData('role', e.target.value)} className={inputCls}>
                                    {ROLES.map((r) => (
                                        <option key={r.value} value={r.value}>{t(`settings_page.roles.${r.value}`)}</option>
                                    ))}
                                </select>
                            </div>
                            <button type="submit" disabled={staffForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                                {t('settings.create_staff')}
                            </button>
                        </form>

                        <div className="bg-white rounded-lg border border-line overflow-hidden">
                            <div className="px-4 py-2.5 border-b border-line-soft flex items-center justify-between">
                                <span className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('settings.team')}</span>
                                <span className="font-mono text-[11px] text-zinc-400 tabular-nums">{staff.length} {t('settings_page.users')}</span>
                            </div>
                            {pageErrors.staff && (
                                <div className="px-4 pt-3">
                                    <FormErrors errors={{ staff: pageErrors.staff }} />
                                </div>
                            )}
                            <table className="w-full text-xs text-left">
                                <thead className="bg-surface-muted border-b border-line-soft text-[11px] font-medium text-zinc-500">
                                    <tr>
                                        <th className="px-4 py-2.5">{t('settings_page.staff')}</th>
                                        <th className="px-4 py-2.5">{t('settings_page.role')}</th>
                                        <th className="px-4 py-2.5">{t('settings.staff_status')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('settings.staff_actions')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-line-soft">
                                    {staff.map((s) => (
                                        <tr key={s.id} className={`hover:bg-surface-muted ${s.active ? '' : 'opacity-60'}`}>
                                            <td className="px-4 py-2.5">
                                                <div className="font-medium text-zinc-900">
                                                    {s.name}
                                                    {s.is_me && <span className="ml-1.5 text-[10px] font-normal text-zinc-400">({t('settings.staff_you')})</span>}
                                                </div>
                                                <div className="text-[11px] text-zinc-500">{s.email}</div>
                                                <div className="text-[10px] text-zinc-400 font-mono tabular-nums">{t('settings.staff_joined')} {s.created_at}</div>
                                            </td>
                                            <td className="px-4 py-2.5">
                                                <select
                                                    value={s.role}
                                                    disabled={!s.active}
                                                    onChange={(e) => router.post(`/settings/staff/${s.id}/role`, { role: e.target.value }, { preserveScroll: true })}
                                                    className="rounded-md border border-line-strong bg-white px-2 py-1 text-xs font-medium text-zinc-800 focus:outline-none focus:border-zinc-900"
                                                >
                                                    {ROLES.map((r) => (
                                                        <option key={r.value} value={r.value}>{t(`settings_page.roles.${r.value}`)}</option>
                                                    ))}
                                                </select>
                                            </td>
                                            <td className="px-4 py-2.5">
                                                {s.active ? (
                                                    <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-medium text-emerald-800">
                                                        <span className="w-1.5 h-1.5 rounded-full bg-emerald-600" />
                                                        {t('settings.staff_active')}
                                                    </span>
                                                ) : (
                                                    <span className="inline-flex items-center gap-1.5 rounded-full bg-zinc-100 px-2 py-0.5 text-[11px] font-medium text-zinc-600">
                                                        <span className="w-1.5 h-1.5 rounded-full bg-zinc-400" />
                                                        {t('settings.staff_inactive')}
                                                        {s.deactivated_at && <span className="font-mono tabular-nums text-zinc-400">{s.deactivated_at}</span>}
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-2.5">
                                                <div className="flex flex-wrap justify-end gap-1.5">
                                                    <button type="button" onClick={() => openEditStaff(s)} className="px-2 py-1 rounded-md border border-line-strong bg-white text-[11px] font-medium text-zinc-700 hover:bg-zinc-50">
                                                        {t('settings.staff_edit')}
                                                    </button>
                                                    <button type="button" onClick={() => openPasswordStaff(s)} className="px-2 py-1 rounded-md border border-line-strong bg-white text-[11px] font-medium text-zinc-700 hover:bg-zinc-50">
                                                        {t('settings.staff_reset_password')}
                                                    </button>
                                                    {!s.is_me && (
                                                        <button
                                                            type="button"
                                                            onClick={() => toggleStaffActive(s)}
                                                            className={`px-2 py-1 rounded-md border text-[11px] font-medium ${
                                                                s.active
                                                                    ? 'border-rose-200 bg-white text-rose-700 hover:bg-rose-50'
                                                                    : 'border-emerald-200 bg-white text-emerald-700 hover:bg-emerald-50'
                                                            }`}
                                                        >
                                                            {s.active ? t('settings.staff_deactivate') : t('settings.staff_reactivate')}
                                                        </button>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            {/* Modal: Edit Staff */}
            <Modal open={editingStaff !== null} onClose={() => setEditingStaff(null)} title={t('settings.staff_edit_title')}>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        editStaffForm.post(`/settings/staff/${editingStaff.id}`, {
                            preserveScroll: true,
                            onSuccess: () => setEditingStaff(null),
                        });
                    }}
                    className="space-y-3 text-xs"
                >
                    <FormErrors errors={editStaffForm.errors} />
                    <div>
                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings.staff_name')} *</label>
                        <input type="text" required maxLength={100} value={editStaffForm.data.name} onChange={(e) => editStaffForm.setData('name', e.target.value)} className={inputCls} />
                    </div>
                    <div>
                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">Email *</label>
                        <input type="email" required maxLength={150} value={editStaffForm.data.email} onChange={(e) => editStaffForm.setData('email', e.target.value)} className={inputCls} />
                    </div>
                    <div className="pt-2 flex justify-end gap-2">
                        <button type="button" onClick={() => setEditingStaff(null)} className="px-3.5 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                            {t('settings.staff_cancel')}
                        </button>
                        <button type="submit" disabled={editStaffForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                            {t('settings.staff_save')}
                        </button>
                    </div>
                </form>
            </Modal>

            {/* Modal: Reset Staff Password */}
            <Modal
                open={passwordStaff !== null}
                onClose={() => setPasswordStaff(null)}
                title={t('settings.staff_reset_password_title').replace(':name', passwordStaff?.name ?? '')}
                subtitle={t('settings.staff_reset_password_hint')}
            >
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        passwordForm.post(`/settings/staff/${passwordStaff.id}/password`, {
                            preserveScroll: true,
                            onSuccess: () => {
                                passwordForm.reset();
                                setPasswordStaff(null);
                            },
                        });
                    }}
                    className="space-y-3 text-xs"
                >
                    <FormErrors errors={passwordForm.errors} />
                    <div>
                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings.staff_new_password')} *</label>
                        <input type="password" required minLength={8} autoComplete="new-password" value={passwordForm.data.password} onChange={(e) => passwordForm.setData('password', e.target.value)} className={inputCls} />
                    </div>
                    <div className="pt-2 flex justify-end gap-2">
                        <button type="button" onClick={() => setPasswordStaff(null)} className="px-3.5 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                            {t('settings.staff_cancel')}
                        </button>
                        <button type="submit" disabled={passwordForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                            {t('settings.staff_set_password')}
                        </button>
                    </div>
                </form>
            </Modal>

            {/* Modal: Add Branch Property */}
            <Modal
                open={showBranchModal}
                onClose={() => setShowBranchModal(false)}
                title={t('settings_page.add_branch_title')}
                subtitle="Create another hotel or villa under the same tenant with isolated inventory & payment keys."
            >
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        branchForm.post('/settings/properties', {
                            onSuccess: () => {
                                branchForm.reset('name', 'code');
                                setShowBranchModal(false);
                            },
                        });
                    }}
                    className="space-y-3 text-xs"
                >
                    <FormErrors errors={branchForm.errors} />
                    <div>
                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings_page.property_name_req')}</label>
                        <input type="text" required placeholder={t('settings_page.property_name_ph')} value={branchForm.data.name} onChange={(e) => branchForm.setData('name', e.target.value)} className={inputCls} />
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings_page.property_code_req')}</label>
                            <input type="text" required maxLength={16} placeholder={t('settings_page.property_code_ph')} value={branchForm.data.code} onChange={(e) => branchForm.setData('code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings_page.currency_req')}</label>
                            <input type="text" required maxLength={3} value={branchForm.data.currency_code} onChange={(e) => branchForm.setData('currency_code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                        </div>
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings_page.timezone_req')}</label>
                            <input type="text" required value={branchForm.data.timezone} onChange={(e) => branchForm.setData('timezone', e.target.value)} className={`${inputCls} font-mono`} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('settings_page.night_audit_hour_req')}</label>
                            <input type="number" required min={0} max={23} value={branchForm.data.night_audit_hour} onChange={(e) => branchForm.setData('night_audit_hour', e.target.value)} className={`${inputCls} font-mono`} />
                        </div>
                    </div>
                    <div className="pt-2 flex justify-end gap-2">
                        <button type="button" onClick={() => setShowBranchModal(false)} className="px-3.5 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                            {t('settings_page.cancel')}
                        </button>
                        <button type="submit" disabled={branchForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                            {t('settings_page.create_branch')}
                        </button>
                    </div>
                </form>
            </Modal>
        </AppLayout>
    );
}
