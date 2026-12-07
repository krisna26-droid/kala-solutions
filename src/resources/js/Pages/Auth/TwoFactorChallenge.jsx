import React, { useState } from 'react';
import { Link, useForm } from '@inertiajs/react';
import { useI18n } from '../../i18n';
import LanguageSwitcher from '../../Components/LanguageSwitcher';

export default function TwoFactorChallenge() {
    const { t } = useI18n();
    const [useRecovery, setUseRecovery] = useState(false);
    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({
        code: '',
        recovery_code: '',
    });

    const submit = (e) => {
        e.preventDefault();
        post('/login/two-factor', {
            onError: () => reset('code', 'recovery_code'),
        });
    };

    const toggleMode = () => {
        setUseRecovery((current) => !current);
        reset('code', 'recovery_code');
        clearErrors();
    };

    const inputCls =
        'w-full px-3 py-2 rounded-md border border-[#DCD9D0] bg-white text-sm text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
    const error = useRecovery ? errors.recovery_code : errors.code;

    return (
        <div className="min-h-screen flex flex-col bg-[#F7F6F3] text-zinc-900">
            <div className="p-5 flex justify-end">
                <LanguageSwitcher />
            </div>

            <div className="flex-1 flex items-center justify-center p-6 -mt-10">
                <div className="w-full max-w-sm bg-white rounded-lg border border-[#E7E5E0] p-7">
                    <div className="flex items-center gap-2 mb-5">
                        <div className="w-7 h-7 rounded-md bg-[#14171A] text-emerald-300 flex items-center justify-center text-xs font-bold">
                            K
                        </div>
                        <span className="text-xs font-semibold tracking-tight text-zinc-900">{t('app.name')}</span>
                    </div>

                    <h1 className="text-lg font-semibold tracking-tight text-zinc-900">{t('two_factor.challenge_title')}</h1>
                    <p className="text-xs text-zinc-500 mt-1">
                        {useRecovery ? t('two_factor.recovery_subtitle') : t('two_factor.challenge_subtitle')}
                    </p>

                    <form onSubmit={submit} className="mt-6 space-y-4">
                        {useRecovery ? (
                            <div>
                                <label htmlFor="recovery_code" className="block text-xs font-medium text-zinc-700 mb-1.5">
                                    {t('two_factor.recovery_code')}
                                </label>
                                <input
                                    id="recovery_code"
                                    type="text"
                                    autoComplete="one-time-code"
                                    autoFocus
                                    placeholder="XXXXX-XXXXX"
                                    value={data.recovery_code}
                                    onChange={(e) => setData('recovery_code', e.target.value)}
                                    className={`${inputCls} font-mono uppercase tracking-wider`}
                                    required
                                />
                            </div>
                        ) : (
                            <div>
                                <label htmlFor="code" className="block text-xs font-medium text-zinc-700 mb-1.5">
                                    {t('two_factor.code')}
                                </label>
                                <input
                                    id="code"
                                    type="text"
                                    inputMode="numeric"
                                    pattern="[0-9 ]*"
                                    maxLength={7}
                                    autoComplete="one-time-code"
                                    autoFocus
                                    placeholder="123456"
                                    value={data.code}
                                    onChange={(e) => setData('code', e.target.value)}
                                    className={`${inputCls} font-mono text-center text-lg tracking-[0.4em]`}
                                    required
                                />
                            </div>
                        )}
                        {error && <div className="text-xs text-rose-600" role="alert">{error}</div>}

                        <button
                            type="submit"
                            disabled={processing}
                            className="w-full py-2.5 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-xs font-medium transition-colors disabled:opacity-50"
                        >
                            {processing ? t('auth.submitting') : t('two_factor.verify')}
                        </button>
                    </form>

                    <div className="mt-5 space-y-2 text-center">
                        <button type="button" onClick={toggleMode} className="text-xs text-zinc-600 hover:text-zinc-900 underline underline-offset-2">
                            {useRecovery ? t('two_factor.use_code') : t('two_factor.use_recovery')}
                        </button>
                        <div>
                            <Link href="/login" className="text-[11px] text-zinc-400 hover:text-zinc-700">
                                {t('two_factor.back_to_login')}
                            </Link>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
