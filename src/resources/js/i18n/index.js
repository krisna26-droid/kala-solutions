import id from './id.json';

const dictionaries = { id };

export function t(key, locale = 'id') {
    const dict = dictionaries[locale] || id;
    return key.split('.').reduce((acc, part) => (acc && acc[part] !== undefined ? acc[part] : key), dict);
}

export function formatMoney(minor, currency = 'IDR') {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency,
        maximumFractionDigits: currency === 'IDR' ? 0 : 2,
    }).format(Number(minor || 0));
}
