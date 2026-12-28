// Dates in the staff's language. Business dates are plain calendar days, so they are read as UTC
// and never shift with the browser's time zone.

const tagOf = (locale) => (locale === 'en' ? 'en-GB' : 'id-ID');
const dayOf = (iso) => new Date(`${String(iso).slice(0, 10)}T00:00:00Z`);

export function formatDate(iso, locale, options = { day: 'numeric', month: 'short', year: 'numeric' }) {
    if (!iso) return '';
    try {
        return new Intl.DateTimeFormat(tagOf(locale), { ...options, timeZone: 'UTC' }).format(dayOf(iso));
    } catch {
        return String(iso);
    }
}

/** "22–25 Des", "30 Des – 2 Jan", or with years when they differ. */
export function formatStay(checkIn, checkOut, locale) {
    if (!checkIn || !checkOut) return '';
    const a = dayOf(checkIn);
    const b = dayOf(checkOut);
    const sameYear = a.getUTCFullYear() === b.getUTCFullYear();
    const sameMonth = sameYear && a.getUTCMonth() === b.getUTCMonth();
    if (sameMonth) {
        return `${a.getUTCDate()}–${formatDate(checkOut, locale, { day: 'numeric', month: 'short' })}`;
    }
    const opts = sameYear ? { day: 'numeric', month: 'short' } : { day: 'numeric', month: 'short', year: 'numeric' };
    return `${formatDate(checkIn, locale, opts)} – ${formatDate(checkOut, locale, opts)}`;
}
