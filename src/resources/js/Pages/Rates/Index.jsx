import React, { useState } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { useI18n } from '../../i18n';

const fmt = (amount, currency) => `${currency} ${Number(amount || 0).toLocaleString('id-ID')}`;

const MEAL_PLANS = ['RO', 'BB', 'HB', 'FB', 'AI'];

const inputCls =
    'w-full rounded-md border border-[#DCD9D0] bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const btnPrimary = 'px-3.5 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 disabled:opacity-50';
const btnGhost = 'px-2 py-1 rounded-md border border-[#DCD9D0] bg-white hover:bg-zinc-50 text-zinc-700 text-[11px] font-medium disabled:opacity-50';

function FieldError({ message }) {
    if (!message) return null;
    return <p className="mt-1 text-[11px] text-rose-700">{message}</p>;
}

function StatusBadge({ active, t }) {
    return (
        <span
            className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md border text-[11px] font-medium ${
                active ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-zinc-100 text-zinc-600 border-zinc-200'
            }`}
        >
            <span className={`w-1.5 h-1.5 rounded-full ${active ? 'bg-emerald-500' : 'bg-zinc-400'}`} />
            {active ? t('rates.active') : t('rates.inactive')}
        </span>
    );
}

function Field({ label, children, error }) {
    return (
        <label className="block space-y-1">
            <span className="text-[11px] font-medium text-zinc-500">{label}</span>
            {children}
            <FieldError message={error} />
        </label>
    );
}

function toggle(url, confirmText) {
    if (confirmText && !window.confirm(confirmText)) return;
    router.post(url, {}, { preserveScroll: true });
}

const MAX_PHOTOS = 10;

/** C8.3: one gallery photo with its caption, order buttons and delete. */
function PhotoCard({ roomType, photo, index, count, t }) {
    const form = useForm({ caption: photo.caption || '' });
    const base = `/rates/room-types/${roomType.id}/photos/${photo.id}`;
    const move = (direction) => router.post(`${base}/move`, { direction }, { preserveScroll: true });
    const remove = () => {
        if (!window.confirm(t('rates.photo_delete_confirm'))) return;
        router.post(`${base}/delete`, {}, { preserveScroll: true });
    };

    return (
        <li className="rounded-md border border-[#E7E5E0] bg-white overflow-hidden">
            <div className="relative aspect-[4/3] bg-zinc-100">
                <img src={photo.url} alt={photo.caption || roomType.name} loading="lazy" className="absolute inset-0 w-full h-full object-cover" />
                {index === 0 && (
                    <span className="absolute top-1.5 left-1.5 px-1.5 py-0.5 rounded bg-zinc-900/80 text-white text-[10px] font-medium">{t('rates.photo_cover')}</span>
                )}
            </div>
            <form
                onSubmit={(e) => { e.preventDefault(); form.post(base, { preserveScroll: true }); }}
                className="p-2 space-y-1.5"
            >
                <input type="text" maxLength={150} value={form.data.caption} placeholder={t('rates.photo_caption_ph')}
                    aria-label={t('rates.photo_caption')} onChange={(e) => form.setData('caption', e.target.value)} className={inputCls} />
                <FieldError message={form.errors.caption} />
                <div className="flex items-center gap-1">
                    <button type="button" disabled={index === 0} onClick={() => move('up')} className={btnGhost} title={t('rates.photo_move_up')} aria-label={t('rates.photo_move_up')}>←</button>
                    <button type="button" disabled={index === count - 1} onClick={() => move('down')} className={btnGhost} title={t('rates.photo_move_down')} aria-label={t('rates.photo_move_down')}>→</button>
                    {form.isDirty && <button type="submit" disabled={form.processing} className={btnGhost}>{t('rates.save')}</button>}
                    <button type="button" onClick={remove} className={`${btnGhost} ml-auto text-red-700`}>{t('rates.photo_delete')}</button>
                </div>
            </form>
        </li>
    );
}

/** C8.3: the room type's gallery, as guests will see it on the booking engine. */
function PhotoGallery({ roomType, t }) {
    const photos = roomType.photos || [];
    const form = useForm({ photo: null, caption: '' });
    const [inputKey, setInputKey] = useState(0);
    const full = photos.length >= MAX_PHOTOS;

    const submit = (e) => {
        e.preventDefault();
        form.post(`/rates/room-types/${roomType.id}/photos`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => { form.reset(); setInputKey((k) => k + 1); },
        });
    };

    return (
        <div className="space-y-3 text-xs">
            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-1">
                <div className="font-medium text-zinc-800">{t('rates.photos_title')} <span className="text-zinc-400">({photos.length}/{MAX_PHOTOS})</span></div>
                <div className="text-[11px] text-zinc-500">{t('rates.photos_hint')}</div>
            </div>
            {photos.length > 0 ? (
                <ul className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-2.5">
                    {photos.map((photo, index) => (
                        <PhotoCard key={photo.id} roomType={roomType} photo={photo} index={index} count={photos.length} t={t} />
                    ))}
                </ul>
            ) : (
                <div className="rounded-md border border-dashed border-[#DCD9D0] px-4 py-6 text-center text-zinc-400">{t('rates.photos_empty')}</div>
            )}
            {!full && (
                <form onSubmit={submit} className="flex flex-col sm:flex-row sm:items-end gap-2">
                    <Field label={t('rates.photo_file')} error={form.errors.photo}>
                        <input key={inputKey} type="file" required accept="image/jpeg,image/png"
                            onChange={(e) => form.setData('photo', e.target.files?.[0] ?? null)} className="block text-[11px]" />
                    </Field>
                    <div className="flex-1">
                        <Field label={t('rates.photo_caption')} error={form.errors.caption}>
                            <input type="text" maxLength={150} value={form.data.caption} placeholder={t('rates.photo_caption_ph')}
                                onChange={(e) => form.setData('caption', e.target.value)} className={inputCls} />
                        </Field>
                    </div>
                    <button type="submit" disabled={form.processing || !form.data.photo} className={btnPrimary}>
                        {form.processing ? t('rates.photo_uploading') : t('rates.photo_upload')}
                    </button>
                </form>
            )}
        </div>
    );
}

function RoomTypeRow({ roomType, t }) {
    const [editing, setEditing] = useState(false);
    const [showPhotos, setShowPhotos] = useState(false);
    const form = useForm({
        name: roomType.name,
        description: roomType.description || '',
        max_occupancy: roomType.max_occupancy,
        base_rate_minor: roomType.base_rate_minor,
    });
    const blocked = roomType.is_active && roomType.active_rooms_count > 0;

    const submit = (e) => {
        e.preventDefault();
        form.post(`/rates/room-types/${roomType.id}`, { preserveScroll: true, onSuccess: () => setEditing(false) });
    };

    return (
        <>
            <tr className={`hover:bg-[#FAFAF8] ${roomType.is_active ? '' : 'opacity-60'}`}>
                <td className="px-4 py-2.5 font-mono font-semibold text-zinc-900">{roomType.code}</td>
                <td className="px-4 py-2.5 text-zinc-800">
                    <div>{roomType.name}</div>
                    {roomType.description && <div className="mt-0.5 text-[11px] text-zinc-500 line-clamp-2">{roomType.description}</div>}
                </td>
                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-600">{roomType.max_occupancy}</td>
                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-900">{fmt(roomType.base_rate_minor, roomType.currency_code)}</td>
                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-800">
                    {roomType.active_rooms_count}
                    <span className="text-zinc-400">/{roomType.rooms_count}</span>
                </td>
                <td className="px-4 py-2.5"><StatusBadge active={roomType.is_active} t={t} /></td>
                <td className="px-4 py-2.5 text-right whitespace-nowrap space-x-1.5">
                    <button type="button" onClick={() => setShowPhotos((v) => !v)} className={btnGhost} aria-expanded={showPhotos}>
                        {t('rates.photos_button')} ({(roomType.photos || []).length})
                    </button>
                    <button type="button" onClick={() => setEditing((v) => !v)} className={btnGhost}>
                        {editing ? t('rates.cancel') : t('rates.edit')}
                    </button>
                    <button
                        type="button"
                        disabled={blocked}
                        title={blocked ? t('rates.type_has_active_rooms') : undefined}
                        onClick={() => toggle(`/rates/room-types/${roomType.id}/toggle`, roomType.is_active ? t('rates.deactivate_type_confirm') : null)}
                        className={btnGhost}
                    >
                        {roomType.is_active ? t('rates.deactivate') : t('rates.activate')}
                    </button>
                </td>
            </tr>
            {editing && (
                <tr className="bg-[#FAFAF8]">
                    <td colSpan="7" className="px-4 py-3">
                        <form onSubmit={submit} className="grid grid-cols-1 sm:grid-cols-4 gap-2.5 text-xs">
                            <Field label={t('rates.code')}>
                                <input type="text" value={roomType.code} disabled className={`${inputCls} font-mono bg-zinc-50 text-zinc-500`} title={t('rates.code_locked')} />
                            </Field>
                            <Field label={t('rates.name')} error={form.errors.name}>
                                <input type="text" required maxLength={100} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} className={inputCls} />
                            </Field>
                            <Field label={t('rates.max_occupancy')} error={form.errors.max_occupancy}>
                                <input type="number" required min={1} max={20} value={form.data.max_occupancy} onChange={(e) => form.setData('max_occupancy', e.target.value)} className={`${inputCls} font-mono`} />
                            </Field>
                            <Field label={t('rates.base_rate')} error={form.errors.base_rate_minor}>
                                <input type="number" required min={0} value={form.data.base_rate_minor} onChange={(e) => form.setData('base_rate_minor', e.target.value)} className={`${inputCls} font-mono`} />
                            </Field>
                            <div className="sm:col-span-3">
                                <Field label={t('rates.description')} error={form.errors.description}>
                                    <textarea rows={2} maxLength={1000} placeholder={t('rates.description_ph')} value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} className={inputCls} />
                                </Field>
                            </div>
                            <div className="flex items-end gap-2">
                                <button type="submit" disabled={form.processing} className={btnPrimary}>{t('rates.save')}</button>
                                <button type="button" onClick={() => { form.reset(); form.clearErrors(); setEditing(false); }} className={btnGhost}>{t('rates.cancel')}</button>
                            </div>
                        </form>
                    </td>
                </tr>
            )}
            {showPhotos && (
                <tr className="bg-[#FAFAF8]">
                    <td colSpan="7" className="px-4 py-3">
                        <PhotoGallery roomType={roomType} t={t} />
                    </td>
                </tr>
            )}
        </>
    );
}

