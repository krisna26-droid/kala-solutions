import React from 'react';
import { Link, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import { formatMoney, statusLabel, useI18n } from '../../i18n';

const card = 'bg-white rounded-lg border border-[#E7E5E0] p-5';
const inputCls = 'w-full px-3 py-1.5 rounded-md border border-[#DCD9D0] bg-white text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

/** Owner and finance open a new account; the rest of the staff only see the list. */
function OpenAccountForm({ t }) {
    const form = useForm({ name: '', notes: '' });
    const submit = (e) => {
        e.preventDefault();
        form.post('/house-accounts', { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className={`${card} space-y-3`}>
            <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('house_accounts.open_title')}</h2>
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
                <div>
                    <label htmlFor="ha_name" className="block text-[11px] text-zinc-500 mb-1">{t('house_accounts.name')}</label>
                    <input id="ha_name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} maxLength={100}
                        placeholder={t('house_accounts.name_ph')} className={inputCls} required />
                </div>
                <div>
                    <label htmlFor="ha_notes" className="block text-[11px] text-zinc-500 mb-1">{t('house_accounts.notes')}</label>
                    <input id="ha_notes" value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} maxLength={500}
                        placeholder={t('house_accounts.notes_ph')} className={inputCls} />
                </div>
                <button type="submit" disabled={form.processing} className="px-4 py-2 rounded-md bg-zinc-900 hover:bg-zinc-800 text-white text-xs font-medium disabled:opacity-50">
                    {t('house_accounts.open')}
                </button>
            </div>
            {(form.errors.name || form.errors.notes) && (
                <p className="text-[11px] text-rose-600" role="alert">{form.errors.name || form.errors.notes}</p>
            )}
        </form>
    );
}

export default function HouseAccountsIndex({ accounts = [], can_manage: canManage = false, currencyCode = 'IDR' }) {
    const { t } = useI18n();

    return (
        <AppLayout title={t('house_accounts.title')}>
            <div className="space-y-5">
                <p className="text-xs text-zinc-500">{t('house_accounts.hint')}</p>
                {canManage && <OpenAccountForm t={t} />}

                <div className="bg-white rounded-lg border border-[#E7E5E0] overflow-x-auto">
                    <table className="w-full text-xs">
                        <thead className="bg-[#FAFAF8] text-zinc-500">
                            <tr>
                                <th className="px-4 py-2 text-left font-medium">{t('house_accounts.name')}</th>
                                <th className="px-4 py-2 text-left font-medium">{t('house_accounts.folio')}</th>
                                <th className="px-4 py-2 text-left font-medium">{t('house_accounts.status')}</th>
                                <th className="px-4 py-2 text-right font-medium">{t('house_accounts.balance')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {accounts.length === 0 && (
                                <tr><td colSpan={4} className="px-4 py-6 text-center text-zinc-500">{t('house_accounts.empty')}</td></tr>
                            )}
                            {accounts.map((a) => (
                                <tr key={a.id} className="border-t border-[#F0EEE9]">
                                    <td className="px-4 py-2">
                                        <Link href={`/house-accounts/${a.id}`} className="font-medium text-zinc-900 hover:underline">{a.name}</Link>
                                        {a.notes && <div className="text-[11px] text-zinc-500">{a.notes}</div>}
                                    </td>
                                    <td className="px-4 py-2 font-mono text-zinc-600">{a.folio_number}</td>
                                    <td className="px-4 py-2">
                                        <span className={`inline-flex items-center gap-1.5 px-2 py-0.5 rounded-md border text-[11px] font-medium ${
                                            a.status === 'open' ? 'bg-emerald-50 text-emerald-800 border-emerald-200' : 'bg-zinc-100 text-zinc-600 border-zinc-200'
                                        }`}>
                                            {statusLabel('house_account', a.status)}
                                        </span>
                                        {a.closed_at && <span className="ml-2 text-[11px] text-zinc-500">{a.closed_at}</span>}
                                    </td>
                                    <td className={`px-4 py-2 text-right font-mono ${a.balance_minor > 0 ? 'text-rose-700' : 'text-zinc-700'}`}>
                                        {formatMoney(a.balance_minor, currencyCode)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}
