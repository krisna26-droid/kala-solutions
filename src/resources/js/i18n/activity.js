import { formatMoney, sourceLabel, t } from './index';

/** Fields whose stored codes (dirty, in_progress, night_audit...) have a readable name. */
const CODED_FIELDS = [
    'status', 'previous_status', 'folio_status', 'priority', 'reason', 'by', 'via', 'rate_policy', 'type', 'kind',
    'bill_to', 'discount_type', 'purpose', 'from', 'to',
];

/** The translation of a key, or null when there is none (or the key is only a group of others). */
function known(key, locale) {
    const label = t(key, locale);
    return typeof label === 'string' && label !== key ? label : null;
}

const readable = (code) => String(code).replace(/[._]/g, ' ');

/** "reservation.checked_in" as staff read it; an action without a name yet stays readable. */
export function actionLabel(action, locale) {
    return known(`activity.actions.${action}`, locale)
        ?? readable(action.includes('.') ? action.slice(action.indexOf('.') + 1) : action);
}

/** What an entry is about: a booking code as it is, otherwise the kind of record and its number. */
export function targetLabel(target, locale) {
    if (!target.type) return target.label;
    const kind = known(`activity.targets.${target.type}`, locale);
    return kind ? `${kind} #${target.id}` : target.label;
}

const fieldLabel = (field, locale) => known(`activity.fields.${field}`, locale) ?? readable(field);

const isObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
const isChange = (value) => isObject(value) && 'from' in value && 'to' in value;

function valueText(field, value, currency, locale) {
    if (value === null || value === undefined || value === '') return '-';
    if (typeof value === 'boolean') return t(value ? 'activity.yes' : 'activity.no', locale);
    if (isChange(value)) {
        return `${valueText(field, value.from, currency, locale)} → ${valueText(field, value.to, currency, locale)}`;
    }
    if (Array.isArray(value)) {
        const names = ['fields', 'changed', 'filled_fields'].includes(field);
        return value.length === 0 ? '-' : value.map((item) => (names ? fieldLabel(item, locale) : valueText(field, item, currency, locale))).join(', ');
    }
    if (isObject(value)) return pairs(value, currency, locale).join(', ') || '-';
    if (field.endsWith('_minor')) return formatMoney(value, currency);
    if (field === 'rate_bps') return `${Number(value) / 100}%`;
    if (field === 'source') return sourceLabel(value, locale);
    if (CODED_FIELDS.includes(field)) return known(`activity.values.${value}`, locale) ?? String(value);
    return String(value);
}

function pairs(details, currency, locale) {
    return Object.entries(details).map(([field, value]) => `${fieldLabel(field, locale)}: ${valueText(field, value, currency, locale)}`);
}

/** One readable line of what an entry recorded; old and new values are shown as "old → new". */
export function detailsText(details, currency, locale, action = '') {
    if (!isObject(details)) return '';
    const { before, after, from, to, ...rest } = details;
    const changeField = action === 'reservation.total_recomputed' ? 'total_minor' : 'from';
    const parts = pairs(rest, details.currency_code ?? currency, locale);

    if (isObject(after)) {
        const old = isObject(before) ? before : {};
        parts.push(...pairs(
            Object.fromEntries(Object.entries(after)
                .filter(([field, value]) => !(field in old) || JSON.stringify(old[field]) !== JSON.stringify(value))
                .map(([field, value]) => [field, field in old ? { from: old[field], to: value } : value])),
            currency,
            locale,
        ));
    }
    if ('from' in details && 'to' in details) {
        parts.unshift(`${fieldLabel('change', locale)}: ${valueText(changeField, { from, to }, currency, locale)}`);
    } else if ('from' in details || 'to' in details) {
        parts.unshift(...pairs('from' in details ? { from } : { to }, currency, locale));
    }

    return parts.join(' · ');
}
