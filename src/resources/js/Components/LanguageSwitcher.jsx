import React from 'react';
import { router } from '@inertiajs/react';

export default function LanguageSwitcher({ currentLocale = 'id' }) {
    const switchLocale = (locale) => {
        if (locale === currentLocale) return;
        router.post('/locale', { locale }, { preserveScroll: true });
    };

    return (
        <div className="inline-flex items-center rounded-md border border-slate-200 bg-white p-0.5 text-xs font-medium">
            <button
                type="button"
                onClick={() => switchLocale('id')}
                className={`px-2 py-1 rounded ${
                    currentLocale === 'id'
                        ? 'bg-slate-900 text-white'
                        : 'text-slate-600 hover:text-slate-900'
                }`}
            >
                ID
            </button>
            <button
                type="button"
                onClick={() => switchLocale('en')}
                className={`px-2 py-1 rounded ${
                    currentLocale === 'en'
                        ? 'bg-slate-900 text-white'
                        : 'text-slate-600 hover:text-slate-900'
                }`}
            >
                EN
            </button>
        </div>
    );
}
