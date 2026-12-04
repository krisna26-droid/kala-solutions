import React, { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';

export default function GuestsIndex({ businessDate, filters, guests, apoaReports }) {
    const [activeTab, setActiveTab] = useState('directory');
    const [search, setSearch] = useState(filters?.search || '');
    const [showCreateForm, setShowCreateForm] = useState(false);
    const [uploadGuest, setUploadGuest] = useState(null);

    const createForm = useForm({
        first_name: '',
        last_name: '',
        email: '',
        phone: '',
        doc_type: 'PASSPORT',
        issuing_country: 'AU',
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
        router.get('/guests', { search }, { preserveState: true, replace: true });
    };

    const handleCreateGuest = (e) => {
        e.preventDefault();
        createForm.post('/guests', {
            onSuccess: () => {
                createForm.reset();
                setShowCreateForm(false);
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

    const handleAnonymize = (guest) => {
        if (!window.confirm(`Anonymize PII and purge all documents for ${guest.first_name} ${guest.last_name}? This cannot be undone.`)) {
            return;
        }
        router.post(`/guests/${guest.id}/anonymize`);
    };

    const handlePurgeDoc = (docId) => {
        if (!window.confirm('Permanently purge this encrypted identity document?')) return;
        router.post(`/guest-documents/${docId}/purge`);
    };

    const handleGenerateApoa = (e) => {
        e.preventDefault();
        apoaForm.post('/compliance/apoa/generate');
    };

    return (
        <AppLayout title="Guests & Compliance (UU PDP / APOA)">
            <div className="space-y-5">
                {/* Tabs */}
                <div className="flex items-center justify-between border-b border-slate-200 pb-3">
                    <div className="flex gap-2">
                        <button
                            type="button"
                            onClick={() => setActiveTab('directory')}
                            className={`px-4 py-2 rounded-lg text-xs font-semibold ${
                                activeTab === 'directory'
                                    ? 'bg-[#0f2942] text-white'
                                    : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50'
                            }`}
                        >
                            Guest Directory & PII Vault ({guests.length})
                        </button>
                        <button
                            type="button"
                            onClick={() => setActiveTab('apoa')}
                            className={`px-4 py-2 rounded-lg text-xs font-semibold ${
                                activeTab === 'apoa'
                                    ? 'bg-[#0f2942] text-white'
                                    : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50'
                            }`}
                        >
                            APOA / CAKRAWASI Reports ({apoaReports.length})
                        </button>
                    </div>

                    {activeTab === 'directory' && (
                        <button
                            type="button"
                            onClick={() => setShowCreateForm((v) => !v)}
                            className="px-3.5 py-2 rounded-lg bg-teal-600 text-white text-xs font-semibold hover:bg-teal-700"
                        >
                            {showCreateForm ? 'Close Form' : '+ Add Guest'}
                        </button>
                    )}
                </div>

                {/* Tab 1: Guest Directory */}
                {activeTab === 'directory' && (
                    <div className="space-y-4">
                        {showCreateForm && (
                            <form onSubmit={handleCreateGuest} className="bg-white rounded-xl border border-slate-200 p-5 shadow-sm">
                                <h2 className="text-sm font-semibold text-slate-800 mb-3">Register New Guest</h2>
                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                                    <div>
                                        <label className="block font-medium text-slate-600 mb-1">First Name *</label>
                                        <input
                                            type="text"
                                            required
                                            value={createForm.data.first_name}
                                            onChange={(e) => createForm.setData('first_name', e.target.value)}
                                            className="w-full rounded-md border border-slate-300 px-3 py-2"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-medium text-slate-600 mb-1">Last Name *</label>
                                        <input
                                            type="text"
                                            required
                                            value={createForm.data.last_name}
                                            onChange={(e) => createForm.setData('last_name', e.target.value)}
                                            className="w-full rounded-md border border-slate-300 px-3 py-2"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-medium text-slate-600 mb-1">Email</label>
                                        <input
                                            type="email"
                                            value={createForm.data.email}
                                            onChange={(e) => createForm.setData('email', e.target.value)}
                                            className="w-full rounded-md border border-slate-300 px-3 py-2"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-medium text-slate-600 mb-1">Phone</label>
                                        <input
                                            type="text"
                                            value={createForm.data.phone}
                                            onChange={(e) => createForm.setData('phone', e.target.value)}
                                            className="w-full rounded-md border border-slate-300 px-3 py-2"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-medium text-slate-600 mb-1">Document Type</label>
                                        <select
                                            value={createForm.data.doc_type}
                                            onChange={(e) => createForm.setData('doc_type', e.target.value)}
                                            className="w-full rounded-md border border-slate-300 px-3 py-2"
                                        >
                                            <option value="PASSPORT">PASSPORT</option>
                                            <option value="KTP">KTP</option>
                                            <option value="KITAS">KITAS</option>
                                        </select>
                                    </div>
                                    <div className="grid grid-cols-3 gap-2">
                                        <div>
                                            <label className="block font-medium text-slate-600 mb-1">Country</label>
                                            <input
                                                type="text"
                                                maxLength={2}
                                                placeholder="AU"
                                                value={createForm.data.issuing_country}
                                                onChange={(e) => createForm.setData('issuing_country', e.target.value.toUpperCase())}
                                                className="w-full rounded-md border border-slate-300 px-2.5 py-2 uppercase"
                                            />
                                        </div>
                                        <div className="col-span-2">
                                            <label className="block font-medium text-slate-600 mb-1">ID / Passport Number</label>
                                            <input
                                                type="text"
                                                value={createForm.data.id_number}
                                                onChange={(e) => createForm.setData('id_number', e.target.value)}
                                                className="w-full rounded-md border border-slate-300 px-3 py-2"
                                            />
                                        </div>
                                    </div>
                                </div>
                                <div className="mt-4 flex justify-end">
                                    <button
                                        type="submit"
                                        disabled={createForm.processing}
                                        className="px-4 py-2 rounded-lg bg-[#0f2942] text-white text-xs font-semibold hover:bg-slate-800 disabled:opacity-50"
                                    >
                                        Save Guest
                                    </button>
                                </div>
                            </form>
                        )}

                        {/* Search Bar */}
                        <form onSubmit={handleSearch} className="flex gap-2">
                            <input
                                type="text"
                                placeholder="Search guest name, email, or phone..."
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                className="w-full max-w-md rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs"
                            />
                            <button
                                type="submit"
                                className="px-4 py-2 rounded-lg bg-slate-800 text-white text-xs font-semibold hover:bg-slate-700"
                            >
                                Search
                            </button>
                        </form>

                        {/* Upload Modal */}
                        {uploadGuest && (
                            <form onSubmit={handleUploadDocument} className="bg-teal-50/60 rounded-xl border border-teal-200 p-4 space-y-3 text-xs">
                                <div className="flex items-center justify-between">
                                    <div className="font-semibold text-teal-900">
                                        Upload Encrypted Document ? {uploadGuest.first_name} {uploadGuest.last_name}
                                    </div>
                                    <button type="button" onClick={() => setUploadGuest(null)} className="text-slate-500 hover:text-slate-800">
                                        Cancel
                                    </button>
                                </div>
                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                    <select
                                        value={uploadForm.data.document_type}
                                        onChange={(e) => uploadForm.setData('document_type', e.target.value)}
                                        className="rounded-md border border-slate-300 bg-white px-3 py-2"
                                    >
                                        <option value="PASSPORT">PASSPORT</option>
                                        <option value="KTP">KTP</option>
                                        <option value="KITAS">KITAS</option>
                                    </select>
                                    <input
                                        type="number"
                                        min={1}
                                        max={365}
                                        value={uploadForm.data.retention_days}
                                        onChange={(e) => uploadForm.setData('retention_days', e.target.value)}
                                        className="rounded-md border border-slate-300 bg-white px-3 py-2"
                                        placeholder="Retention days (30)"
                                    />
                                    <input
                                        type="file"
                                        required
                                        accept=".jpg,.jpeg,.png,.pdf"
                                        onChange={(e) => uploadForm.setData('file', e.target.files[0])}
                                        className="rounded-md border border-slate-300 bg-white px-2 py-1.5"
                                    />
                                </div>
                                <button
                                    type="submit"
                                    disabled={uploadForm.processing}
                                    className="px-4 py-2 rounded-lg bg-teal-600 text-white font-semibold hover:bg-teal-700"
                                >
                                    Encrypt & Store
                                </button>
                            </form>
                        )}

                        {/* Guest Table */}
                        <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                            <div className="overflow-x-auto">
                                <table className="w-full text-xs text-left">
                                    <thead className="bg-slate-50 text-slate-500 uppercase">
                                        <tr>
                                            <th className="px-4 py-3">Guest</th>
                                            <th className="px-4 py-3">Contact</th>
                                            <th className="px-4 py-3">ID / Country</th>
                                            <th className="px-4 py-3">Encrypted Documents (UU PDP)</th>
                                            <th className="px-4 py-3 text-right">Compliance Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {guests.length === 0 ? (
                                            <tr>
                                                <td colSpan="5" className="px-4 py-8 text-center text-slate-400">
                                                    No guests found.
                                                </td>
                                            </tr>
                                        ) : (
                                            guests.map((guest) => (
                                                <tr key={guest.id} className="hover:bg-slate-50 align-top">
                                                    <td className="px-4 py-3">
                                                        <div className="font-semibold text-slate-800">
                                                            {guest.first_name} {guest.last_name}
                                                        </div>
                                                        {guest.is_anonymized && (
                                                            <span className="inline-block mt-1 px-2 py-0.5 rounded bg-slate-200 text-slate-700 text-[10px] font-semibold">
                                                                ANONYMIZED (UU PDP)
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-slate-600">
                                                        <div>{guest.email || '?'}</div>
                                                        <div className="text-slate-400">{guest.phone || '?'}</div>
                                                    </td>
                                                    <td className="px-4 py-3 text-slate-600">
                                                        <span className="font-medium">{guest.doc_type || '?'}</span>
                                                        {guest.issuing_country && (
                                                            <span className="ml-1.5 px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 font-mono">
                                                                {guest.issuing_country}
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 space-y-1.5">
                                                        {guest.documents.length === 0 ? (
                                                            <span className="text-slate-400">No documents</span>
                                                        ) : (
                                                            guest.documents.map((doc) => (
                                                                <div key={doc.id} className="flex items-center gap-2">
                                                                    <span className="font-semibold text-slate-700">{doc.document_type}</span>
                                                                    {doc.is_purged ? (
                                                                        <span className="px-1.5 py-0.5 rounded bg-rose-50 text-rose-700 text-[10px]">
                                                                            Purged
                                                                        </span>
                                                                    ) : (
                                                                        <>
                                                                            <span className="text-slate-400">exp {doc.expires_at}</span>
                                                                            <a
                                                                                href={`/guest-documents/${doc.id}/download`}
                                                                                target="_blank"
                                                                                rel="noreferrer"
                                                                                className="text-teal-700 hover:underline font-medium"
                                                                            >
                                                                                View
                                                                            </a>
                                                                            <button
                                                                                type="button"
                                                                                onClick={() => handlePurgeDoc(doc.id)}
                                                                                className="text-rose-600 hover:underline font-medium"
                                                                            >
                                                                                Purge
                                                                            </button>
                                                                        </>
                                                                    )}
                                                                </div>
                                                            ))
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-right space-x-2 whitespace-nowrap">
                                                        {!guest.is_anonymized && (
                                                            <>
                                                                <button
                                                                    type="button"
                                                                    onClick={() => setUploadGuest(guest)}
                                                                    className="px-2.5 py-1 rounded bg-teal-50 text-teal-800 border border-teal-200 hover:bg-teal-100 font-medium"
                                                                >
                                                                    Upload ID
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() => handleAnonymize(guest)}
                                                                    className="px-2.5 py-1 rounded bg-rose-50 text-rose-700 border border-rose-200 hover:bg-rose-100 font-medium"
                                                                >
                                                                    Erase PII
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
                        </div>
                    </div>
                )}

                {/* Tab 2: APOA / CAKRAWASI */}
                {activeTab === 'apoa' && (
                    <div className="space-y-4">
                        <form onSubmit={handleGenerateApoa} className="bg-white rounded-xl border border-slate-200 p-5 shadow-sm flex flex-wrap items-end gap-3 text-xs">
                            <div>
                                <label className="block font-medium text-slate-600 mb-1">Report Date</label>
                                <input
                                    type="date"
                                    required
                                    value={apoaForm.data.report_date}
                                    onChange={(e) => apoaForm.setData('report_date', e.target.value)}
                                    className="rounded-md border border-slate-300 px-3 py-2"
                                />
                            </div>
                            <div>
                                <label className="block font-medium text-slate-600 mb-1">Report Type</label>
                                <select
                                    value={apoaForm.data.report_type}
                                    onChange={(e) => apoaForm.setData('report_type', e.target.value)}
                                    className="rounded-md border border-slate-300 px-3 py-2"
                                >
                                    <option value="APOA">APOA (Imigrasi)</option>
                                    <option value="CAKRAWASI">CAKRAWASI (Polri)</option>
                                </select>
                            </div>
                            <button
                                type="submit"
                                disabled={apoaForm.processing}
                                className="px-4 py-2 rounded-lg bg-[#0f2942] text-white font-semibold hover:bg-slate-800"
                            >
                                Generate Foreign Guest Report
                            </button>
                        </form>

                        <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                            <table className="w-full text-xs text-left">
                                <thead className="bg-slate-50 text-slate-500 uppercase">
                                    <tr>
                                        <th className="px-4 py-3">Date</th>
                                        <th className="px-4 py-3">Type</th>
                                        <th className="px-4 py-3">Foreign Guests (WNA)</th>
                                        <th className="px-4 py-3 text-right">Export</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {apoaReports.length === 0 ? (
                                        <tr>
                                            <td colSpan="4" className="px-4 py-8 text-center text-slate-400">
                                                No APOA/CAKRAWASI reports generated yet.
                                            </td>
                                        </tr>
                                    ) : (
                                        apoaReports.map((rep) => (
                                            <tr key={rep.id} className="hover:bg-slate-50">
                                                <td className="px-4 py-3 font-mono font-semibold text-slate-700">{rep.report_date}</td>
                                                <td className="px-4 py-3">
                                                    <span className="px-2 py-0.5 rounded bg-sky-50 text-sky-800 font-semibold">
                                                        {rep.report_type}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-3 font-semibold text-slate-800">{rep.foreign_guest_count}</td>
                                                <td className="px-4 py-3 text-right">
                                                    <a
                                                        href={`/compliance/apoa/${rep.id}/download`}
                                                        className="px-3 py-1 rounded bg-teal-50 text-teal-800 border border-teal-200 hover:bg-teal-100 font-medium"
                                                    >
                                                        Download JSON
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
        </AppLayout>
    );
}