/** Same rule as the server: percent adjusts by a share of the parent price, amount adds to it. */
function derivePreview(parentMinor, type, value) {
    const v = Number(value);
    if (!Number.isFinite(v)) return null;
    const price = type === 'percent' ? Math.round(parentMinor * (100 + v) / 100) : parentMinor + Math.round(v);
    return Math.max(0, price);
}

function derivationLabel(plan, t) {
    if (!plan.parent_rate_plan_id) return null;
    const v = Number(plan.derived_value);
    const sign = v > 0 ? '+' : v < 0 ? '−' : '±';
    const amount = plan.derived_type === 'percent' ? `${Math.abs(v)}%` : Math.abs(v).toLocaleString('id-ID');
    return t('rates.derived_label').replace(':parent', plan.parent_code || '?').replace(':adj', `${sign}${amount}`);
}

/** Initial pricing fields of a plan form; the server decides fixed vs derived from parent_rate_plan_id. */
function pricingData(plan) {
    return {
        pricing_mode: plan?.parent_rate_plan_id ? 'derived' : 'fixed',
        base_rate_minor: plan?.base_rate_minor ?? 1500000,
        parent_rate_plan_id: plan?.parent_rate_plan_id ?? '',
        derived_type: plan?.derived_type ?? 'percent',
        derived_value: plan?.derived_value ?? -10,
        inherit_restrictions: plan?.inherit_restrictions ?? true,
    };
}

