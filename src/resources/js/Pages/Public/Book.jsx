import React, { useEffect, useRef, useState } from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import Modal from '../../Components/Modal';
import FlashBanner from '../../Components/FlashBanner';
import FormErrors from '../../Components/FormErrors';
import LanguageSwitcher from '../../Components/LanguageSwitcher';
import PublicPolicySummary from '../../Components/PublicPolicySummary';
import StayRules from '../../Components/StayRules';

function fmtMoney(minor, currency = 'IDR') {
    const num = Number(minor || 0);
    return `${currency} ${num.toLocaleString('en-US')}`;
}

/** True when a policy's own name already tells the guest there is no refund ("Non-refundable"). */
function saysNonRefundable(name) {
    return /non[\s-]?refundable/i.test(String(name ?? ''));
}

const PRICING_LABELS = {
    per_stay: 'per stay',
    per_night: 'per night',
    per_guest: 'per guest',
    per_guest_per_night: 'per guest per night',
};

/** Same rule as the server (BookingPolicyService::depositDue): what is paid now on a total. */
function depositDue(terms, total, nights) {
    if (!terms) return total;
    const n = Math.max(1, nights);
    const percent = Math.max(0, Math.min(100, parseInt(terms.deposit_percent ?? 0, 10) || 0));
    let amount = 0;
    switch (terms.deposit_type ?? 'full_stay') {
        case 'first_night': amount = Math.floor(total / n); break;
        case 'percent': amount = Math.floor((total * percent + 50) / 100); break;
        case 'full_stay': amount = total; break;
        default: amount = 0;
    }
    return Math.min(amount, total);
}

const PROMO_REASONS = {
    not_found: 'This promo code is not valid.',
    inactive: 'This promo code has ended.',
    expired: 'This promo code has ended.',
    scheduled: 'This promo code is not available yet.',
    used_up: 'This promo code has been fully used.',
    stay_dates: 'This promo code is not valid for these arrival dates.',
    min_nights: 'This promo code needs a longer stay.',
};

/** C8.3: the room type's cover photo; tapping it opens the gallery. */
function RoomCover({ roomType, onOpen }) {
    const cover = roomType.photos[0];
    const count = roomType.photos.length;

    return (
        <button
            type="button"
            onClick={() => onOpen(0)}
            className="group relative block w-full md:w-72 shrink-0 aspect-[4/3] md:aspect-auto md:min-h-48 bg-zinc-100 overflow-hidden focus:outline-none focus-visible:ring-2 focus-visible:ring-zinc-900"
            aria-label={`View ${count} photo${count > 1 ? 's' : ''} of ${roomType.name}`}
        >
            <img
                src={cover.url}
                alt={cover.caption || roomType.name}
                width={cover.width}
                height={cover.height}
                loading="lazy"
                decoding="async"
                className="absolute inset-0 w-full h-full object-cover transition-transform duration-300 group-hover:scale-[1.02]"
            />
            {count > 1 && (
                <span className="absolute bottom-2 right-2 px-2 py-1 rounded-md bg-zinc-950/70 text-white text-[11px] font-medium">
                    {count} photos
                </span>
            )}
        </button>
    );
}

/** C8.3: room description, folded to three lines when it is long. */
function RoomDescription({ text }) {
    const [open, setOpen] = useState(false);
    const long = text.length > 180 || text.split('\n').length > 3;

    return (
        <div className="text-xs text-zinc-600 leading-relaxed">
            <p className={`whitespace-pre-line ${long && !open ? 'line-clamp-3' : ''}`}>{text}</p>
            {long && (
                <button type="button" onClick={() => setOpen((v) => !v)} className="mt-1 text-[11px] font-medium text-zinc-900 underline underline-offset-2">
                    {open ? 'Show less' : 'Read more'}
                </button>
            )}
        </div>
    );
}

