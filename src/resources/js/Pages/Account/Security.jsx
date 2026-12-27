import React, { useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import FlashBanner from '../../Components/FlashBanner';
import LanguageSwitcher from '../../Components/LanguageSwitcher';
import { useI18n } from '../../i18n';

const inputCls =
    'w-full px-3 py-2 rounded-md border border-[#DCD9D0] bg-white text-sm text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const primaryBtn =
    'px-3.5 py-2 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-xs font-medium transition-colors disabled:opacity-50';
const secondaryBtn =
    'px-3.5 py-2 rounded-md border border-[#DCD9D0] bg-white hover:bg-zinc-50 text-zinc-800 text-xs font-medium transition-colors disabled:opacity-50';

function RecoveryCodes({ codes, t }) {
    const [copied, setCopied] = useState(false);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(codes.join('\n'));
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        } catch {
            setCopied(false);
        }
    };

    return (
        <div className="rounded-lg border border-amber-300 bg-amber-50 p-4">
            <div className="text-xs font-semibold text-amber-900">{t('two_factor.recovery_title')}</div>
            <p className="text-[11px] text-amber-800 mt-1 leading-relaxed">{t('two_factor.recovery_warning')}</p>
            <ul className="mt-3 grid grid-cols-2 gap-1.5 font-mono text-xs text-zinc-900">
                {codes.map((code) => (
                    <li key={code} className="px-2 py-1 rounded bg-white border border-amber-200 text-center">{code}</li>
                ))}
            </ul>
            <button type="button" onClick={copy} className={`${secondaryBtn} mt-3`}>
                {copied ? t('two_factor.copied') : t('two_factor.copy')}
            </button>
        </div>
    );
}

function SetupPanel({ setup, t }) {
    const form = useForm({ code: '' });

    const submit = (e) => {
        e.preventDefault();
        form.post('/account/two-factor/confirm', { onError: () => form.reset('code') });
    };

    return (
        <div className="space-y-4">
            <div>
                <p className="text-xs text-zinc-700">{t('two_factor.scan_step')}</p>
                <div
                    className="mt-3 inline-block p-3 bg-white border border-[#E7E5E0] rounded-md [&>svg]:w-48 [&>svg]:h-48"
                    // Server-generated SVG (bacon-qr-code) containing only the QR paths.
                    dangerouslySetInnerHTML={{ __html: setup.qr_svg }}
                />
                <p className="text-[11px] text-zinc-500 mt-3">{t('two_factor.manual_key')}</p>
                <code className="mt-1 block font-mono text-xs text-zinc-900 break-all select-all bg-zinc-50 border border-[#E7E5E0] rounded px-2 py-1.5">
                    {setup.secret.replace(/(.{4})/g, '$1 ').trim()}
                </code>
            </div>
            <form onSubmit={submit} className="space-y-2 max-w-xs">
                <label htmlFor="confirm_code" className="block text-xs text-zinc-700">{t('two_factor.confirm_step')}</label>
                <input
                    id="confirm_code"
                    type="text"
                    inputMode="numeric"
                    maxLength={7}
                    autoComplete="one-time-code"
                    placeholder="123456"
                    value={form.data.code}
                    onChange={(e) => form.setData('code', e.target.value)}
                    className={`${inputCls} font-mono tracking-[0.3em]`}
                    required
                />
                {form.errors.code && <div className="text-xs text-rose-600" role="alert">{form.errors.code}</div>}
                <button type="submit" disabled={form.processing} className={primaryBtn}>
                    {form.processing ? t('two_factor.processing') : t('two_factor.confirm')}
                </button>
            </form>
        </div>
    );
}

function ManagePanel({ twoFactor, t }) {
    const [mode, setMode] = useState(null);
    const form = useForm({ password: '', code: '' });

    const close = () => {
        setMode(null);
        form.reset();
        form.clearErrors();
    };

    const submit = (e) => {
        e.preventDefault();
        const url = mode === 'disable' ? '/account/two-factor/disable' : '/account/two-factor/recovery-codes';
        form.post(url, { onSuccess: close, onError: () => form.reset('password', 'code') });
    };

    return (
        <div className="space-y-4">
            <div className="text-xs text-zinc-600">
                {t('two_factor.recovery_remaining')}: <strong className="text-zinc-900">{twoFactor.recovery_codes_remaining}</strong>
            </div>

            {mode === null && (
                <div className="flex flex-wrap gap-2">
                    <button type="button" className={secondaryBtn} onClick={() => setMode('regenerate')}>
                        {t('two_factor.regenerate')}
                    </button>
                    {twoFactor.required ? (
                        <p className="text-[11px] text-zinc-500 self-center">{t('two_factor.admin_cannot_disable')}</p>
                    ) : (
                        <button type="button" className={`${secondaryBtn} text-rose-700`} onClick={() => setMode('disable')}>
                            {t('two_factor.disable')}
                        </button>
                    )}
                </div>
            )}

            {mode !== null && (
                <form onSubmit={submit} className="space-y-3 max-w-xs">
                    {mode === 'disable' && <p className="text-[11px] text-zinc-500">{t('two_factor.disable_hint')}</p>}
                    <div>
                        <label htmlFor="current_password" className="block text-xs font-medium text-zinc-700 mb-1.5">{t('two_factor.password')}</label>
                        <input
                            id="current_password"
                            type="password"
                            autoComplete="current-password"
                            value={form.data.password}
                            onChange={(e) => form.setData('password', e.target.value)}
                            className={inputCls}
                            required
                        />
                        {form.errors.password && <div className="text-xs text-rose-600 mt-1">{form.errors.password}</div>}
                    </div>
                    {mode === 'disable' && (
                        <div>
                            <label htmlFor="disable_code" className="block text-xs font-medium text-zinc-700 mb-1.5">{t('two_factor.code_or_recovery')}</label>
                            <input
                                id="disable_code"
                                type="text"
                                autoComplete="one-time-code"
                                value={form.data.code}
                                onChange={(e) => form.setData('code', e.target.value)}
                                className={`${inputCls} font-mono`}
                                required
                            />
                            {form.errors.code && <div className="text-xs text-rose-600 mt-1">{form.errors.code}</div>}
                        </div>
                    )}
                    <div className="flex gap-2">
                        <button type="submit" disabled={form.processing} className={mode === 'disable' ? `${primaryBtn} bg-rose-700 hover:bg-rose-800` : primaryBtn}>
                            {form.processing ? t('two_factor.processing') : mode === 'disable' ? t('two_factor.disable') : t('two_factor.regenerate')}
                        </button>
                        <button type="button" onClick={close} className={secondaryBtn}>{t('two_factor.cancel')}</button>
                    </div>
                </form>
            )}
        </div>
    );
}