function pricingPayload(data) {
    const { pricing_mode: mode, parent_rate_plan_id: parentId, derived_type: type, derived_value: value, inherit_restrictions: inherit, base_rate_minor: base, ...rest } = data;
    return mode === 'derived'
        ? { ...rest, parent_rate_plan_id: parentId, derived_type: type, derived_value: value, inherit_restrictions: inherit ? 1 : 0 }
        : { ...rest, base_rate_minor: base, parent_rate_plan_id: null };
}

function PricingFields({ form, parents, lockedFixedReason, currencyCode, t }) {
    const parent = parents.find((p) => String(p.id) === String(form.data.parent_rate_plan_id));
    const preview = parent ? derivePreview(parent.base_rate_minor, form.data.derived_type, form.data.derived_value) : null;
    const derived = form.data.pricing_mode === 'derived';

    return (
        <>
            <Field label={t('rates.pricing')} error={form.errors.parent_rate_plan_id}>
                <select
                    value={form.data.pricing_mode}
                    onChange={(e) => form.setData('pricing_mode', e.target.value)}
                    disabled={Boolean(lockedFixedReason)}
                    title={lockedFixedReason || undefined}
                    className={inputCls}
                >
                    <option value="fixed">{t('rates.pricing_fixed')}</option>
                    <option value="derived" disabled={parents.length === 0}>{t('rates.pricing_derived')}</option>
                </select>
            </Field>
            {!derived && (
                <Field label={t('rates.base_rate')} error={form.errors.base_rate_minor}>
                    <input type="number" required min={0} value={form.data.base_rate_minor} onChange={(e) => form.setData('base_rate_minor', e.target.value)} className={`${inputCls} font-mono`} />
                </Field>
            )}
            {derived && (
                <>
                    <Field label={t('rates.parent_plan')} error={form.errors.parent_rate_plan_id}>
                        <select required value={form.data.parent_rate_plan_id} onChange={(e) => form.setData('parent_rate_plan_id', e.target.value)} className={inputCls}>
                            <option value="">{t('rates.select_plan')}</option>
                            {parents.map((p) => <option key={p.id} value={p.id}>{p.code} · {fmt(p.base_rate_minor, currencyCode)}</option>)}
                        </select>
                    </Field>
                    <Field label={t('rates.adjustment')} error={form.errors.derived_value || form.errors.derived_type}>
                        <div className="flex gap-1.5">
                            <select value={form.data.derived_type} onChange={(e) => form.setData('derived_type', e.target.value)} className={`${inputCls} w-24`}>
                                <option value="percent">%</option>
                                <option value="amount">{currencyCode}</option>
                            </select>
                            <input type="number" required step={form.data.derived_type === 'percent' ? '0.01' : '1000'} value={form.data.derived_value}
                                onChange={(e) => form.setData('derived_value', e.target.value)} className={`${inputCls} font-mono`} />
                        </div>
                    </Field>
                    <label className="flex items-end gap-1.5 pb-1.5 text-[11px] text-zinc-700">
                        <input type="checkbox" checked={Boolean(form.data.inherit_restrictions)} onChange={(e) => form.setData('inherit_restrictions', e.target.checked)} />
                        {t('rates.inherit_restrictions')}
                    </label>
                    {preview !== null && (
                        <p className="sm:col-span-full text-[11px] text-zinc-500">
                            {t('rates.derived_preview').replace(':price', fmt(preview, currencyCode)).replace(':parent', parent.code)}
                        </p>
                    )}
                </>
            )}
        </>
    );
}