/** C8.3: full-screen gallery with buttons, arrow keys and swipe. */
function Lightbox({ roomType, index, onIndex, onClose }) {
    const photos = roomType.photos;
    const photo = photos[index];
    const touchX = useRef(null);
    const go = (step) => onIndex((index + step + photos.length) % photos.length);

    useEffect(() => {
        const onKey = (e) => {
            if (e.key === 'Escape') onClose();
            if (e.key === 'ArrowRight') go(1);
            if (e.key === 'ArrowLeft') go(-1);
        };
        window.addEventListener('keydown', onKey);
        const overflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        return () => {
            window.removeEventListener('keydown', onKey);
            document.body.style.overflow = overflow;
        };
    });

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label={`${roomType.name} photos`}
            className="fixed inset-0 z-50 flex flex-col bg-zinc-950/95 text-white"
            onTouchStart={(e) => { touchX.current = e.touches[0].clientX; }}
            onTouchEnd={(e) => {
                if (touchX.current === null) return;
                const dx = e.changedTouches[0].clientX - touchX.current;
                touchX.current = null;
                if (Math.abs(dx) > 40 && photos.length > 1) go(dx < 0 ? 1 : -1);
            }}
        >
            <div className="flex items-center justify-between px-4 py-3 text-xs">
                <span className="font-medium truncate">{roomType.name}</span>
                <div className="flex items-center gap-3 shrink-0">
                    <span className="font-mono text-zinc-300">{index + 1} / {photos.length}</span>
                    <button type="button" onClick={onClose} className="px-2.5 py-1 rounded-md border border-white/30 hover:bg-white/10" aria-label="Close gallery">Close</button>
                </div>
            </div>
            <div className="relative flex-1 min-h-0 flex items-center justify-center px-2 sm:px-14">
                <img
                    key={photo.id}
                    src={photo.url}
                    alt={photo.caption || roomType.name}
                    width={photo.width}
                    height={photo.height}
                    className="max-h-full max-w-full object-contain select-none"
                    draggable={false}
                />
                {photos.length > 1 && (
                    <>
                        <button type="button" onClick={() => go(-1)} aria-label="Previous photo"
                            className="hidden sm:flex absolute left-2 top-1/2 -translate-y-1/2 w-10 h-10 items-center justify-center rounded-full bg-white/10 hover:bg-white/20 text-lg">‹</button>
                        <button type="button" onClick={() => go(1)} aria-label="Next photo"
                            className="hidden sm:flex absolute right-2 top-1/2 -translate-y-1/2 w-10 h-10 items-center justify-center rounded-full bg-white/10 hover:bg-white/20 text-lg">›</button>
                    </>
                )}
            </div>
            <div className="px-4 py-3 min-h-12 text-center text-xs text-zinc-200">
                {photo.caption || ''}
                {photos.length > 1 && <div className="sm:hidden mt-1 text-[10px] text-zinc-400">Swipe to see more</div>}
            </div>
        </div>
    );
}

