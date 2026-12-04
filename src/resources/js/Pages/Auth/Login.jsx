import React from 'react';
import { useForm } from '@inertiajs/react';
import { useI18n } from '../../i18n';
import LanguageSwitcher from '../../Components/LanguageSwitcher';

export default function Login() {
    const { t } = useI18n();
    const { data, setData, post, processing, errors } = useForm({
        email: '',
        password: '',
    });

    const submit = (e) => {
        e.preventDefault();
        post('/login');
    };

    const inputCls =
        'w-full px-3 py-2 rounded-md border border-[#DCD9D0] bg-white text-sm text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

    return (
        <div className="min-h-screen flex bg-[#F7F6F3] text-zinc-900">
            <div className="hidden lg:flex lg:w-[44%] bg-[#14171A] text-zinc-200 p-12 flex-col justify-between border-r border-zinc-800">
                <div className="flex items-center gap-2.5">
                    <div className="w-8 h-8 rounded-md bg-emerald-500/15 border border-emerald-400/30 flex items-center justify-center text-sm font-bold text-emerald-300">
                        K
                    </div>
                    <div>
                        <div className="text-sm font-semibold text-white tracking-tight">{t('app.name')}</div>
                        <div className="text-xs text-zinc-400">{t('app.subtitle')}</div>
                    </div>
                </div>

                <div className="max-w-sm space-y-4">
                    <div className="text-[11px] font-mono uppercase tracking-widest text-emerald-400">
                        {t('auth.badge')}
                    </div>
                    <h2 className="text-2xl font-semibold tracking-tight text-white leading-snug">
                        {t('auth.headline')}
                    </h2>
                    <p className="text-xs text-zinc-400 leading-relaxed">
                        {t('auth.description')}
                    </p>
                </div>

                <div className="text-[11px] font-mono text-zinc-500">
                    Kala Solutions PMS
                </div>
            </div>

            <div className="flex-1 flex flex-col">
                <div className="p-5 flex justify-end">
                    <LanguageSwitcher />
                </div>

                <div className="flex-1 flex items-center justify-center p-6 -mt-10">
                    <div className="w-full max-w-sm bg-white rounded-lg border border-[#E7E5E0] p-7">
                        <div className="lg:hidden flex items-center gap-2 mb-5">
                            <div className="w-7 h-7 rounded-md bg-[#14171A] text-emerald-300 flex items-center justify-center text-xs font-bold">
                                K
                            </div>
                            <span className="text-xs font-semibold tracking-tight text-zinc-900">{t('app.name')}</span>
                        </div>

                        <h1 className="text-lg font-semibold tracking-tight text-zinc-900">{t('auth.title')}</h1>
                        <p className="text-xs text-zinc-500 mt-1">{t('auth.subtitle')}</p>

                        <form onSubmit={submit} className="mt-6 space-y-4">
                            <div>
                                <label className="block text-xs font-medium text-zinc-700 mb-1.5">{t('auth.email')}</label>
                                <input
                                    type="email"
                                    autoComplete="email"
                                    placeholder={t('auth.email_placeholder')}
                                    value={data.email}
                                    onChange={(e) => setData('email', e.target.value)}
                                    className={inputCls}
                                    required
                                />
                                {errors.email && <div className="text-xs text-rose-600 mt-1">{errors.email}</div>}
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-zinc-700 mb-1.5">{t('auth.password')}</label>
                                <input
                                    type="password"
                                    autoComplete="current-password"
                                    placeholder={t('auth.password_placeholder')}
                                    value={data.password}
                                    onChange={(e) => setData('password', e.target.value)}
                                    className={inputCls}
                                    required
                                />
                            </div>
                            <button
                                type="submit"
                                disabled={processing}
                                className="w-full py-2.5 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-xs font-medium transition-colors disabled:opacity-50"
                            >
                                {processing ? t('auth.submitting') : t('auth.submit')}
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    );
}