/** Which booking policy a plan sells with; the empty choice follows the property default. */
function PolicyField({ form, policies, t }) {
    const fallback = policies.find((p) => p.is_default);
    return (
        <Field label={t('rates.plan_policy')} error={form.errors.booking_policy_id}>
            <select value={form.data.booking_policy_id ?? ''} onChange={(e) => form.setData('booking_policy_id', e.target.value)} className={inputCls}>
                <option value="">{fallback ? t('rates.policy_default').replace(':name', fallback.name) : t('rates.policy_none')}</option>
                {policies.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
            </select>
        </Field>
    );
}

function policyLabel(plan, policies, t) {
    const own = policies.find((p) => p.id === plan.booking_policy_id);
    if (own) return own.name;
    const fallback = policies.find((p) => p.is_default);
    return fallback ? t('rates.policy_default').replace(':name', fallback.name) : null;
}

function RatePlanRow({ plan, parents, currencyCode, typeActive, policies, t }) {
    const [editing, setEditing] = useState(false);
    const form = useForm({
        name: plan.name,
        booking_policy_id: plan.booking_policy_id ?? '',
        meal_plan: plan.meal_plan,
        base_occupancy: plan.base_occupancy,
        extra_person_rate_minor: plan.extra_person_rate_minor,
        ...pricingData(plan),
    });
    const cannotActivate = !plan.is_active && !typeActive;
    const derivedLabel = derivationLabel(plan, t);

    const submit = (e) => {
        e.preventDefault();
        form.transform(pricingPayload);
        form.post(`/rates/plans/${plan.id}`, { preserveScroll: true, onSuccess: () => setEditing(false) });
    };

    return (
        <>
            <tr className={`hover:bg-[#FAFAF8] ${plan.is_active ? '' : 'opacity-60'}`}>
                <td className="px-4 py-2.5 font-mono font-semibold text-zinc-900">{plan.code}</td>
                <td className="px-4 py-2.5 text-zinc-800">
                    {plan.name}
                    {policyLabel(plan, policies, t) && <div className="text-[10px] text-zinc-500">{policyLabel(plan, policies, t)}</div>}
                </td>
                <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-600">{plan.room_type_code}</td>
                <td className="px-4 py-2.5">
                    <span className="px-2 py-0.5 rounded-md border border-[#E7E5E0] bg-[#FAFAF8] font-mono text-[10px] font-medium text-zinc-700">{plan.meal_plan}</span>
                </td>
                <td className="px-4 py-2.5 text-right font-mono font-medium tabular-nums text-zinc-900">
                    {fmt(plan.base_rate_minor, currencyCode)}
                    {derivedLabel && <div className="font-sans text-[10px] font-normal text-zinc-500">{derivedLabel}</div>}
                </td>
                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-600">
                    {plan.base_occupancy} · {fmt(plan.extra_person_rate_minor, currencyCode)}
                </td>
                <td className="px-4 py-2.5"><StatusBadge active={plan.is_active} t={t} /></td>
                <td className="px-4 py-2.5 text-right whitespace-nowrap space-x-1.5">
                    <button type="button" onClick={() => setEditing((v) => !v)} className={btnGhost}>
                        {editing ? t('rates.cancel') : t('rates.edit')}
                    </button>
                    <button
                        type="button"
                        disabled={cannotActivate}
                        title={cannotActivate ? t('rates.plan_type_inactive') : undefined}
                        onClick={() => toggle(`/rates/plans/${plan.id}/toggle`, plan.is_active ? t('rates.deactivate_plan_confirm') : null)}
                        className={btnGhost}
                    >
                        {plan.is_active ? t('rates.deactivate') : t('rates.activate')}
                    </button>
                </td>
            </tr>
            {editing && (
                <tr className="bg-[#FAFAF8]">
                    <td colSpan="8" className="px-4 py-3">
                        <form onSubmit={submit} className="grid grid-cols-1 sm:grid-cols-6 gap-2.5 text-xs">
                            <Field label={t('rates.code')}>
                                <input type="text" value={`${plan.code} · ${plan.room_type_code}`} disabled className={`${inputCls} font-mono bg-zinc-50 text-zinc-500`} title={t('rates.code_locked')} />
                            </Field>
                            <Field label={t('rates.plan_name')} error={form.errors.name}>
                                <input type="text" required maxLength={100} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} className={inputCls} />
                            </Field>
                            <Field label={t('rates.col_meal')} error={form.errors.meal_plan}>
                                <select value={form.data.meal_plan} onChange={(e) => form.setData('meal_plan', e.target.value)} className={inputCls}>
                                    {MEAL_PLANS.map((m) => <option key={m} value={m}>{t(`rates.meal_${m}`)}</option>)}
                                </select>
                            </Field>
                            <PolicyField form={form} policies={policies} t={t} />
                            <PricingFields
                                form={form}
                                parents={parents}
                                lockedFixedReason={plan.derived_children_count > 0 ? t('rates.has_children') : null}
                                currencyCode={currencyCode}
                                t={t}
                            />
                            <Field label={t('rates.base_occupancy')} error={form.errors.base_occupancy}>
                                <input type="number" required min={1} max={20} value={form.data.base_occupancy} onChange={(e) => form.setData('base_occupancy', e.target.value)} className={`${inputCls} font-mono`} />
                            </Field>
                            <Field label={t('rates.extra_person_rate')} error={form.errors.extra_person_rate_minor}>
                                <input type="number" required min={0} value={form.data.extra_person_rate_minor} onChange={(e) => form.setData('extra_person_rate_minor', e.target.value)} className={`${inputCls} font-mono`} />
                            </Field>
                            <div className="sm:col-span-6 flex items-center gap-2">
                                <button type="submit" disabled={form.processing} className={btnPrimary}>{t('rates.save')}</button>
                                <button type="button" onClick={() => { form.reset(); form.clearErrors(); setEditing(false); }} className={btnGhost}>{t('rates.cancel')}</button>
                                <span className="text-[11px] text-zinc-500">{t('rates.plan_edit_hint')}</span>
                            </div>
                        </form>
                    </td>
                </tr>
            )}
        </>
    );
}

