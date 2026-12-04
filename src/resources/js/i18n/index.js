import { usePage } from '@inertiajs/react';
import id from './id.json';
import en from './en.json';

const dictionaries = { id, en };
let activeLocale = 'id';

export function setActiveLocale(locale) {
    if (locale && dictionaries[locale]) {
        activeLocale = locale;
    }
}

export function t(key, locale) {
    const lang = locale || activeLocale || 'id';
    const dict = dictionaries[lang] || id;
    const resolved = key.split('.').reduce((acc, part) => (acc && acc[part] !== undefined ? acc[part] : undefined), dict);
    if (resolved !== undefined) return resolved;
    const fallback = key.split('.').reduce((acc, part) => (acc && acc[part] !== undefined ? acc[part] : undefined), id);
    return fallback !== undefined ? fallback : key;
}

export function useI18n() {
    const { props } = usePage();
    const locale = props?.locale && dictionaries[props.locale] ? props.locale : activeLocale;
    setActiveLocale(locale);
    return {
        locale,
        t: (key) => t(key, locale),
    };
}

export function formatMoney(minor, currency = 'IDR') {
    const intlLocale = activeLocale === 'en' ? 'en-US' : 'id-ID';
    return new Intl.NumberFormat(intlLocale, {
        style: 'currency',
        currency,
        maximumFractionDigits: currency === 'IDR' ? 0 : 2,
    }).format(Number(minor || 0));
}
