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

/**
 * A reservation source as staff read it: the translated name when there is one (Direct,
 * Booking.com), otherwise the code made readable ("travel_agent" becomes "Travel agent").
 */
export function sourceLabel(source, locale) {
    const code = String(source ?? '').trim();
    if (code === '') return '';
    const key = `reservation_detail.sources.${code}`;
    const label = t(key, locale);
    if (label !== key) return label;
    const words = code.replace(/[_-]+/g, ' ').trim();
    return words.charAt(0).toUpperCase() + words.slice(1);
}
