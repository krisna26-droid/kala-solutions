import React, { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import { BadgeCheck, BedDouble, ChevronLeft, ChevronRight, Download, Eye, FileLock2, FileText, LogIn, Plus, Search, Trash2, TriangleAlert, Upload, UserX, Users } from 'lucide-react';
import AppLayout from '../../Layouts/AppLayout';
import Modal from '../../Components/Modal';
import Avatar from '../../Components/ui/Avatar';
import EmptyState from '../../Components/ui/EmptyState';
import Pill from '../../Components/ui/Pill';
import { formatDate } from '../../lib/dates';
import { useI18n } from '../../i18n';

const NO_STAYS = { completed: 0, last_departure: null, in_house: false, next_arrival: null };

/** In house, coming, or how often they stayed and when they last left, at this property. */
function StayCell({ stays = NO_STAYS, t, locale }) {
    const day = (iso) => formatDate(iso, locale, { day: 'numeric', month: 'short', year: 'numeric' });
    return (
        <div className="space-y-1">
            <div className="flex flex-wrap gap-1">
                {stays.in_house && <Pill tone="success" icon={BedDouble}>{t('guests_v2.in_house')}</Pill>}
                {stays.next_arrival && <Pill tone="brand" icon={LogIn}>{t('guests_v2.arrives').replace(':date', day(stays.next_arrival))}</Pill>}
            </div>
            <div className="text-[12px] text-zinc-500">
                {stays.completed > 0
                    ? t('guests_v2.stayed').replace(':count', stays.completed).replace(':date', day(stays.last_departure))
                    : (!stays.in_house && !stays.next_arrival ? t('guests_v2.never_stayed') : null)}
            </div>
        </div>
    );
}

const iconBtn = 'inline-flex items-center justify-center w-8 h-8 rounded-lg border transition-colors';

export default function GuestsIndex({ businessDate, filters, guests, apoaReports, pagination = { current_page: 1, last_page: 1, total: 0 } }) {
    const { t, locale } = useI18n();
    const [activeTab, setActiveTab] = useState('directory');
    const [search, setSearch] = useState(filters?.search || '');
    const [showCreateModal, setShowCreateModal] = useState(false);
    const [uploadGuest, setUploadGuest] = useState(null);
    const [confirmAction, setConfirmAction] = useState(null);

    const createForm = useForm({
        first_name: '',
        last_name: '',
        email: '',
        phone: '',
        doc_type: 'PASSPORT',
        issuing_country: 'ID',
        id_number: '',
    });

    const uploadForm = useForm({
        document_type: 'PASSPORT',
        retention_days: 30,
        file: null,
    });

    const apoaForm = useForm({
        report_date: businessDate,
        report_type: 'APOA',
    });

    const handleSearch = (e) => {
        e.preventDefault();
        router.get('/guests', { search: search.trim() || undefined }, { preserveState: true, replace: true });
    };

    const goToPage = (page) => router.get('/guests', { search: filters?.search || undefined, page }, { preserveState: true, preserveScroll: true });

    const handleCreateGuest = (e) => {
        e.preventDefault();
        createForm.post('/guests', {
            onSuccess: () => {
                createForm.reset();
                setShowCreateModal(false);
            },
        });
    };

    const handleUploadDocument = (e) => {
        e.preventDefault();
        if (!uploadGuest) return;
        uploadForm.post(`/guests/${uploadGuest.id}/documents`, {
            forceFormData: true,
            onSuccess: () => {
                uploadForm.reset();
                setUploadGuest(null);
            },
        });
    };

    const executeConfirmedAction = () => {
        if (!confirmAction) return;
        router.post(confirmAction.url, {}, {
            preserveScroll: true,
            onFinish: () => setConfirmAction(null),
        });
    };

    const handleGenerateApoa = (e) => {
        e.preventDefault();
        apoaForm.post('/compliance/apoa/generate');
    };

    const inputCls =
        'w-full rounded-lg border border-line-strong bg-white px-3 py-2 text-[13px] text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';
    const labelCls = 'block text-[12px] font-medium text-zinc-500 mb-1';
    const btnGhost = 'px-3.5 py-2 rounded-lg border border-line-strong bg-white text-[13px] text-zinc-700 font-medium hover:bg-surface-hover';
    const btnDark = 'px-4 py-2 rounded-lg bg-zinc-900 text-[13px] text-white font-medium hover:bg-zinc-800 disabled:opacity-50';
    const tabs = [
        ['directory', t('guests_v2.tab_directory'), Users, pagination.total],
        ['apoa', t('guests_v2.tab_apoa'), FileText, apoaReports.length],
    ];

    return (
        <AppLayout title={t('guests.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div role="tablist" aria-label={t('guests.title')} className="flex gap-1 rounded-xl border border-line bg-white p-1">
                        {tabs.map(([key, label, Icon, count]) => {
                            const active = activeTab === key;
                            return (
                                <button key={key} type="button" role="tab" aria-selected={active} onClick={() => setActiveTab(key)}
                                    className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-[13px] font-medium transition-colors ${
                                        active ? 'bg-zinc-900 text-white' : 'text-zinc-600 hover:bg-surface-hover hover:text-zinc-900'
                                    }`}>
                                    <Icon aria-hidden="true" className="w-4 h-4" /> {label}
                                    <span className={`tabular-nums text-[12px] ${active ? 'text-zinc-300' : 'text-zinc-400'}`}>{count}</span>
                                </button>
                            );
                        })}
                    </div>
                    {activeTab === 'directory' && (
                        <button type="button" onClick={() => setShowCreateModal(true)}
                            className="inline-flex items-center gap-1.5 rounded-lg bg-zinc-900 px-3.5 py-2 text-[13px] font-medium text-white hover:bg-zinc-800">
                            <Plus aria-hidden="true" className="w-4 h-4" /> {t('guests_v2.add_guest')}
                        </button>
                    )}
                </div>

                {activeTab === 'directory' && (
                    <section className="bg-white rounded-card border border-line" aria-label={t('guests_v2.tab_directory')}>
                        <div className="px-4 sm:px-5 py-3 border-b border-line-soft flex flex-wrap items-center justify-between gap-3">
                            <p className="text-[13px] text-zinc-500">{t('guests_v2.intro')}</p>
                            <form onSubmit={handleSearch} role="search" className="relative w-full sm:w-80">
                                <label className="sr-only" htmlFor="guest_search">{t('guests.search')}</label>
                                <Search aria-hidden="true" className="w-4 h-4 text-zinc-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                                <input id="guest_search" type="search" placeholder={t('guests.search_placeholder')} value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    className="w-full rounded-lg border border-line-strong bg-white pl-9 pr-3 py-2 text-[13px] placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900" />
                            </form>
                        </div>

                        {guests.length === 0 ? (
                            <EmptyState icon={filters?.search ? Search : Users} title={t('guests.no_guests')} />
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full text-[13px] text-left">
                                    <thead>
                                        <tr className="border-b border-line-soft text-[12px] text-zinc-500">
                                            <th scope="col" className="px-4 sm:px-5 py-2.5 font-medium">{t('guests.col_guest')}</th>
                                            <th scope="col" className="px-3 py-2.5 font-medium">{t('guests.col_contact')}</th>
                                            <th scope="col" className="px-3 py-2.5 font-medium">{t('guests_v2.col_stays')}</th>
                                            <th scope="col" className="px-3 py-2.5 font-medium">{t('guests_v2.col_documents')}</th>
                                            <th scope="col" className="px-4 sm:px-5 py-2.5 font-medium text-right"><span className="sr-only">{t('guests.col_actions')}</span></th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-line-soft">
                                        {guests.map((guest) => {
                                            const name = `${guest.first_name} ${guest.last_name}`;
                                            return (
                                                <tr key={guest.id} className="align-top hover:bg-surface-muted/60 transition-colors">
                                                    <td className="px-4 sm:px-5 py-3">
                                                        <div className="flex items-start gap-3 min-w-[13rem]">
                                                            <Avatar name={name} size="sm" />
                                                            <div className="min-w-0">
                                                                <div className="flex flex-wrap items-center gap-1.5">
                                                                    <Link href={`/guests/${guest.id}`} className="font-semibold text-zinc-950 underline-offset-2 hover:underline">{name}</Link>
                                                                    {guest.is_vip && <Pill tone="warning" icon={BadgeCheck}>{t('guests.vip')}</Pill>}
                                                                    {guest.is_blacklisted && <Pill tone="danger" icon={TriangleAlert}>{t('guests.blacklisted')}</Pill>}
                                                                    {guest.is_anonymized && <Pill tone="neutral" icon={UserX}>{t('guests_v2.anonymized')}</Pill>}
                                                                </div>
                                                                <div className="mt-0.5 text-[12px] text-zinc-500">
                                                                    {[guest.doc_type, guest.issuing_country].filter(Boolean).join(' · ') || '-'}
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td className="px-3 py-3 text-zinc-700">
                                                        <div className="max-w-[14rem] truncate" title={guest.email || undefined}>{guest.email || <span className="text-zinc-400">-</span>}</div>
                                                        <div className="text-[12px] text-zinc-500 tabular-nums">{guest.phone || '-'}</div>
                                                    </td>
                                                    <td className="px-3 py-3"><StayCell stays={guest.stays} t={t} locale={locale} /></td>
                                                    <td className="px-3 py-3">
                                                        {guest.documents.length === 0 ? (
                                                            <span className="text-[12px] text-zinc-400">{t('guests.no_documents')}</span>
                                                        ) : (
                                                            <ul className="space-y-1.5">
                                                                {guest.documents.map((doc) => (
                                                                    <li key={doc.id} className="flex flex-wrap items-center gap-1.5 text-[12px]">
                                                                        <Pill tone={doc.is_purged ? 'neutral' : 'info'} icon={FileLock2}>{doc.document_type}</Pill>
                                                                        {doc.is_purged ? (
                                                                            <span className="text-zinc-500">{t('guests.purged')}</span>
                                                                        ) : (
                                                                            <>
                                                                                <span className="text-zinc-500 tabular-nums">{t('guests_v2.kept_until').replace(':date', formatDate(doc.expires_at, locale, { day: 'numeric', month: 'short' }))}</span>
                                                                                <a href={`/guest-documents/${doc.id}/download`} target="_blank" rel="noreferrer"
                                                                                    className="inline-flex items-center gap-1 text-zinc-800 underline-offset-2 hover:underline">
                                                                                    <Eye aria-hidden="true" className="w-3.5 h-3.5" /> {t('guests.view')}
                                                                                </a>
                                                                                <button type="button"
                                                                                    onClick={() => setConfirmAction({
                                                                                        title: t('guests.purge_title'),
                                                                                        message: t('guests.purge_confirm').replace(':doc', doc.document_type).replace(':name', name),
                                                                                        url: `/guest-documents/${doc.id}/purge`,
                                                                                    })}
                                                                                    className="inline-flex items-center gap-1 text-rose-700 underline-offset-2 hover:underline">
                                                                                    <Trash2 aria-hidden="true" className="w-3.5 h-3.5" /> {t('guests.purge')}
                                                                                </button>
                                                                            </>
                                                                        )}
                                                                    </li>
                                                                ))}
                                                            </ul>
                                                        )}
                                                    </td>
                                                    <td className="px-4 sm:px-5 py-3 text-right whitespace-nowrap">
                                                        {!guest.is_anonymized && (
                                                            <div className="inline-flex items-center gap-1.5">
                                                                <button type="button" onClick={() => setUploadGuest(guest)}
                                                                    title={t('guests.upload_id')} aria-label={`${t('guests.upload_id')}: ${name}`}
                                                                    className={`${iconBtn} border-line-strong bg-white text-zinc-700 hover:bg-surface-hover`}>
                                                                    <Upload aria-hidden="true" className="w-4 h-4" />
                                                                </button>
                                                                <button type="button"
                                                                    onClick={() => setConfirmAction({
                                                                        title: t('guests.erase_title'),
                                                                        message: t('guests.erase_confirm').replace(':name', name),
                                                                        url: `/guests/${guest.id}/anonymize`,
                                                                    })}
                                                                    title={t('guests.erase_pii')} aria-label={`${t('guests.erase_pii')}: ${name}`}
                                                                    className={`${iconBtn} border-rose-200 bg-white text-rose-700 hover:bg-rose-50`}>
                                                                    <UserX aria-hidden="true" className="w-4 h-4" />
                                                                </button>
                                                            </div>
                                                        )}
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        )}

                        {pagination.total > 0 && (
                            <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line-soft px-4 sm:px-5 py-3 text-[13px] text-zinc-500">
                                <span className="tabular-nums">
                                    {t('guests.page_of')
                                        .replace(':page', pagination.current_page)
                                        .replace(':pages', pagination.last_page)
                                        .replace(':total', pagination.total)}
                                </span>
                                {pagination.last_page > 1 && (
                                    <span className="inline-flex gap-1.5">
                                        <button type="button" disabled={pagination.current_page <= 1} onClick={() => goToPage(pagination.current_page - 1)}
                                            className="inline-flex items-center gap-1 rounded-lg border border-line-strong bg-white px-2.5 py-1.5 text-zinc-700 hover:bg-surface-hover disabled:opacity-40">
                                            <ChevronLeft aria-hidden="true" className="w-4 h-4" /> {t('reservations.prev_page')}
                                        </button>
                                        <button type="button" disabled={pagination.current_page >= pagination.last_page} onClick={() => goToPage(pagination.current_page + 1)}
                                            className="inline-flex items-center gap-1 rounded-lg border border-line-strong bg-white px-2.5 py-1.5 text-zinc-700 hover:bg-surface-hover disabled:opacity-40">
                                            {t('reservations.next_page')} <ChevronRight aria-hidden="true" className="w-4 h-4" />
                                        </button>
                                    </span>
                                )}
                            </div>
                        )}
                    </section>
                )}

                {activeTab === 'apoa' && (
                    <div className="space-y-5">
                        <form onSubmit={handleGenerateApoa} className="bg-white rounded-card border border-line p-4 sm:p-5 flex flex-wrap items-end gap-3">
                            <div>
                                <label htmlFor="apoa_date" className={labelCls}>{t('guests.report_date')}</label>
                                <input id="apoa_date" type="date" required value={apoaForm.data.report_date} onChange={(e) => apoaForm.setData('report_date', e.target.value)} className={`${inputCls} w-auto tabular-nums`} />
                            </div>
                            <div>
                                <label htmlFor="apoa_type" className={labelCls}>{t('guests.report_type')}</label>
                                <select id="apoa_type" value={apoaForm.data.report_type} onChange={(e) => apoaForm.setData('report_type', e.target.value)} className={`${inputCls} w-auto`}>
                                    <option value="APOA">{t('guests.report_apoa')}</option>
                                    <option value="CAKRAWASI">{t('guests.report_cakrawasi')}</option>
                                </select>
                            </div>
                            <button type="submit" disabled={apoaForm.processing} className={btnDark}>
                                {t('guests.generate_report')}
                            </button>
                        </form>

                        <section className="bg-white rounded-card border border-line" aria-label={t('guests_v2.tab_apoa')}>
                            {apoaReports.length === 0 ? (
                                <EmptyState icon={FileText} title={t('guests.no_reports')} />
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="w-full text-[13px] text-left">
                                        <thead>
                                            <tr className="border-b border-line-soft text-[12px] text-zinc-500">
                                                <th scope="col" className="px-4 sm:px-5 py-2.5 font-medium">{t('guests.col_report_date')}</th>
                                                <th scope="col" className="px-3 py-2.5 font-medium">{t('guests.col_report_type')}</th>
                                                <th scope="col" className="px-3 py-2.5 font-medium">{t('guests.col_foreign_guests')}</th>
                                                <th scope="col" className="px-4 sm:px-5 py-2.5 font-medium text-right"><span className="sr-only">{t('guests.col_export')}</span></th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-line-soft">
                                            {apoaReports.map((rep) => (
                                                <tr key={rep.id} className="hover:bg-surface-muted/60">
                                                    <td className="px-4 sm:px-5 py-2.5 text-zinc-800 tabular-nums">{formatDate(rep.report_date, locale, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' })}</td>
                                                    <td className="px-3 py-2.5"><Pill tone="info">{rep.report_type}</Pill></td>
                                                    <td className="px-3 py-2.5 font-semibold text-zinc-950 tabular-nums">{rep.foreign_guest_count}</td>
                                                    <td className="px-4 sm:px-5 py-2.5 text-right">
                                                        <a href={`/compliance/apoa/${rep.id}/download`}
                                                            className="inline-flex items-center gap-1.5 rounded-lg border border-line-strong bg-white px-3 py-1.5 text-[13px] font-medium text-zinc-800 hover:bg-surface-hover">
                                                            <Download aria-hidden="true" className="w-4 h-4" /> {t('guests.download_json')}
                                                        </a>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </section>
                    </div>
                )}
            </div>

            {/* Modal: Register New Guest */}
            <Modal
                open={showCreateModal}
                onClose={() => setShowCreateModal(false)}
                title={t('guests.register_title')}
                subtitle={t('guests.register_subtitle')}
                maxWidth="max-w-lg"
            >
                <form onSubmit={handleCreateGuest} className="space-y-3 text-[13px]">
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className={labelCls}>{t('guests.field_first_name')}</label>
                            <input type="text" required value={createForm.data.first_name} onChange={(e) => createForm.setData('first_name', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className={labelCls}>{t('guests.field_last_name')}</label>
                            <input type="text" required value={createForm.data.last_name} onChange={(e) => createForm.setData('last_name', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className={labelCls}>{t('guests.field_email')}</label>
                            <input type="email" value={createForm.data.email} onChange={(e) => createForm.setData('email', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className={labelCls}>{t('guests.field_phone')}</label>
                            <input type="text" value={createForm.data.phone} onChange={(e) => createForm.setData('phone', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className={labelCls}>{t('guests.field_doc_type')}</label>
                            <select value={createForm.data.doc_type} onChange={(e) => createForm.setData('doc_type', e.target.value)} className={inputCls}>
                                <option value="PASSPORT">PASSPORT</option>
                                <option value="KTP">KTP</option>
                                <option value="KITAS">KITAS</option>
                            </select>
                        </div>
                        <div className="grid grid-cols-3 gap-2">
                            <div>
                                <label className={labelCls}>{t('guests.iso2')}</label>
                                <input type="text" maxLength={2} placeholder="ID" value={createForm.data.issuing_country} onChange={(e) => createForm.setData('issuing_country', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                            </div>
                            <div className="col-span-2">
                                <label className={labelCls}>{t('guests.field_id_number')}</label>
                                <input type="text" value={createForm.data.id_number} onChange={(e) => createForm.setData('id_number', e.target.value)} className={`${inputCls} font-mono`} />
                            </div>
                        </div>
                    </div>
                    <div className="pt-2 flex justify-end gap-2">
                        <button type="button" onClick={() => setShowCreateModal(false)} className={btnGhost}>
                            {t('common.cancel')}
                        </button>
                        <button type="submit" disabled={createForm.processing} className={btnDark}>
                            {t('guests.save_guest')}
                        </button>
                    </div>
                </form>
            </Modal>

            {/* Modal: Upload Encrypted Document */}
            <Modal
                open={Boolean(uploadGuest)}
                onClose={() => setUploadGuest(null)}
                title={t('guests.upload_title')}
                subtitle={uploadGuest ? `${uploadGuest.first_name} ${uploadGuest.last_name}` : ''}
            >
                <form onSubmit={handleUploadDocument} className="space-y-3 text-[13px]">
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className={labelCls}>{t('guests.field_doc_type')}</label>
                            <select value={uploadForm.data.document_type} onChange={(e) => uploadForm.setData('document_type', e.target.value)} className={inputCls}>
                                <option value="PASSPORT">PASSPORT</option>
                                <option value="KTP">KTP</option>
                                <option value="KITAS">KITAS</option>
                            </select>
                        </div>
                        <div>
                            <label className={labelCls}>{t('guests.retention_days')}</label>
                            <input type="number" min={1} max={365} value={uploadForm.data.retention_days} onChange={(e) => uploadForm.setData('retention_days', e.target.value)} className={`${inputCls} font-mono`} />
                        </div>
                    </div>
                    <div>
                        <label className={labelCls}>{t('guests.identity_scan')}</label>
                        <input type="file" required accept=".jpg,.jpeg,.png,.pdf" onChange={(e) => uploadForm.setData('file', e.target.files[0])} className={inputCls} />
                    </div>
                    <div className="pt-2 flex justify-end gap-2">
                        <button type="button" onClick={() => setUploadGuest(null)} className={btnGhost}>
                            {t('common.cancel')}
                        </button>
                        <button type="submit" disabled={uploadForm.processing} className={btnDark}>
                            {t('guests.encrypt_store')}
                        </button>
                    </div>
                </form>
            </Modal>

            {/* Modal: Destructive Compliance Confirmation */}
            <Modal
                open={Boolean(confirmAction)}
                onClose={() => setConfirmAction(null)}
                title={confirmAction?.title}
                maxWidth="max-w-sm"
            >
                <div className="space-y-4 text-[13px]">
                    <p className="text-zinc-600 leading-relaxed">{confirmAction?.message}</p>
                    <div className="flex justify-end gap-2">
                        <button type="button" onClick={() => setConfirmAction(null)} className={btnGhost}>
                            {t('common.cancel')}
                        </button>
                        <button type="button" onClick={executeConfirmedAction} className="px-4 py-2 rounded-lg bg-rose-600 text-[13px] text-white font-medium hover:bg-rose-700">
                            {t('common.confirm')}
                        </button>
                    </div>
                </div>
            </Modal>
        </AppLayout>
    );
}