export default function RatesIndex({ businessDate, currencyCode, roomTypes, rooms, ratePlans, restrictions, bookingPolicies = [] }) {
    const { t } = useI18n();
    const { errors = {} } = usePage().props;
    const [tab, setTab] = useState('inventory');

    const activeTypes = roomTypes.filter((rt) => rt.is_active);
    const typeActive = Object.fromEntries(roomTypes.map((rt) => [rt.id, rt.is_active]));

    const rtForm = useForm({ code: '', name: '', description: '', max_occupancy: 2, base_rate_minor: 1500000 });
    const roomForm = useForm({ room_type_id: activeTypes[0]?.id || '', room_number: '', floor: '1' });
    const rpForm = useForm({
        room_type_id: activeTypes[0]?.id || '',
        code: '',
        name: '',
        meal_plan: 'BB',
        booking_policy_id: '',
        base_occupancy: 2,
        extra_person_rate_minor: 350000,
        ...pricingData(null),
    });
    // A plan can only derive from a fixed-price plan of the same room type.
    const parentsFor = (roomTypeId, selfId = null) =>
        ratePlans.filter((p) => String(p.room_type_id) === String(roomTypeId) && !p.parent_rate_plan_id && p.id !== selfId);
    const resForm = useForm({
        rate_plan_id: ratePlans[0]?.id || '',
        start_date: businessDate,
        end_date: businessDate,
        rate_override_minor: '',
        min_los: '',
        max_los: '',
        closed_to_arrival: false,
        closed_to_departure: false,
        stop_sell: false,
    });

    const actionError = errors.room_type || errors.rate_plan;

    return (
        <AppLayout title={t('rates.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap gap-1.5 border-b border-[#E7E5E0] pb-3">
                    {[
                        ['inventory', t('rates.tab_inventory'), rooms.length],
                        ['plans', t('rates.tab_plans'), ratePlans.length],
                        ['restrictions', t('rates.tab_restrictions'), restrictions.length],
                    ].map(([key, label, count]) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => setTab(key)}
                            className={`px-3.5 py-1.5 rounded-md text-xs font-medium transition-colors ${
                                tab === key ? 'bg-zinc-900 text-white' : 'bg-white border border-[#E7E5E0] text-zinc-600 hover:bg-zinc-50'
                            }`}
                        >
                            {label} <span className="ml-1 font-mono text-[11px] opacity-75 tabular-nums">({count})</span>
                        </button>
                    ))}
                    <Link href="/rates/calendar" className="ml-auto px-3.5 py-1.5 rounded-md border border-zinc-900 bg-white text-xs font-medium text-zinc-900 hover:bg-zinc-50">
                        {t('rate_calendar.open')}
                    </Link>
                </div>

                {actionError && (
                    <div role="alert" className="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800">{actionError}</div>
                )}

                {/* TAB 1: Room Types & Physical Rooms */}
                {tab === 'inventory' && (
                    <div className="space-y-5">
                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start">
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    rtForm.post('/rates/room-types', { preserveScroll: true, onSuccess: () => rtForm.reset('code', 'name', 'description') });
                                }}
                                className="bg-white rounded-lg border border-[#E7E5E0] p-4 space-y-3 text-xs"
                            >
                                <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('rates.add_room_type')}</h2>
                                <div className="grid grid-cols-2 gap-2.5">
                                    <div>
                                        <input type="text" required maxLength={20} placeholder={t('rates.code_ph')} value={rtForm.data.code} onChange={(e) => rtForm.setData('code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                                        <FieldError message={rtForm.errors.code} />
                                    </div>
                                    <div>
                                        <input type="text" required maxLength={100} placeholder={t('rates.name_ph')} value={rtForm.data.name} onChange={(e) => rtForm.setData('name', e.target.value)} className={inputCls} />
                                        <FieldError message={rtForm.errors.name} />
                                    </div>
                                    <Field label={t('rates.max_occupancy')} error={rtForm.errors.max_occupancy}>
                                        <input type="number" required min={1} max={20} value={rtForm.data.max_occupancy} onChange={(e) => rtForm.setData('max_occupancy', e.target.value)} className={`${inputCls} font-mono`} />
                                    </Field>
                                    <Field label={t('rates.base_rate')} error={rtForm.errors.base_rate_minor}>
                                        <input type="number" required min={0} value={rtForm.data.base_rate_minor} onChange={(e) => rtForm.setData('base_rate_minor', e.target.value)} className={`${inputCls} font-mono`} />
                                    </Field>
                                    <div className="col-span-2">
                                        <textarea rows={2} maxLength={1000} placeholder={t('rates.description_ph')} value={rtForm.data.description} onChange={(e) => rtForm.setData('description', e.target.value)} className={inputCls} />
                                        <FieldError message={rtForm.errors.description} />
                                    </div>
                                </div>
                                <button type="submit" disabled={rtForm.processing} className={btnPrimary}>{t('rates.create_room_type')}</button>
                            </form>

                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    roomForm.post('/rates/rooms', { preserveScroll: true, onSuccess: () => roomForm.reset('room_number') });
                                }}
                                className="bg-white rounded-lg border border-[#E7E5E0] p-4 space-y-3 text-xs"
                            >
                                <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('rates.add_room')}</h2>
                                <div className="grid grid-cols-3 gap-2.5">
                                    <div>
                                        <select required value={roomForm.data.room_type_id} onChange={(e) => roomForm.setData('room_type_id', e.target.value)} className={inputCls}>
                                            <option value="">{t('rates.select_type')}</option>
                                            {activeTypes.map((rt) => (
                                                <option key={rt.id} value={rt.id}>{rt.code} - {rt.name}</option>
                                            ))}
                                        </select>
                                        <FieldError message={roomForm.errors.room_type_id} />
                                    </div>
                                    <div>
                                        <input type="text" required maxLength={20} placeholder={t('rates.room_number_ph')} value={roomForm.data.room_number} onChange={(e) => roomForm.setData('room_number', e.target.value)} className={`${inputCls} font-mono`} />
                                        <FieldError message={roomForm.errors.room_number} />
                                    </div>
                                    <input type="text" maxLength={20} placeholder={t('rates.floor_ph')} value={roomForm.data.floor} onChange={(e) => roomForm.setData('floor', e.target.value)} className={inputCls} />
                                </div>
                                <button type="submit" disabled={roomForm.processing} className={btnPrimary}>{t('rates.add_room_submit')}</button>
                            </form>
                        </div>

                        <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-x-auto">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                    <tr>
                                        <th className="px-4 py-2.5">{t('rates.code')}</th>
                                        <th className="px-4 py-2.5">{t('rates.name')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('rates.col_pax')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('rates.base_rate')}</th>
                                        <th className="px-4 py-2.5 text-right" title={t('rates.col_units_hint')}>{t('rates.col_units')}</th>
                                        <th className="px-4 py-2.5">{t('rates.col_status')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('rates.col_action')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#F1EFEA]">
                                    {roomTypes.length === 0 ? (
                                        <tr><td colSpan="7" className="px-4 py-8 text-center text-zinc-400">{t('rates.no_room_types')}</td></tr>
                                    ) : (
                                        roomTypes.map((rt) => <RoomTypeRow key={rt.id} roomType={rt} t={t} />)
                                    )}
                                </tbody>
                            </table>
                        </div>

                        <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-x-auto">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                    <tr>
                                        <th className="px-4 py-2.5">{t('rates.col_room')}</th>
                                        <th className="px-4 py-2.5">{t('rates.col_type')}</th>
                                        <th className="px-4 py-2.5">{t('rates.col_floor')}</th>
                                        <th className="px-4 py-2.5">{t('rates.col_status')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('rates.col_action')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#F1EFEA]">
                                    {rooms.map((r) => {
                                        const typeOff = !typeActive[r.room_type_id];
                                        return (
                                            <tr key={r.id} className="hover:bg-[#FAFAF8]">
                                                <td className="px-4 py-2.5 font-mono font-semibold text-zinc-900">{r.room_number}</td>
                                                <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-600">{r.room_type_code}</td>
                                                <td className="px-4 py-2.5 text-zinc-600">{r.floor || '-'}</td>
                                                <td className="px-4 py-2.5"><StatusBadge active={r.is_active} t={t} /></td>
                                                <td className="px-4 py-2.5 text-right">
                                                    <button
                                                        type="button"
                                                        disabled={!r.is_active && typeOff}
                                                        title={!r.is_active && typeOff ? t('rates.room_type_inactive') : undefined}
                                                        onClick={() => toggle(`/rates/rooms/${r.id}/toggle`, null)}
                                                        className={btnGhost}
                                                    >
                                                        {r.is_active ? t('rates.deactivate') : t('rates.activate')}
                                                    </button>
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {/* TAB 2: Rate Plans */}
                {tab === 'plans' && (
                    <div className="space-y-4">
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                rpForm.transform(pricingPayload);
                                rpForm.post('/rates/plans', { preserveScroll: true, onSuccess: () => rpForm.reset('code', 'name') });
                            }}
                            className="bg-white rounded-lg border border-[#E7E5E0] p-4 space-y-3 text-xs"
                        >
                            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('rates.create_plan')}</h2>
                            <div className="grid grid-cols-1 sm:grid-cols-4 gap-2.5">
                                <Field label={t('rates.col_type')} error={rpForm.errors.room_type_id}>
                                    <select required value={rpForm.data.room_type_id} onChange={(e) => rpForm.setData({
                                        ...rpForm.data,
                                        room_type_id: e.target.value,
                                        parent_rate_plan_id: '',
                                        pricing_mode: parentsFor(e.target.value).length > 0 ? rpForm.data.pricing_mode : 'fixed',
                                    })} className={inputCls}>
                                        <option value="">{t('rates.select_type')}</option>
                                        {activeTypes.map((rt) => (
                                            <option key={rt.id} value={rt.id}>{rt.code} - {rt.name}</option>
                                        ))}
                                    </select>
                                </Field>
                                <Field label={t('rates.code')} error={rpForm.errors.code}>
                                    <input type="text" required maxLength={30} placeholder={t('rates.plan_code_ph')} value={rpForm.data.code} onChange={(e) => rpForm.setData('code', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                                </Field>
                                <Field label={t('rates.plan_name')} error={rpForm.errors.name}>
                                    <input type="text" required maxLength={100} value={rpForm.data.name} onChange={(e) => rpForm.setData('name', e.target.value)} className={inputCls} />
                                </Field>
                                <Field label={t('rates.col_meal')} error={rpForm.errors.meal_plan}>
                                    <select value={rpForm.data.meal_plan} onChange={(e) => rpForm.setData('meal_plan', e.target.value)} className={inputCls}>
                                        {MEAL_PLANS.map((m) => <option key={m} value={m}>{t(`rates.meal_${m}`)}</option>)}
                                    </select>
                                </Field>
                                <PolicyField form={rpForm} policies={bookingPolicies} t={t} />
                                <PricingFields form={rpForm} parents={parentsFor(rpForm.data.room_type_id)} lockedFixedReason={null} currencyCode={currencyCode} t={t} />
                                <Field label={t('rates.base_occupancy')} error={rpForm.errors.base_occupancy}>
                                    <input type="number" required min={1} max={20} value={rpForm.data.base_occupancy} onChange={(e) => rpForm.setData('base_occupancy', e.target.value)} className={`${inputCls} font-mono`} />
                                </Field>
                                <Field label={t('rates.extra_person_rate')} error={rpForm.errors.extra_person_rate_minor}>
                                    <input type="number" required min={0} value={rpForm.data.extra_person_rate_minor} onChange={(e) => rpForm.setData('extra_person_rate_minor', e.target.value)} className={`${inputCls} font-mono`} />
                                </Field>
                                <div className="flex items-end">
                                    <button type="submit" disabled={rpForm.processing} className={btnPrimary}>{t('rates.save_plan')}</button>
                                </div>
                            </div>
                        </form>

                        <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-x-auto">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                    <tr>
                                        <th className="px-4 py-2.5">{t('rates.code')}</th>
                                        <th className="px-4 py-2.5">{t('rates.plan_name')}</th>
                                        <th className="px-4 py-2.5">{t('rates.col_type')}</th>
                                        <th className="px-4 py-2.5">{t('rates.col_meal')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('rates.base_rate')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('rates.col_extra_pax')}</th>
                                        <th className="px-4 py-2.5">{t('rates.col_status')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('rates.col_action')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#F1EFEA]">
                                    {ratePlans.length === 0 ? (
                                        <tr><td colSpan="8" className="px-4 py-8 text-center text-zinc-400">{t('rates.no_plans')}</td></tr>
                                    ) : (
                                        ratePlans.map((rp) => (
                                            <RatePlanRow key={rp.id} plan={rp} parents={parentsFor(rp.room_type_id, rp.id)} currencyCode={currencyCode} typeActive={!!typeActive[rp.room_type_id]} policies={bookingPolicies} t={t} />
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}

                {/* TAB 3: Seasonal Overrides & Restrictions */}
                {tab === 'restrictions' && (
                    <div className="space-y-4">
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                resForm.post('/rates/restrictions', { preserveScroll: true });
                            }}
                            className="bg-white rounded-lg border border-[#E7E5E0] p-4 space-y-3 text-xs"
                        >
                            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('rates.restrictions_title')}</h2>
                            <div className="grid grid-cols-1 sm:grid-cols-6 gap-2.5">
                                <select required value={resForm.data.rate_plan_id} onChange={(e) => resForm.setData('rate_plan_id', e.target.value)} className={`${inputCls} sm:col-span-2`}>
                                    <option value="">{t('rates.select_plan')}</option>
                                    {ratePlans.map((rp) => (
                                        <option key={rp.id} value={rp.id}>
                                            {rp.code} - {rp.name}{rp.is_active ? '' : ` (${t('rates.inactive')})`}
                                        </option>
                                    ))}
                                </select>
                                <input type="date" required value={resForm.data.start_date} onChange={(e) => resForm.setData('start_date', e.target.value)} className={`${inputCls} font-mono`} />
                                <input type="date" required value={resForm.data.end_date} onChange={(e) => resForm.setData('end_date', e.target.value)} className={`${inputCls} font-mono`} />
                                <input type="number" placeholder={t('rates.rate_override')} value={resForm.data.rate_override_minor} onChange={(e) => resForm.setData('rate_override_minor', e.target.value)} className={`${inputCls} font-mono`} />
                                <div className="grid grid-cols-2 gap-1.5">
                                    <input type="number" min={1} placeholder={t('rates.min_los')} value={resForm.data.min_los} onChange={(e) => resForm.setData('min_los', e.target.value)} className={`${inputCls} font-mono`} />
                                    <input type="number" min={1} placeholder={t('rates.max_los')} value={resForm.data.max_los} onChange={(e) => resForm.setData('max_los', e.target.value)} className={`${inputCls} font-mono`} />
                                </div>
                            </div>
                            {Object.values(resForm.errors).length > 0 && <FieldError message={Object.values(resForm.errors)[0]} />}
                            <div className="flex flex-wrap items-center gap-5 pt-1">
                                <label className="flex items-center gap-1.5 text-zinc-700">
                                    <input type="checkbox" checked={resForm.data.closed_to_arrival} onChange={(e) => resForm.setData('closed_to_arrival', e.target.checked)} />
                                    {t('rates.cta')}
                                </label>
                                <label className="flex items-center gap-1.5 text-zinc-700">
                                    <input type="checkbox" checked={resForm.data.closed_to_departure} onChange={(e) => resForm.setData('closed_to_departure', e.target.checked)} />
                                    {t('rates.ctd')}
                                </label>
                                <label className="flex items-center gap-1.5 text-rose-700 font-medium">
                                    <input type="checkbox" checked={resForm.data.stop_sell} onChange={(e) => resForm.setData('stop_sell', e.target.checked)} />
                                    {t('rates.stop_sell')}
                                </label>
                                <button type="submit" disabled={resForm.processing} className={`ml-auto ${btnPrimary}`}>{t('rates.apply')}</button>
                            </div>
                        </form>

                        <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-x-auto">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-[#FAFAF8] border-b border-[#ECEAE4] text-[11px] font-medium text-zinc-500">
                                    <tr>
                                        <th className="px-4 py-2.5">{t('rates.col_date')}</th>
                                        <th className="px-4 py-2.5">{t('rates.col_rate_plan')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('rates.rate_override')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('rates.col_los')}</th>
                                        <th className="px-4 py-2.5">{t('rates.col_flags')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#F1EFEA]">
                                    {restrictions.length === 0 ? (
                                        <tr><td colSpan="5" className="px-4 py-8 text-center text-zinc-400">{t('rates.no_restrictions')}</td></tr>
                                    ) : (
                                        restrictions.map((r) => (
                                            <tr key={r.id} className="hover:bg-[#FAFAF8]">
                                                <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-700 tabular-nums">{r.stay_date}</td>
                                                <td className="px-4 py-2.5 font-mono font-medium text-zinc-900">{r.rate_plan_code}</td>
                                                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-900">
                                                    {r.rate_override_minor !== null ? fmt(r.rate_override_minor, currencyCode) : '-'}
                                                </td>
                                                <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-600">{r.min_los || '-'} / {r.max_los || '-'}</td>
                                                <td className="px-4 py-2.5 space-x-1.5">
                                                    {r.closed_to_arrival && <span className="px-1.5 py-0.5 rounded-md border border-amber-200 bg-amber-50 text-amber-800 font-mono text-[10px] font-medium">CTA</span>}
                                                    {r.closed_to_departure && <span className="px-1.5 py-0.5 rounded-md border border-amber-200 bg-amber-50 text-amber-800 font-mono text-[10px] font-medium">CTD</span>}
                                                    {r.stop_sell && <span className="px-1.5 py-0.5 rounded-md border border-rose-200 bg-rose-50 text-rose-700 font-mono text-[10px] font-medium">STOP SELL</span>}
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
