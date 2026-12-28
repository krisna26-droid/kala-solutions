import React, { useEffect, useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import ReservationStatus from '../../Components/ReservationStatus';
import { GuestAlert, GuestBadges } from '../../Components/GuestFlags';
import { formatMoney, useI18n } from '../../i18n';

const card = 'bg-white rounded-lg border border-line p-5';
const cardTitle = 'text-xs font-semibold uppercase tracking-wider text-zinc-800 mb-3';
const inputCls = 'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
const labelCls = 'block text-[12px] font-medium text-zinc-500 mb-1';

function Field({ name, children }) {
    return (
        <div>
            <div className="text-[12px] text-zinc-500">{name}</div>
            <div className="text-xs text-zinc-900 break-words">{children || '-'}</div>
        </div>
    );
}

function EditForm({ guest, onDone, t }) {
    const form = useForm({
        first_name: guest.first_name || '',
        last_name: guest.last_name || '',
        email: guest.email || '',
        phone: guest.phone || '',
        nationality_code: guest.nationality_code || '',
        doc_type: guest.doc_type || '',
        issuing_country: guest.issuing_country || '',
        id_number: '',
    });
    const errors = form.errors;

    const submit = (e) => {
        e.preventDefault();
        form.post(`/guests/${guest.id}`, { preserveScroll: true, onSuccess: () => onDone() });
    };

    const text = (name, props = {}) => (
        <div>
            <label htmlFor={`guest-${name}`} className={labelCls}>{t(`guests.field_${name}`)}</label>
            <input id={`guest-${name}`} value={form.data[name]} onChange={(e) => form.setData(name, props.upper ? e.target.value.toUpperCase() : e.target.value)}
                className={`${inputCls} ${props.mono ? 'font-mono' : ''}`} {...props.attrs} />
            {errors[name] && <p className="mt-1 text-[12px] text-rose-600" role="alert">{errors[name]}</p>}
        </div>
    );

    return (
        <form onSubmit={submit} className="space-y-3 text-xs">
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                {text('first_name', { attrs: { required: true, maxLength: 100 } })}
                {text('last_name', { attrs: { required: true, maxLength: 100 } })}
                {text('email', { attrs: { type: 'email', maxLength: 160 } })}
                {text('phone', { mono: true, attrs: { maxLength: 40 } })}
                {text('nationality_code', { mono: true, upper: true, attrs: { maxLength: 2, placeholder: 'ID' } })}
                <div>
                    <label htmlFor="guest-doc_type" className={labelCls}>{t('guests.field_doc_type')}</label>
                    <select id="guest-doc_type" value={form.data.doc_type} onChange={(e) => form.setData('doc_type', e.target.value)} className={inputCls}>
                        <option value="">-</option>
                        {['PASSPORT', 'KTP', 'KITAS'].map((type) => <option key={type} value={type}>{type}</option>)}
                    </select>
                    {errors.doc_type && <p className="mt-1 text-[12px] text-rose-600" role="alert">{errors.doc_type}</p>}
                </div>
                {text('issuing_country', { mono: true, upper: true, attrs: { maxLength: 2, placeholder: 'AU' } })}
                <div>
                    {text('id_number', { mono: true, attrs: { maxLength: 80, autoComplete: 'off', placeholder: guest.has_id_number ? t('guests.id_number_keep') : '' } })}
                    <p className="mt-1 text-[12px] text-zinc-500">{t('guests.id_number_hint')}</p>
                </div>
            </div>
            {errors.guest && <p className="text-[12px] text-rose-600" role="alert">{errors.guest}</p>}
            <div className="flex justify-end gap-2 pt-1">
                <button type="button" onClick={onDone} className="px-3.5 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                    {t('common.cancel')}
                </button>
                <button type="submit" disabled={form.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                    {t('guests.save')}
                </button>
            </div>
        </form>
    );
}

function Stat({ name, children }) {
    return (
        <div className="rounded-md border border-line-soft bg-surface-muted px-3 py-2">
            <div className="text-[12px] text-zinc-500">{name}</div>
            <div className="mt-0.5 text-sm font-semibold text-zinc-900 tabular-nums">{children}</div>
        </div>
    );
}

/** C5.2: VIP and preferences for anyone who looks after guests; the blacklist for owners and managers. */
function FlagsForm({ guest, canBlacklist, t }) {
    const form = useForm({
        is_vip: Boolean(guest.is_vip),
        preferences: guest.preferences || '',
        is_blacklisted: Boolean(guest.is_blacklisted),
        blacklist_reason: guest.blacklist_reason || '',
    });
    const errors = form.errors;
    const dirty = form.isDirty;

    const submit = (e) => {
        e.preventDefault();
        if (canBlacklist && form.data.is_blacklisted !== Boolean(guest.is_blacklisted)
            && !window.confirm(form.data.is_blacklisted ? t('guests.blacklist_confirm') : t('guests.unblacklist_confirm'))) return;
        form.post(`/guests/${guest.id}/flags`, { preserveScroll: true, onSuccess: () => form.setDefaults() });
    };

    return (
        <form onSubmit={submit} className="space-y-3 text-xs">
            <label className="flex items-center gap-2 text-zinc-800">
                <input type="checkbox" checked={form.data.is_vip} onChange={(e) => form.setData('is_vip', e.target.checked)} />
                {t('guests.vip_label')}
            </label>
            <div>
                <label htmlFor="guest-preferences" className={labelCls}>{t('guests.preferences')}</label>
                <textarea id="guest-preferences" rows={3} maxLength={1000} value={form.data.preferences}
                    onChange={(e) => form.setData('preferences', e.target.value)} placeholder={t('guests.preferences_ph')} className={inputCls} />
                {errors.preferences && <p className="mt-1 text-[12px] text-rose-600" role="alert">{errors.preferences}</p>}
            </div>
            <div className="rounded-md border border-line-soft p-3 space-y-2">
                <label className={`flex items-center gap-2 ${canBlacklist ? 'text-zinc-800' : 'text-zinc-400'}`}>
                    <input type="checkbox" disabled={!canBlacklist} checked={form.data.is_blacklisted}
                        onChange={(e) => form.setData('is_blacklisted', e.target.checked)} />
                    {t('guests.blacklist_label')}
                </label>
                {form.data.is_blacklisted && (
                    <div>
                        <input value={form.data.blacklist_reason} disabled={!canBlacklist} maxLength={255} required minLength={3}
                            onChange={(e) => form.setData('blacklist_reason', e.target.value)}
                            placeholder={t('guests.blacklist_reason')} aria-label={t('guests.blacklist_reason')} className={inputCls} />
                        {errors.blacklist_reason && <p className="mt-1 text-[12px] text-rose-600" role="alert">{errors.blacklist_reason}</p>}
                    </div>
                )}
                <p className="text-[12px] text-zinc-500">{canBlacklist ? t('guests.blacklist_hint') : t('guests.blacklist_managers_only')}</p>
            </div>
            {errors.guest && <p className="text-[12px] text-rose-600" role="alert">{errors.guest}</p>}
            <div className="flex justify-end">
                <button type="submit" disabled={form.processing || !dirty}
                    className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                    {t('guests.save_notes')}
                </button>
            </div>
        </form>
    );
}

/**
 * C5.3b: folds a duplicate profile into this one. Likely duplicates (same email, phone or full name)
 * are suggested; any other profile can be found by search. Cannot be undone, so it asks first.
 */
function MergePanel({ guest, duplicates, t }) {
    const [q, setQ] = useState('');
    const [found, setFound] = useState([]);
    const [merging, setMerging] = useState(null);
    const [error, setError] = useState(null);

    useEffect(() => {
        const term = q.trim();
        if (term.length < 2) {
            setFound([]);
            return undefined;
        }
        const controller = new AbortController();
        const timer = setTimeout(() => {
            fetch(`/reservations/guest-lookup?q=${encodeURIComponent(term)}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: controller.signal,
            })
                .then((r) => (r.ok ? r.json() : { guests: [] }))
                .then((body) => setFound((body.guests || []).filter((g) => g.id !== guest.id)))
                .catch(() => {});
        }, 250);
        return () => { clearTimeout(timer); controller.abort(); };
    }, [q, guest.id]);

    const merge = (other) => {
        const message = t('guests.merge_confirm').replace(':duplicate', other.full_name).replace(':keep', `${guest.first_name} ${guest.last_name}`);
        if (!window.confirm(message)) return;
        setMerging(other.id);
        setError(null);
        router.post(`/guests/${guest.id}/merge`, { duplicate_id: other.id }, {
            preserveScroll: true,
            onError: (errors) => setError(errors.duplicate_id || Object.values(errors)[0]),
            onFinish: () => setMerging(null),
        });
    };

    const row = (other) => (
        <li key={other.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
            <div>
                <div className="flex flex-wrap items-center gap-1.5 text-xs font-medium text-zinc-900">
                    <Link href={`/guests/${other.id}`} className="underline decoration-zinc-300 hover:decoration-zinc-900">{other.full_name}</Link>
                    <GuestBadges guest={other} t={t} />
                </div>
                <div className="text-[12px] text-zinc-500">
                    {[other.email, other.phone].filter(Boolean).join(' · ') || '-'}
                    {other.stays !== undefined && ` · ${t('guests.merge_stays').replace(':count', other.stays)}`}
                    {other.has_id_number && ` · ${t('guests.id_on_file')}`}
                    {other.created_at && ` · ${t('guests.since')} ${other.created_at}`}
                </div>
            </div>
            <button type="button" disabled={merging !== null} onClick={() => merge(other)}
                className="px-2.5 py-1 rounded-md border border-line-strong bg-white text-[12px] font-medium text-zinc-800 hover:bg-zinc-50 disabled:opacity-50">
                {merging === other.id ? t('guests.merging') : t('guests.merge_into_this')}
            </button>
        </li>
    );

    return (
        <section className={card}>
            <h2 className={cardTitle}>{t('guests.merge_title')}</h2>
            <p className="-mt-1 mb-3 text-[12px] text-zinc-500">{t('guests.merge_hint')}</p>
            {duplicates.length > 0 ? (
                <>
                    <div className="text-[12px] font-medium text-zinc-700">{t('guests.likely_duplicates')}</div>
                    <ul className="divide-y divide-line-soft">{duplicates.map(row)}</ul>
                </>
            ) : (
                <p className="text-[12px] text-zinc-400">{t('guests.no_likely_duplicates')}</p>
            )}
            <div className="mt-3">
                <label htmlFor="merge-search" className={labelCls}>{t('guests.merge_search')}</label>
                <input id="merge-search" type="search" value={q} onChange={(e) => setQ(e.target.value)} autoComplete="off"
                    placeholder={t('new_booking.find_guest_ph')} className={inputCls} />
                {found.length > 0 && <ul className="divide-y divide-line-soft">{found.map(row)}</ul>}
            </div>
            {error && <p className="mt-2 text-[12px] text-rose-600" role="alert">{error}</p>}
        </section>
    );
}

export default function GuestShow({ guest, summary = null, stays = [], documents = [], can_edit: canEdit = false, can_blacklist: canBlacklist = false, can_merge: canMerge = false, duplicates = [] }) {
    const { t } = useI18n();
    const [editing, setEditing] = useState(false);
    const name = `${guest.first_name || ''} ${guest.last_name || ''}`.trim();

    return (
        <AppLayout title={name || t('guests.profile')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-3">
                    <div>
                        <Link href="/guests" className="text-[12px] text-zinc-500 hover:text-zinc-800">← {t('guests.back_to_directory')}</Link>
                        <h1 className="mt-1 flex flex-wrap items-center gap-2 text-base font-semibold text-zinc-900">{name}<GuestBadges guest={guest} t={t} /></h1>
                        {guest.is_anonymized && (
                            <span className="inline-block mt-1 px-1.5 py-0.5 rounded bg-zinc-200 text-zinc-700 font-mono text-[11px] font-medium">
                                {t('guests.anonymized')}
                            </span>
                        )}
                    </div>
                    {canEdit && !editing && (
                        <button type="button" onClick={() => setEditing(true)}
                            className="px-3.5 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800">
                            {t('guests.edit')}
                        </button>
                    )}
                </div>

                {guest.is_blacklisted && <GuestAlert guest={{ is_blacklisted: true, blacklist_reason: guest.blacklist_reason }} t={t} />}

                {summary && (
                    <section className={card}>
                        <h2 className={cardTitle}>{t('guests.summary')}</h2>
                        <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
                            <Stat name={t('guests.completed_stays')}>{summary.completed_stays}</Stat>
                            <Stat name={t('guests.nights')}>{summary.nights}</Stat>
                            <Stat name={t('guests.last_departure')}><span className="font-mono text-xs">{summary.last_departure || '-'}</span></Stat>
                            <Stat name={t('guests.spend')}>
                                {summary.spend.length === 0 ? '-' : summary.spend.map((row) => (
                                    <div key={row.currency_code}>
                                        {formatMoney(row.charges_minor, row.currency_code)}
                                        <div className="text-[12px] font-normal text-zinc-500">{t('guests.paid')} {formatMoney(row.paid_minor, row.currency_code)}</div>
                                    </div>
                                ))}
                            </Stat>
                        </div>
                        <p className="mt-2 text-[12px] text-zinc-500">{t('guests.summary_hint')}</p>
                    </section>
                )}

                <div className="grid grid-cols-1 lg:grid-cols-3 gap-5">
                    <section className={`${card} lg:col-span-2`}>
                        <h2 className={cardTitle}>{t('guests.details')}</h2>
                        {editing ? (
                            <EditForm guest={guest} onDone={() => setEditing(false)} t={t} />
                        ) : (
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <Field name={t('guests.field_email')}>{guest.email}</Field>
                                <Field name={t('guests.field_phone')}><span className="font-mono">{guest.phone}</span></Field>
                                <Field name={t('guests.field_nationality_code')}><span className="font-mono">{guest.nationality_code}</span></Field>
                                <Field name={t('guests.field_doc_type')}>
                                    {guest.doc_type && (
                                        <span className="font-mono">{guest.doc_type}{guest.issuing_country ? ` · ${guest.issuing_country}` : ''}</span>
                                    )}
                                </Field>
                                <Field name={t('guests.field_id_number')}>
                                    {guest.has_id_number ? t('guests.id_on_file') : t('guests.id_not_on_file')}
                                </Field>
                                <Field name={t('guests.since')}><span className="font-mono">{guest.created_at}</span></Field>
                            </div>
                        )}
                    </section>

                    <div className="space-y-5">
                    <section className={card}>
                        <h2 className={cardTitle}>{t('guests.notes')}</h2>
                        {canEdit ? (
                            <FlagsForm guest={guest} canBlacklist={canBlacklist} t={t} />
                        ) : (
                            <p className="text-xs text-zinc-500">{t('guests.anonymized_hint')}</p>
                        )}
                    </section>
                    <section className={card}>
                        <h2 className={cardTitle}>{t('guests.documents')}</h2>
                        {documents.length === 0 ? (
                            <p className="text-xs text-zinc-400">{t('guests.no_documents')}</p>
                        ) : (
                            <ul className="space-y-1.5 text-[12px]">
                                {documents.map((doc) => (
                                    <li key={doc.id} className="flex items-center gap-2">
                                        <span className="font-mono font-medium text-zinc-700">{doc.document_type}</span>
                                        {doc.is_purged ? (
                                            <span className="px-1.5 py-0.5 rounded bg-rose-50 text-rose-700 text-[11px]">{t('guests.purged')}</span>
                                        ) : (
                                            <>
                                                <span className="font-mono text-zinc-400">{t('guests.expires')} {doc.expires_at}</span>
                                                <a href={`/guest-documents/${doc.id}/download`} target="_blank" rel="noreferrer" className="text-zinc-800 underline">
                                                    {t('guests.view')}
                                                </a>
                                            </>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                        <p className="mt-3 text-[12px] text-zinc-500">{t('guests.documents_hint')}</p>
                    </section>
                    </div>
                </div>

                {canMerge && <MergePanel guest={guest} duplicates={duplicates} t={t} />}

                <section className="bg-white rounded-lg border border-line overflow-hidden">
                    <div className="px-5 pt-4">
                        <h2 className={cardTitle}>{t('guests.stays')}</h2>
                        <p className="-mt-2 mb-3 text-[12px] text-zinc-500">{t('guests.stays_hint')}</p>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-xs text-left">
                            <thead className="bg-surface-muted border-y border-line-soft text-[12px] font-medium text-zinc-500">
                                <tr>
                                    <th className="px-4 py-2.5">{t('guests.col_code')}</th>
                                    <th className="px-4 py-2.5">{t('guests.col_dates')}</th>
                                    <th className="px-4 py-2.5">{t('guests.col_role')}</th>
                                    <th className="px-4 py-2.5">{t('guests.col_status')}</th>
                                    <th className="px-4 py-2.5 text-right">{t('guests.col_total')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-line-soft">
                                {stays.length === 0 ? (
                                    <tr><td colSpan="5" className="px-4 py-6 text-center text-zinc-400">{t('guests.no_stays')}</td></tr>
                                ) : stays.map((stay) => (
                                    <tr key={stay.id} className="hover:bg-surface-muted">
                                        <td className="px-4 py-2.5">
                                            <Link href={`/reservations/${stay.id}`} className="font-mono font-medium text-zinc-900 underline">{stay.confirmation_code}</Link>
                                        </td>
                                        <td className="px-4 py-2.5 font-mono text-[12px] text-zinc-700">{stay.check_in_date} → {stay.check_out_date}</td>
                                        <td className="px-4 py-2.5 text-zinc-700">{stay.is_primary ? t('guests.role_primary') : t('guests.role_companion')}</td>
                                        <td className="px-4 py-2.5"><ReservationStatus status={stay.status} /></td>
                                        <td className="px-4 py-2.5 text-right font-mono tabular-nums text-zinc-900">{formatMoney(stay.estimated_total_minor, stay.currency_code)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </AppLayout>
    );
}