export default function PublicBook({ property, search, offers = [], addons = [], policy = null, promo = null }) {
    const [checkIn, setCheckIn] = useState(search.check_in);
    const [checkOut, setCheckOut] = useState(search.check_out);
    const [adults, setAdults] = useState(search.adults);
    const [promoCode, setPromoCode] = useState(promo?.code ?? '');
    const appliedPromo = promo?.status === 'applied' ? promo.code : '';
    const [selectedOffer, setSelectedOffer] = useState(null); // { roomType, plan }
    const [gallery, setGallery] = useState(null); // { roomType, index }

    const form = useForm({
        room_type_id: '',
        rate_plan_id: '',
        check_in_date: search.check_in,
        check_out_date: search.check_out,
        adults: search.adults,
        first_name: '',
        last_name: '',
        email: '',
        phone: '',
        nationality_code: 'ID',
        notes: '',
        promo_code: appliedPromo,
        addons: [],
    });

    // C8.2c: extras picked in the checkout; the total and what is paid now include them.
    const pickedAddons = addons.filter((a) => form.data.addons.includes(a.id));
    const addonsTotal = pickedAddons.reduce((sum, a) => sum + Number(a.total_minor || 0), 0);
    const grandTotal = selectedOffer ? Number(selectedOffer.plan.total_minor || 0) + addonsTotal : 0;
    const dueNow = selectedOffer
        ? (addonsTotal === 0 ? Number(selectedOffer.plan.deposit_due_minor ?? grandTotal) : depositDue(selectedOffer.plan.policy, grandTotal, search.nights))
        : 0;
    const toggleAddon = (id) => form.setData('addons', form.data.addons.includes(id) ? form.data.addons.filter((x) => x !== id) : [...form.data.addons, id]);

    const handleSearch = (e) => {
        e.preventDefault();
        router.get(
            `/book/${property.code}`,
            { check_in: checkIn, check_out: checkOut, adults, ...(promoCode.trim() ? { promo: promoCode.trim() } : {}) },
            { preserveState: false }
        );
    };

    const openCheckout = (roomType, plan) => {
        setSelectedOffer({ roomType, plan });
        form.setData({
            ...form.data,
            room_type_id: roomType.id,
            rate_plan_id: plan.id || '',
            check_in_date: search.check_in,
            check_out_date: search.check_out,
            adults: search.adults,
            promo_code: plan.promo_applied ? appliedPromo : '',
        });
    };

    const submitCheckout = (e) => {
        e.preventDefault();
        form.post(`/book/${property.code}/checkout`);
    };

    // 16px text on phones: iOS zooms the page into any smaller field the guest taps.
    const inputCls =
        'w-full rounded-md border border-[#DCD9D0] bg-white px-3 py-2 text-base sm:text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

    return (
        <div className="min-h-screen bg-[#F6F5F1] text-zinc-900">
            <Head title={`Book Direct · ${property.name}`} />

            {/* Editorial Top Header */}
            <header className="bg-[#14171A] text-white border-b border-zinc-800">
                <div className="max-w-5xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-4">
                    <div className="min-w-0">
                        <div className="flex items-center gap-2">
                            <span className="text-sm sm:text-base font-semibold tracking-tight truncate">{property.name}</span>
                            <span className="font-mono text-[10px] px-1.5 py-0.5 rounded bg-white/10 text-zinc-300 border border-white/10">
                                {property.code}
                            </span>
                        </div>
                        <div className="text-[11px] text-zinc-400">Official Direct Booking &middot; Instant Confirmation</div>
                    </div>
                    <LanguageSwitcher />
                </div>
            </header>

            <main className="max-w-5xl mx-auto px-4 sm:px-6 py-6 sm:py-8 space-y-6">
                <FlashBanner />

                {/* Search Strip */}
                <form
                    onSubmit={handleSearch}
                    className="bg-white rounded-xl border border-[#E7E5E0] p-4 sm:p-5 grid grid-cols-2 lg:grid-cols-5 gap-3 items-end shadow-xs"
                >
                    <div>
                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">Check-in</label>
                        <input type="date" required value={checkIn} onChange={(e) => setCheckIn(e.target.value)} className={`${inputCls} font-mono`} />
                    </div>
                    <div>
                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">Check-out</label>
                        <input type="date" required value={checkOut} onChange={(e) => setCheckOut(e.target.value)} className={`${inputCls} font-mono`} />
                    </div>
                    <div>
                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">Guests (Adults)</label>
                        <select value={adults} onChange={(e) => setAdults(Number(e.target.value))} className={inputCls}>
                            {[1, 2, 3, 4, 5, 6].map((n) => (
                                <option key={n} value={n}>{n} Adult{n > 1 ? 's' : ''}</option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">Promo code</label>
                        <input type="text" maxLength={30} placeholder="Optional" value={promoCode}
                            onChange={(e) => setPromoCode(e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                    </div>
                    <button
                        type="submit"
                        className="col-span-2 lg:col-span-1 w-full py-2.5 lg:py-2 px-4 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 transition-colors"
                    >
                        Check Availability ({search.nights} night{search.nights > 1 ? 's' : ''})
                    </button>
                </form>

                {promo && (
                    promo.status === 'applied' ? (
                        <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-xs text-emerald-800">
                            Promo <span className="font-mono font-semibold">{promo.code}</span> applied
                            {promo.name ? ` (${promo.name})` : ''}:{' '}
                            {promo.discount_type === 'percent'
                                ? `${promo.discount_value}% off the room price`
                                : `${fmtMoney(promo.discount_value, property.currency_code)} off the stay`}.
                        </div>
                    ) : (
                        <div className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-2.5 text-xs text-amber-800">
                            <span className="font-mono font-semibold">{promo.code}</span>: {PROMO_REASONS[promo.reason] ?? 'This promo code cannot be used.'}
                        </div>
                    )
                )}

                {/* Room Offers */}
                <div className="space-y-4">
                    {offers.length === 0 ? (
                        <div className="bg-white rounded-xl border border-[#E7E5E0] p-10 text-center text-xs text-zinc-500">
                            No room types are currently published for {property.name}.
                        </div>
                    ) : (
                        offers.map((rt) => (
                            <div key={rt.id} className="bg-white rounded-xl border border-[#E7E5E0] overflow-hidden">
                                <div className="flex flex-col md:flex-row border-b border-[#ECEAE4] bg-[#FAFAF8]">
                                    {rt.photos?.length > 0 && (
                                        <RoomCover roomType={rt} onOpen={(index) => setGallery({ roomType: rt, index })} />
                                    )}
                                    <div className="flex-1 min-w-0 px-5 py-4 space-y-2">
                                        <div className="flex flex-wrap items-start justify-between gap-2">
                                            <div>
                                                <div className="flex items-center gap-2">
                                                    <h2 className="text-sm font-semibold text-zinc-900">{rt.name}</h2>
                                                    <span className="font-mono text-[10px] px-1.5 py-0.5 rounded bg-white border border-[#E7E5E0] text-zinc-600">
                                                        {rt.code}
                                                    </span>
                                                </div>
                                                <p className="text-[11px] text-zinc-500 mt-0.5">
                                                    Up to {rt.max_occupancy} guest(s) &middot; {search.nights} night(s) ({search.check_in} &rarr; {search.check_out})
                                                </p>
                                            </div>
                                            <span
                                                className={`px-2.5 py-1 rounded-md border font-mono text-[11px] font-medium ${
                                                    rt.available_units > 0
                                                        ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                        : 'bg-rose-50 text-rose-800 border-rose-200'
                                                }`}
                                            >
                                                {rt.available_units > 0 ? `${rt.available_units} room(s) left` : 'Sold Out'}
                                            </span>
                                        </div>
                                        {rt.description && <RoomDescription text={rt.description} />}
                                    </div>
                                </div>

                                <div className="divide-y divide-[#F1EFEA]">
                                    {rt.plans.map((plan, idx) => (
                                        <div key={plan.id ?? idx} className="px-5 py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                            <div className="space-y-1">
                                                <div className="flex items-center gap-2">
                                                    <span className="text-xs font-semibold text-zinc-900">{plan.name}</span>
                                                    <span className="font-mono text-[10px] px-1.5 py-0.5 rounded bg-zinc-100 text-zinc-600">
                                                        {plan.meal_plan}
                                                    </span>
                                                </div>
                                                {plan.restriction_message ? (
                                                    <div className="text-[11px] text-rose-700 font-medium">{plan.restriction_message}</div>
                                                ) : (
                                                    <div className="text-[11px] text-zinc-500">
                                                        Room subtotal: <span className="font-mono">{fmtMoney(plan.subtotal_minor, property.currency_code)}</span>
                                                        {plan.tax_lines.length > 0 && (
                                                            <span>
                                                                {' '}+ taxes &amp; service ({plan.tax_lines.map((l) => l.name).join(', ')})
                                                            </span>
                                                        )}
                                                    </div>
                                                )}
                                                {plan.policy && (
                                                    <div className={`text-[11px] font-medium ${plan.policy.free_cancellation_days === null ? 'text-amber-700' : 'text-emerald-700'}`}>
                                                        {plan.policy.free_cancellation_days === null
                                                            ? (saysNonRefundable(plan.policy.name) ? plan.policy.name : `${plan.policy.name}: non-refundable`)
                                                            : `${plan.policy.name}: free cancellation until ${plan.policy.free_cancellation_days} day(s) before arrival`}
                                                    </div>
                                                )}
                                            </div>

                                            <div className="flex items-center justify-between sm:justify-end gap-4 shrink-0">
                                                <div className="text-left sm:text-right">
                                                    {plan.promo_applied && (
                                                        <div className="text-[10px] font-mono text-zinc-400 line-through tabular-nums">
                                                            {fmtMoney(plan.original_total_minor, property.currency_code)}
                                                        </div>
                                                    )}
                                                    <div className="text-sm font-semibold font-mono text-zinc-900 tabular-nums">
                                                        {fmtMoney(plan.total_minor, property.currency_code)}
                                                    </div>
                                                    {plan.promo_applied && (
                                                        <div className="text-[10px] font-mono text-emerald-700">
                                                            Promo −{fmtMoney(plan.promo_discount_minor, property.currency_code)} room price
                                                        </div>
                                                    )}
                                                    {plan.promo_refusal === 'rate_plan' && (
                                                        <div className="text-[10px] text-amber-700">Promo not valid for this rate</div>
                                                    )}
                                                    <div className="text-[10px] text-zinc-500 font-mono">
                                                        Total incl. taxes ({search.nights}n)
                                                    </div>
                                                    {(plan.policy ?? policy) && plan.bookable && plan.deposit_due_minor !== plan.total_minor && (
                                                        <div className="text-[10px] text-emerald-700 font-mono">
                                                            {plan.deposit_due_minor > 0
                                                                ? `Due now ${fmtMoney(plan.deposit_due_minor, property.currency_code)}`
                                                                : 'Pay at the property'}
                                                        </div>
                                                    )}
                                                </div>
                                                <button
                                                    type="button"
                                                    disabled={!plan.bookable}
                                                    onClick={() => openCheckout(rt, plan)}
                                                    className="px-4 py-2 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 disabled:bg-zinc-200 disabled:text-zinc-500 disabled:cursor-not-allowed"
                                                >
                                                    {plan.bookable ? 'Select & Book' : 'Unavailable'}
                                                </button>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        ))
                    )}
                </div>

                <StayRules rules={property.stay_rules} currency={property.currency_code} />
            </main>

            {gallery && (
                <Lightbox
                    roomType={gallery.roomType}
                    index={gallery.index}
                    onIndex={(index) => setGallery((g) => (g ? { ...g, index } : g))}
                    onClose={() => setGallery(null)}
                />
            )}

            {/* Checkout Modal */}
            <Modal
                open={!!selectedOffer}
                onClose={() => setSelectedOffer(null)}
                title={selectedOffer ? `Complete Reservation · ${selectedOffer.roomType.name}` : 'Complete Reservation'}
                subtitle={
                    selectedOffer
                        ? `${selectedOffer.plan.name} · ${search.check_in} to ${search.check_out} (${search.nights} night(s)) · Total ${fmtMoney(grandTotal, property.currency_code)}`
                        : ''
                }
            >
                <form onSubmit={submitCheckout} className="space-y-3 text-xs">
                    <FormErrors errors={form.errors} />
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">First Name *</label>
                            <input type="text" required value={form.data.first_name} onChange={(e) => form.setData('first_name', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">Last Name *</label>
                            <input type="text" required value={form.data.last_name} onChange={(e) => form.setData('last_name', e.target.value)} className={inputCls} />
                        </div>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">Email (for confirmation &amp; receipt) *</label>
                            <input type="email" required value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">WhatsApp / Phone</label>
                            <input type="text" placeholder="+62..." value={form.data.phone} onChange={(e) => form.setData('phone', e.target.value)} className={inputCls} />
                        </div>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">Nationality (ISO-2)</label>
                            <input type="text" maxLength={2} value={form.data.nationality_code} onChange={(e) => form.setData('nationality_code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                        </div>
                        <div className="sm:col-span-2">
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">Special Requests</label>
                            <input type="text" placeholder="Airport pickup, late check-in..." value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} className={inputCls} />
                        </div>
                    </div>
                    {addons.length > 0 && (
                        <fieldset className="space-y-1.5">
                            <legend className="text-[11px] font-medium text-zinc-500 mb-1">Add extras to your stay</legend>
                            {addons.map((addon) => (
                                <label key={addon.id} className={`flex items-start gap-2.5 rounded-md border px-3 py-2 cursor-pointer ${form.data.addons.includes(addon.id) ? 'border-zinc-900 bg-[#FAFAF8]' : 'border-[#E7E5E0] bg-white hover:bg-[#FAFAF8]'}`}>
                                    <input type="checkbox" className="mt-0.5" checked={form.data.addons.includes(addon.id)} onChange={() => toggleAddon(addon.id)} />
                                    <span className="flex-1 min-w-0">
                                        <span className="block font-medium text-zinc-900">{addon.name}</span>
                                        {addon.description && <span className="block text-[11px] text-zinc-500">{addon.description}</span>}
                                        <span className="block text-[11px] text-zinc-500">
                                            {fmtMoney(addon.unit_price_minor, property.currency_code)} {PRICING_LABELS[addon.pricing] ?? addon.pricing} · {addon.quantity} for this stay
                                        </span>
                                    </span>
                                    <span className="font-mono text-zinc-900 whitespace-nowrap">{fmtMoney(addon.total_minor, property.currency_code)}</span>
                                </label>
                            ))}
                            {addonsTotal > 0 && (
                                <div className="flex justify-between px-1 text-[11px] text-zinc-600">
                                    <span>Room {fmtMoney(selectedOffer?.plan.total_minor, property.currency_code)} + extras {fmtMoney(addonsTotal, property.currency_code)} (taxes included)</span>
                                    <span className="font-mono font-semibold text-zinc-900">{fmtMoney(grandTotal, property.currency_code)}</span>
                                </div>
                            )}
                        </fieldset>
                    )}
                    {form.data.promo_code && (
                        <div className="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-[11px] text-emerald-800">
                            Promo <span className="font-mono font-semibold">{form.data.promo_code}</span> applied to this booking.
                        </div>
                    )}
                    <PublicPolicySummary policy={selectedOffer?.plan.policy ?? policy} />
                    <StayRules rules={property.stay_rules} currency={property.currency_code} />
                    <div className="pt-2 flex justify-end gap-2">
                        <button type="button" onClick={() => setSelectedOffer(null)} className="px-3.5 py-2 rounded-md border border-[#DCD9D0] bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                            Cancel
                        </button>
                        <button type="submit" disabled={form.processing} className="px-4 py-2 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                            {form.processing
                                ? 'Securing Room...'
                                : selectedOffer && dueNow === 0
                                    ? 'Confirm Reservation'
                                    : `Confirm & Pay ${fmtMoney(dueNow, property.currency_code)}`}
                        </button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}
