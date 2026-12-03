import React from 'react';
import { useForm } from '@inertiajs/react';
import { t } from '../../i18n';

export default function Login() {
    const { data, setData, post, processing, errors } = useForm({
        email: 'owner@kalapilot.test',
        password: 'Password123!',
    });

    const submit = (e) => {
        e.preventDefault();
        post('/login');
    };

    return (
        <div className="min-h-screen flex items-center justify-center bg-slate-100 p-4">
            <div className="w-full max-w-md bg-white rounded-xl shadow-sm border border-slate-200 p-8">
                <div className="text-xs font-bold uppercase tracking-wider text-teal-700">{t('app.name')}</div>
                <h1 className="text-xl font-bold text-slate-900 mt-1">{t('auth.title')}</h1>
                <p className="text-xs text-slate-500 mt-1">Pilot Demo: owner@kalapilot.test / Password123!</p>

                <form onSubmit={submit} className="mt-6 space-y-4">
                    <div>
                        <label className="block text-xs font-semibold text-slate-700 mb-1">{t('auth.email')}</label>
                        <input
                            type="email"
                            value={data.email}
                            onChange={(e) => setData('email', e.target.value)}
                            className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm"
                            required
                        />
                        {errors.email && <div className="text-xs text-rose-600 mt-1">{errors.email}</div>}
                    </div>
                    <div>
                        <label className="block text-xs font-semibold text-slate-700 mb-1">{t('auth.password')}</label>
                        <input
                            type="password"
                            value={data.password}
                            onChange={(e) => setData('password', e.target.value)}
                            className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm"
                            required
                        />
                    </div>
                    <button
                        type="submit"
                        disabled={processing}
                        className="w-full py-2.5 rounded-md bg-[#0f2942] hover:bg-slate-800 text-white text-sm font-semibold"
                    >
                        {t('auth.submit')}
                    </button>
                </form>
            </div>
        </div>
    );
}
