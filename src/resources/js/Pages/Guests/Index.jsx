import React, { useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import Modal from '../../Components/Modal';
import { GuestBadges } from '../../Components/GuestFlags';
import { useI18n } from '../../i18n';

export default function GuestsIndex({ businessDate, filters, guests, apoaReports, pagination = { current_page: 1, last_page: 1, total: 0 } }) {
    const { t } = useI18n();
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
        'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

    return (
        <AppLayout title={t('guests.title')}>
            <div className="space-y-5">
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-3">
                    <div className="flex gap-1.5">
                        <button
                            type="button"
                            onClick={() => setActiveTab('directory')}
                            className={`px-3.5 py-1.5 rounded-md text-xs font-medium transition-colors ${
                                activeTab === 'directory'
                                    ? 'bg-zinc-900 text-white'
                                    : 'bg-white border border-line text-zinc-600 hover:bg-zinc-50'
                            }`}
                        >
                            {t('guests.directory')}{' '}
                            <span className="ml-1 font-mono text-[11px] opacity-75 tabular-nums">({pagination.total})</span>
                        </button>
                        <button
                            type="button"
                            onClick={() => setActiveTab('apoa')}
                            className={`px-3.5 py-1.5 rounded-md text-xs font-medium transition-colors ${
                                activeTab === 'apoa'
                                    ? 'bg-zinc-900 text-white'
                                    : 'bg-white border border-line text-zinc-600 hover:bg-zinc-50'
                            }`}
                        >
                            {t('guests.apoa')}{' '}
                            <span className="ml-1 font-mono text-[11px] opacity-75 tabular-nums">({apoaReports.length})</span>
                        </button>
                    </div>

                    {activeTab === 'directory' && (
                        <button
                            type="button"
                            onClick={() => setShowCreateModal(true)}
                            className="px-3.5 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 transition-colors"
                        >
                            {t('guests.add_guest')}
                        </button>
                    )}
                </div>

                {activeTab === 'directory' && (
                    <div className="space-y-4">
                        <form onSubmit={handleSearch} className="flex gap-2">
                            <input
                                type="search"
                                placeholder={t('guests.search_placeholder')}
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                className="w-full max-w-md rounded-md border border-line-strong bg-white px-3 py-1.5 text-xs placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900"
                            />
                            <button type="submit" className="px-3.5 py-1.5 rounded-md bg-white border border-line-strong text-zinc-800 text-xs font-medium hover:bg-zinc-50">
                                {t('guests.search')}
                            </button>
                        </form>

                        <div className="bg-white rounded-lg border border-line overflow-hidden">
                            <div className="overflow-x-auto">
                                <table className="w-full text-xs text-left">
                                    <thead className="bg-surface-muted border-b border-line-soft text-[11px] font-medium text-zinc-500">
                                        <tr>
                                            <th className="px-4 py-2.5">{t('guests.col_guest')}</th>
                                            <th className="px-4 py-2.5">{t('guests.col_contact')}</th>
                                            <th className="px-4 py-2.5">{t('guests.col_id_country')}</th>
                                            <th className="px-4 py-2.5">{t('guests.col_vault')}</th>
                                            <th className="px-4 py-2.5 text-right">{t('guests.col_actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-line-soft">
                                        {guests.length === 0 ? (
                                            <tr>
                                                <td colSpan="5" className="px-4 py-8 text-center text-zinc-400">{t('guests.no_guests')}</td>
                                            </tr>
                                        ) : (
                                            guests.map((guest) => (
                                                <tr key={guest.id} className="hover:bg-surface-muted align-top">
                                                    <td className="px-4 py-2.5">
                                                        <Link href={`/guests/${guest.id}`} className="font-medium text-zinc-900 underline decoration-zinc-300 hover:decoration-zinc-900">
                                                            {guest.first_name} {guest.last_name}
                                                        </Link>
                                                        <span className="ml-1.5 inline-flex gap-1 align-middle"><GuestBadges guest={guest} t={t} /></span>
                                                        {guest.is_anonymized && (
                                                            <span className="inline-block mt-1 px-1.5 py-0.5 rounded bg-zinc-200 text-zinc-700 font-mono text-[10px] font-medium">
                                                                {t('guests.anonymized')}
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-zinc-600">
                                                        <div>{guest.email || '-'}</div>
                                                        <div className="font-mono text-[11px] text-zinc-400">{guest.phone || '-'}</div>
                                                    </td>
                                                    <td className="px-4 py-2.5">
                                                        <span className="font-mono text-[11px] text-zinc-700">{guest.doc_type || '-'}</span>
                                                        {guest.issuing_country && (
                                                            <span className="ml-1.5 px-1.5 py-0.5 rounded border border-line bg-surface-muted text-zinc-700 font-mono text-[10px]">
                                                                {guest.issuing_country}
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-2.5 space-y-1">
                                                        {guest.documents.length === 0 ? (
                                                            <span className="text-zinc-400">{t('guests.no_documents')}</span>
                                                        ) : (
                                                            guest.documents.map((doc) => (
                                                                <div key={doc.id} className="flex items-center gap-2 text-[11px]">
                                                                    <span className="font-mono font-medium text-zinc-700">{doc.document_type}</span>
                                                                    {doc.is_purged ? (
                                                                        <span className="px-1.5 py-0.5 rounded bg-rose-50 text-rose-700 text-[10px]">{t('guests.purged')}</span>
                                                                    ) : (
                                                                        <>
                                                                            <span className="font-mono text-zinc-400">{t('guests.expires')} {doc.expires_at}</span>
                                                                            <a href={`/guest-documents/${doc.id}/download`} target="_blank" rel="noreferrer" className="text-zinc-800 underline">
                                                                                {t('guests.view')}
                                                                            </a>
                                                                            <button
                                                                                type="button"
                                                                                onClick={() => setConfirmAction({
                                                                                    title: t('guests.purge_title'),
                                                                                    message: t('guests.purge_confirm').replace(':doc', doc.document_type).replace(':name', `${guest.first_name} ${guest.last_name}`),
                                                                                    url: `/guest-documents/${doc.id}/purge`,
                                                                                })}
                                                                                className="text-rose-700 hover:underline"
                                                                            >
                                                                                {t('guests.purge')}
                                                                            </button>
                                                                        </>
                                                                    )}
                                                                </div>
                                                            ))
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-2.5 text-right space-x-1.5 whitespace-nowrap">
                                                        {!guest.is_anonymized && (
                                                            <>
                                                                <button
                                                                    type="button"
                                                                    onClick={() => setUploadGuest(guest)}
                                                                    className="px-2.5 py-1 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-zinc-700 text-[11px] font-medium"
                                                                >
                                                                    {t('guests.upload_id')}
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() => setConfirmAction({
                                                                        title: t('guests.erase_title'),
                                                                        message: t('guests.erase_confirm').replace(':name', `${guest.first_name} ${guest.last_name}`),
                                                                        url: `/guests/${guest.id}/anonymize`,
                                                                    })}
                                                                    className="px-2.5 py-1 rounded-md border border-rose-200 bg-rose-50 text-rose-700 hover:bg-rose-100 text-[11px] font-medium"
                                                                >
                                                                    {t('guests.erase_pii')}
                                                                </button>
                                                            </>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>
                            {pagination.last_page > 1 && (
                                <div className="flex items-center justify-between gap-3 border-t border-line-soft px-4 py-2.5 text-[11px] text-zinc-500">
                                    <span>
                                        {t('guests.page_of')
                                            .replace(':page', pagination.current_page)
                                            .replace(':pages', pagination.last_page)
                                            .replace(':total', pagination.total)}
                                    </span>
                                    <span className="inline-flex gap-1.5">
                                        <button type="button" disabled={pagination.current_page <= 1} onClick={() => goToPage(pagination.current_page - 1)}
                                            className="px-2.5 py-1 rounded-md border border-line-strong text-zinc-700 hover:bg-zinc-50 disabled:opacity-40">
                                            {t('reservations.prev_page')}
                                        </button>
                                        <button type="button" disabled={pagination.current_page >= pagination.last_page} onClick={() => goToPage(pagination.current_page + 1)}
                                            className="px-2.5 py-1 rounded-md border border-line-strong text-zinc-700 hover:bg-zinc-50 disabled:opacity-40">
                                            {t('reservations.next_page')}
                                        </button>
                                    </span>
                                </div>
                            )}
                        </div>
                    </div>
                )}

                {activeTab === 'apoa' && (
                    <div className="space-y-4">
                        <form onSubmit={handleGenerateApoa} className="bg-white rounded-lg border border-line p-4 flex flex-wrap items-end gap-3 text-xs">
                            <div>
                                <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('guests.report_date')}</label>
                                <input type="date" required value={apoaForm.data.report_date} onChange={(e) => apoaForm.setData('report_date', e.target.value)} className={`${inputCls} font-mono w-auto`} />
                            </div>
                            <div>
                                <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('guests.report_type')}</label>
                                <select value={apoaForm.data.report_type} onChange={(e) => apoaForm.setData('report_type', e.target.value)} className={`${inputCls} w-auto`}>
                                    <option value="APOA">{t('guests.report_apoa')}</option>
                                    <option value="CAKRAWASI">{t('guests.report_cakrawasi')}</option>
                                </select>
                            </div>
                            <button type="submit" disabled={apoaForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800">
                                {t('guests.generate_report')}
                            </button>
                        </form>

                        <div className="bg-white rounded-lg border border-line overflow-hidden">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-surface-muted border-b border-line-soft text-[11px] font-medium text-zinc-500">
                                    <tr>
                                        <th className="px-4 py-2.5">{t('guests.col_report_date')}</th>
                                        <th className="px-4 py-2.5">{t('guests.col_report_type')}</th>
                                        <th className="px-4 py-2.5">{t('guests.col_foreign_guests')}</th>
                                        <th className="px-4 py-2.5 text-right">{t('guests.col_export')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-line-soft">
                                    {apoaReports.length === 0 ? (
                                        <tr>
                                            <td colSpan="4" className="px-4 py-8 text-center text-zinc-400">
                                                {t('guests.no_reports')}
                                            </td>
                                        </tr>
                                    ) : (
                                        apoaReports.map((rep) => (
                                            <tr key={rep.id} className="hover:bg-surface-muted">
                                                <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-700">{rep.report_date}</td>
                                                <td className="px-4 py-2.5">
                                                    <span className="px-2 py-0.5 rounded-md border border-sky-200 bg-sky-50 text-sky-800 font-mono text-[10px] font-medium">
                                                        {rep.report_type}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-2.5 font-mono font-medium text-zinc-900 tabular-nums">{rep.foreign_guest_count}</td>
                                                <td className="px-4 py-2.5 text-right">
                                                    <a href={`/compliance/apoa/${rep.id}/download`} className="px-2.5 py-1 rounded-md border border-line-strong bg-white hover:bg-zinc-50 text-zinc-800 text-[11px] font-medium">
                                                        {t('guests.download_json')}
                                                    </a>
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

            {/* Modal: Register New Guest */}
            <Modal
                open={showCreateModal}
                onClose={() => setShowCreateModal(false)}
                title={t('guests.register_title')}
                subtitle={t('guests.register_subtitle')}
                maxWidth="max-w-lg"
            >
                <form onSubmit={handleCreateGuest} className="space-y-3 text-xs">
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('guests.field_first_name')}</label>
                            <input type="text" required value={createForm.data.first_name} onChange={(e) => createForm.setData('first_name', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('guests.field_last_name')}</label>
                            <input type="text" required value={createForm.data.last_name} onChange={(e) => createForm.setData('last_name', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('guests.field_email')}</label>
                            <input type="email" value={createForm.data.email} onChange={(e) => createForm.setData('email', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('guests.field_phone')}</label>
                            <input type="text" value={createForm.data.phone} onChange={(e) => createForm.setData('phone', e.target.value)} className={inputCls} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('guests.field_doc_type')}</label>
                            <select value={createForm.data.doc_type} onChange={(e) => createForm.setData('doc_type', e.target.value)} className={inputCls}>
                                <option value="PASSPORT">PASSPORT</option>
                                <option value="KTP">KTP</option>
                                <option value="KITAS">KITAS</option>
                            </select>
                        </div>
                        <div className="grid grid-cols-3 gap-2">
                            <div>
                                <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('guests.iso2')}</label>
                                <input type="text" maxLength={2} placeholder="ID" value={createForm.data.issuing_country} onChange={(e) => createForm.setData('issuing_country', e.target.value.toUpperCase())} className={`${inputCls} font-mono uppercase`} />
                            </div>
                            <div className="col-span-2">
                                <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('guests.field_id_number')}</label>
                                <input type="text" value={createForm.data.id_number} onChange={(e) => createForm.setData('id_number', e.target.value)} className={`${inputCls} font-mono`} />
                            </div>
                        </div>
                    </div>
                    <div className="pt-2 flex justify-end gap-2">
                        <button type="button" onClick={() => setShowCreateModal(false)} className="px-3.5 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                            {t('common.cancel')}
                        </button>
                        <button type="submit" disabled={createForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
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
                <form onSubmit={handleUploadDocument} className="space-y-3 text-xs">
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('guests.field_doc_type')}</label>
                            <select value={uploadForm.data.document_type} onChange={(e) => uploadForm.setData('document_type', e.target.value)} className={inputCls}>
                                <option value="PASSPORT">PASSPORT</option>
                                <option value="KTP">KTP</option>
                                <option value="KITAS">KITAS</option>
                            </select>
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('guests.retention_days')}</label>
                            <input type="number" min={1} max={365} value={uploadForm.data.retention_days} onChange={(e) => uploadForm.setData('retention_days', e.target.value)} className={`${inputCls} font-mono`} />
                        </div>
                    </div>
                    <div>
                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('guests.identity_scan')}</label>
                        <input type="file" required accept=".jpg,.jpeg,.png,.pdf" onChange={(e) => uploadForm.setData('file', e.target.files[0])} className={inputCls} />
                    </div>
                    <div className="pt-2 flex justify-end gap-2">
                        <button type="button" onClick={() => setUploadGuest(null)} className="px-3.5 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                            {t('common.cancel')}
                        </button>
                        <button type="submit" disabled={uploadForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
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
                <div className="space-y-4 text-xs">
                    <p className="text-zinc-600 leading-relaxed">{confirmAction?.message}</p>
                    <div className="flex justify-end gap-2">
                        <button type="button" onClick={() => setConfirmAction(null)} className="px-3.5 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                            {t('common.cancel')}
                        </button>
                        <button type="button" onClick={executeConfirmedAction} className="px-4 py-1.5 rounded-md bg-rose-600 text-white font-medium hover:bg-rose-700">
                            {t('common.confirm')}
                        </button>
                    </div>
                </div>
            </Modal>
        </AppLayout>
    );
}
