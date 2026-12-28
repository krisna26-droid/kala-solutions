import React, { useState } from 'react';
import { router, usePage } from '@inertiajs/react';

export default function LanguageSwitcher({ currentLocale }) {
    const { props } = usePage();
    const active = currentLocale || props?.locale || 'id';
    const [switching, setSwitching] = useState(false);

    const switchLocale = (locale) => {
        if (switching || locale === active) return;
        setSwitching(true);

        const currentPath =
            typeof window !== 'undefined'
                ? `${window.location.pathname}${window.location.search}`
                : undefined;

        router.post(
            '/locale',
            { locale, redirect: currentPath },
            {
                preserveScroll: true,
                preserveState: false,
                onFinish: () => setSwitching(false),
            }
        );
    };

    return (
        <div
            className={`inline-flex items-center rounded-full border border-line bg-white p-0.5 text-[12px] font-medium ${
                switching ? 'opacity-60 pointer-events-none' : ''
            }`}
        >
            {['id', 'en'].map((loc) => (
                <button
                    key={loc}
                    type="button"
                    disabled={switching}
                    onClick={() => switchLocale(loc)}
                    aria-pressed={active === loc}
                    className={`px-2.5 py-0.5 rounded-full uppercase transition-colors ${
                        active === loc
                            ? 'bg-zinc-900 text-white'
                            : 'text-zinc-500 hover:text-zinc-900'
                    }`}
                >
                    {loc}
                </button>
            ))}
        </div>
    );
}