export default function Security({ twoFactor, setup, recoveryCodes, homeUrl }) {
    const { t, locale } = useI18n();
    const { flash, auth } = usePage().props;
    const enabledSince = twoFactor.confirmed_at
        ? new Date(twoFactor.confirmed_at).toLocaleDateString(locale === 'en' ? 'en-US' : 'id-ID', { dateStyle: 'medium' })
        : null;
    const canLeave = !twoFactor.required || twoFactor.enabled;

    return (
        <div className="min-h-screen bg-[#F7F6F3] text-zinc-900">
            <Head title={`${t('two_factor.page_title')} · Kala Solutions`} />
            <header className="bg-[#14171A] text-white px-6 py-3 flex items-center justify-between">
                <div className="flex items-center gap-3">
                    {canLeave && (
                        <Link href={homeUrl} className="text-xs text-zinc-400 hover:text-white">&larr; {t('two_factor.back')}</Link>
                    )}
                    <span className="text-[13px] font-semibold tracking-tight">{t('two_factor.page_title')}</span>
                </div>
                <div className="flex items-center gap-3 text-xs">
                    <LanguageSwitcher />
                    <span className="font-mono text-[11px] text-zinc-400 hidden sm:inline">{auth?.user?.email}</span>
                    <button
                        type="button"
                        onClick={() => router.post('/logout')}
                        className="px-2.5 py-1.5 rounded-md bg-white/10 hover:bg-white/15 text-zinc-100 text-xs font-medium transition-colors"
                    >
                        {t('nav.logout')}
                    </button>
                </div>
            </header>

            <main className="max-w-2xl mx-auto p-6 space-y-5">
                <FlashBanner flash={flash} />

                <div>
                    <h1 className="text-lg font-semibold tracking-tight">{t('two_factor.page_title')}</h1>
                    <p className="text-xs text-zinc-500 mt-1">{t('two_factor.page_subtitle')}</p>
                </div>

                {recoveryCodes?.length > 0 && <RecoveryCodes codes={recoveryCodes} t={t} />}

                <section className="bg-white rounded-lg border border-[#E7E5E0] p-6 space-y-4">
                    <div className="flex items-center justify-between gap-3">
                        <h2 className="text-sm font-semibold">{t('two_factor.section_title')}</h2>
                        <span
                            className={`px-2 py-0.5 rounded text-[10px] font-semibold uppercase tracking-wide ${
                                twoFactor.enabled ? 'bg-emerald-100 text-emerald-800' : 'bg-zinc-100 text-zinc-600'
                            }`}
                        >
                            {twoFactor.enabled ? t('two_factor.status_on') : t('two_factor.status_off')}
                        </span>
                    </div>

                    {twoFactor.required && !twoFactor.enabled && (
                        <div className="px-3 py-2 rounded-md bg-amber-50 border border-amber-200 text-[11px] text-amber-900">
                            {t('two_factor.required_notice')}
                        </div>
                    )}

                    {twoFactor.enabled ? (
                        <>
                            {enabledSince && (
                                <p className="text-xs text-zinc-600">{t('two_factor.enabled_since')} {enabledSince}</p>
                            )}
                            <ManagePanel twoFactor={twoFactor} t={t} />
                        </>
                    ) : setup ? (
                        <SetupPanel setup={setup} t={t} />
                    ) : (
                        <>
                            <p className="text-xs text-zinc-600 leading-relaxed">{t('two_factor.intro')}</p>
                            <button type="button" className={primaryBtn} onClick={() => router.post('/account/two-factor')}>
                                {t('two_factor.enable')}
                            </button>
                        </>
                    )}
                </section>
            </main>
        </div>
    );
}
