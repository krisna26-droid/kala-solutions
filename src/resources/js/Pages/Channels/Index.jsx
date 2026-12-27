import React, { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import AppLayout from '../../Layouts/AppLayout';
import Modal from '../../Components/Modal';
import FormErrors from '../../Components/FormErrors';
import { statusLabel, useI18n } from '../../i18n';

const OTA_PROVIDERS = [
    { code: 'booking_com', label: 'Booking.com' },
    { code: 'agoda', label: 'Agoda' },
    { code: 'expedia', label: 'Expedia' },
    { code: 'airbnb', label: 'Airbnb' },
    { code: 'channex', label: 'Channex' },
];

export default function ChannelsIndex({ property, connections = [], logs = [], roomTypes = [], ratePlans = [] }) {
    const { t } = useI18n();
    const [days, setDays] = useState(14);
    const [busyId, setBusyId] = useState(null);
    const [showChannelModal, setShowChannelModal] = useState(false);
    const [mappingConn, setMappingConn] = useState(null);
    const [secretConn, setSecretConn] = useState(null);

    const connForm = useForm({
        channel_code: 'booking_com',
        name: 'Booking.com Direct',
        webhook_secret: '',
        is_active: true,
    });

    const mapForm = useForm({
        room_type_id: roomTypes[0]?.id || '',
        rate_plan_id: ratePlans[0]?.id || '',
        external_room_id: '',
        external_rate_id: '',
    });

    const secretForm = useForm({
        webhook_secret: '',
    });

    const pushAri = (connId) => {
        setBusyId(connId);
        router.post(
            `/channels/${connId}/push-ari`,
            { days: Number(days) },
            {
                preserveScroll: true,
                onFinish: () => setBusyId(null),
            }
        );
    };

    const inputCls =
        'w-full rounded-md border border-line-strong bg-white px-2.5 py-1.5 text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-900';

    return (
        <AppLayout title={t('channels.title')}>
            <div className="space-y-5">
                {/* Top Action Bar */}
                <div className="bg-white rounded-lg border border-line px-4 py-3 flex flex-wrap items-center justify-between gap-3 text-xs">
                    <div className="flex items-center gap-3">
                        <span className="font-medium text-zinc-800">
                            {property.name}{' '}
                            <span className="font-mono text-[11px] px-1.5 py-0.5 rounded bg-zinc-100 text-zinc-600 border border-zinc-200 ml-1">
                                {property.code}
                            </span>
                        </span>
                        <span className="text-zinc-300">|</span>
                        <label className="flex items-center gap-2 text-zinc-500">
                            <span>{t('channels_page.push_horizon')}</span>
                            <select
                                value={days}
                                onChange={(e) => setDays(e.target.value)}
                                className="rounded-md border border-line-strong bg-white px-2 py-1 text-xs font-mono text-zinc-800 focus:outline-none focus:border-zinc-900"
                            >
                                <option value={7}>{t('channels_page.days_7')}</option>
                                <option value={14}>{t('channels_page.days_14')}</option>
                                <option value={30}>{t('channels_page.days_30')}</option>
                                <option value={60}>{t('channels_page.days_60')}</option>
                            </select>
                        </label>
                    </div>
                    <button
                        type="button"
                        onClick={() => setShowChannelModal(true)}
                        className="px-3.5 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800"
                    >
                        {t('channels_page.connect')}
                    </button>
                </div>

                {/* Connected OTA Channels */}
                <div className="space-y-3">
                    <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('channels.connected')}</h2>
                    {connections.length === 0 ? (
                        <div className="bg-white rounded-lg border border-line p-8 text-center text-xs text-zinc-500">
                            {t('channels_page.none_for')} {property.code} {t('channels_page.yet_click')} <span className="font-medium text-zinc-800">{t('channels_page.connect')}</span> {t('channels_page.to_configure')}
                        </div>
                    ) : (
                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                            {connections.map((c) => (
                                <div key={c.id} className="bg-white rounded-lg border border-line p-4 space-y-3 text-xs">
                                    <div className="flex items-start justify-between gap-2">
                                        <div>
                                            <div className="flex items-center gap-2">
                                                <span className="font-semibold text-sm text-zinc-900">{c.name}</span>
                                                <span className="font-mono text-[10px] px-1.5 py-0.5 rounded bg-zinc-100 text-zinc-600 border border-zinc-200">
                                                    {c.channel_code}
                                                </span>
                                            </div>
                                            <div className="text-[11px] text-zinc-500 mt-0.5 font-mono">
                                                {t('channels_page.last_sync')} {c.last_synced_at || 'Never'} &middot; {c.room_mappings_count} {t('channels_page.mappings')}
                                            </div>
                                        </div>
                                        <div className="flex items-center gap-1.5">
                                            <span className={`px-2 py-0.5 rounded-md border font-mono text-[10px] uppercase font-medium ${
                                                c.has_webhook_secret
                                                    ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                    : 'bg-amber-50 text-amber-800 border-amber-200'
                                            }`}>
                                                {c.has_webhook_secret ? 'Secret Set' : 'No Secret'}
                                            </span>
                                            <span className={`px-2 py-0.5 rounded-md border font-mono text-[10px] uppercase font-medium ${
                                                c.is_active
                                                    ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                    : 'bg-zinc-100 text-zinc-500 border-zinc-200'
                                            }`}>
                                                {c.is_active ? 'Active' : 'Paused'}
                                            </span>
                                        </div>
                                    </div>

                                    {/* Inbound Webhook URL */}
                                    <div className="p-2.5 rounded-md bg-surface-muted border border-line-soft">
                                        <div className="text-[10px] font-semibold uppercase tracking-wider text-zinc-500">
                                            Inbound Booking Webhook (POST &middot; X-Kala-Ota-Signature / X-Kala-Ota-Secret)
                                        </div>
                                        <div className="mt-1 font-mono text-[11px] text-zinc-800 break-all select-all">
                                            {c.webhook_url}
                                        </div>
                                    </div>

                                    {/* Mappings Preview */}
                                    {c.mappings && c.mappings.length > 0 && (
                                        <div className="border border-line-soft rounded-md divide-y divide-line-soft">
                                            {c.mappings.map((m) => (
                                                <div key={m.id} className="px-2.5 py-1.5 flex items-center justify-between gap-2 text-[11px]">
                                                    <span className="font-mono text-zinc-800">
                                                        {m.room_type_code} / {m.rate_plan_code}
                                                    </span>
                                                    <span className="font-mono text-zinc-500">
                                                        &rarr; {m.external_room_id} / {m.external_rate_id}
                                                    </span>
                                                </div>
                                            ))}
                                        </div>
                                    )}

                                    {/* Card Actions */}
                                    <div className="pt-1 flex flex-wrap items-center gap-2">
                                        <button
                                            type="button"
                                            disabled={busyId === c.id}
                                            onClick={() => pushAri(c.id)}
                                            className="px-3 py-1.5 rounded-md bg-zinc-900 text-white text-xs font-medium hover:bg-zinc-800 disabled:opacity-50"
                                        >
                                            {busyId === c.id ? 'Syncing...' : `Push ${days}d ARI`}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setMappingConn(c);
                                                mapForm.setData({
                                                    room_type_id: roomTypes[0]?.id || '',
                                                    rate_plan_id: ratePlans[0]?.id || '',
                                                    external_room_id: '',
                                                    external_rate_id: '',
                                                });
                                            }}
                                            className="px-3 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50"
                                        >
                                            {t('channels_page.add_mapping')}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setSecretConn(c);
                                                secretForm.reset();
                                            }}
                                            className="px-3 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50"
                                        >
                                            {t('channels_page.rotate_secret')}
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </div>

                {/* Recent Sync Logs */}
                <div className="bg-white rounded-lg border border-line overflow-hidden">
                    <div className="px-4 py-2.5 border-b border-line-soft flex items-center justify-between">
                        <h2 className="text-xs font-semibold uppercase tracking-wider text-zinc-700">{t('channels.logs')}</h2>
                        <span className="font-mono text-[11px] text-zinc-400 tabular-nums">{logs.length} {t('channels_page.events')}</span>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-xs text-left">
                            <thead className="bg-surface-muted border-b border-line-soft text-[11px] font-medium text-zinc-500">
                                <tr>
                                    <th className="px-4 py-2.5">{t('channels_page.direction')}</th>
                                    <th className="px-4 py-2.5">{t('channels_page.external_id')}</th>
                                    <th className="px-4 py-2.5">{t('channels_page.status')}</th>
                                    <th className="px-4 py-2.5 text-right">{t('channels_page.processed_at')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-line-soft">
                                {logs.length === 0 ? (
                                    <tr>
                                        <td colSpan={4} className="px-4 py-6 text-center text-zinc-400">
                                            {t('channels_page.no_events')}
                                        </td>
                                    </tr>
                                ) : (
                                    logs.map((l) => (
                                        <tr key={l.id} className="hover:bg-surface-muted">
                                            <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-700">{l.direction}</td>
                                            <td className="px-4 py-2.5 font-mono text-[11px] text-zinc-900">{l.external_event_id || '-'}</td>
                                            <td className="px-4 py-2.5">
                                                <span className={`px-2 py-0.5 rounded-md border font-mono text-[10px] uppercase font-medium ${
                                                    l.status === 'success'
                                                        ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
                                                        : 'bg-rose-50 text-rose-800 border-rose-200'
                                                }`}>
                                                    {statusLabel('sync', l.status)}
                                                </span>
                                            </td>
                                            <td className="px-4 py-2.5 text-right font-mono text-[11px] text-zinc-500 tabular-nums">
                                                {l.processed_at}
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            {/* Modal: Add OTA Channel */}
            <Modal
                open={showChannelModal}
                onClose={() => setShowChannelModal(false)}
                title={t('channels_page.connect_title')}
                subtitle={`Configure an OTA connection for ${property.name} (${property.code}).`}
            >
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        connForm.post('/channels', {
                            onSuccess: () => {
                                connForm.reset('webhook_secret');
                                setShowChannelModal(false);
                            },
                        });
                    }}
                    className="space-y-3 text-xs"
                >
                    <FormErrors errors={connForm.errors} />
                    <div>
                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('channels_page.provider')}</label>
                        <select
                            value={connForm.data.channel_code}
                            onChange={(e) => {
                                const code = e.target.value;
                                const found = OTA_PROVIDERS.find((o) => o.code === code);
                                connForm.setData({
                                    ...connForm.data,
                                    channel_code: code,
                                    name: found ? `${found.label} Direct` : code,
                                });
                            }}
                            className={inputCls}
                        >
                            {OTA_PROVIDERS.map((o) => (
                                <option key={o.code} value={o.code}>{o.label}</option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('channels_page.display_name')}</label>
                        <input type="text" required value={connForm.data.name} onChange={(e) => connForm.setData('name', e.target.value)} className={inputCls} />
                    </div>
                    <div>
                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">
                            {t('channels_page.webhook_secret')}
                        </label>
                        <input
                            type="password"
                            autoComplete="new-password"
                            placeholder={t('channels_page.auto_ph')}
                            value={connForm.data.webhook_secret}
                            onChange={(e) => connForm.setData('webhook_secret', e.target.value)}
                            className={`${inputCls} font-mono`}
                        />
                    </div>
                    <div className="pt-2 flex justify-end gap-2">
                        <button type="button" onClick={() => setShowChannelModal(false)} className="px-3.5 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                            {t('channels_page.cancel')}
                        </button>
                        <button type="submit" disabled={connForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                            {t('channels_page.save_channel')}
                        </button>
                    </div>
                </form>
            </Modal>

            {/* Modal: Add Room/Rate Mapping */}
            <Modal
                open={!!mappingConn}
                onClose={() => setMappingConn(null)}
                title={mappingConn ? `Add Mapping ? ${mappingConn.name}` : 'Add Mapping'}
                subtitle="Map internal Room Type & Rate Plan to external OTA Room/Rate IDs."
            >
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!mappingConn) return;
                        mapForm.post(`/channels/${mappingConn.id}/mappings`, {
                            onSuccess: () => {
                                mapForm.reset('external_room_id', 'external_rate_id');
                                setMappingConn(null);
                            },
                        });
                    }}
                    className="space-y-3 text-xs"
                >
                    <FormErrors errors={mapForm.errors} />
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('channels_page.room_type')}</label>
                            <select required value={mapForm.data.room_type_id} onChange={(e) => mapForm.setData('room_type_id', e.target.value)} className={inputCls}>
                                <option value="">{t('channels_page.select_room_type')}</option>
                                {roomTypes.map((rt) => (
                                    <option key={rt.id} value={rt.id}>{rt.code} &middot; {rt.name}</option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('channels_page.rate_plan')}</label>
                            <select required value={mapForm.data.rate_plan_id} onChange={(e) => mapForm.setData('rate_plan_id', e.target.value)} className={inputCls}>
                                <option value="">{t('channels_page.select_rate_plan')}</option>
                                {ratePlans.map((rp) => (
                                    <option key={rp.id} value={rp.id}>{rp.code} &middot; {rp.name}</option>
                                ))}
                            </select>
                        </div>
                    </div>
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('channels_page.external_room')}</label>
                            <input type="text" required placeholder="e.g. BDC-RM-101" value={mapForm.data.external_room_id} onChange={(e) => mapForm.setData('external_room_id', e.target.value)} className={`${inputCls} font-mono`} />
                        </div>
                        <div>
                            <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('channels_page.external_rate')}</label>
                            <input type="text" required placeholder="e.g. BDC-RT-BAR" value={mapForm.data.external_rate_id} onChange={(e) => mapForm.setData('external_rate_id', e.target.value)} className={`${inputCls} font-mono`} />
                        </div>
                    </div>
                    <div className="pt-2 flex justify-end gap-2">
                        <button type="button" onClick={() => setMappingConn(null)} className="px-3.5 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                            {t('channels_page.cancel')}
                        </button>
                        <button type="submit" disabled={mapForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                            {t('channels_page.save_mapping')}
                        </button>
                    </div>
                </form>
            </Modal>

            {/* Modal: Rotate Webhook Secret */}
            <Modal
                open={!!secretConn}
                onClose={() => setSecretConn(null)}
                title={secretConn ? `Rotate Webhook Secret ? ${secretConn.name}` : 'Rotate Secret'}
                subtitle="Stored encrypted at rest. Used to verify X-Kala-Ota-Signature (HMAC-SHA256) or X-Kala-Ota-Secret."
            >
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!secretConn) return;
                        secretForm.post(`/channels/${secretConn.id}/webhook-secret`, {
                            onSuccess: () => {
                                secretForm.reset();
                                setSecretConn(null);
                            },
                        });
                    }}
                    className="space-y-3 text-xs"
                >
                    <FormErrors errors={secretForm.errors} />
                    <div>
                        <label className="block text-[11px] font-medium text-zinc-500 mb-1">{t('channels_page.new_secret')}</label>
                        <input
                            type="password"
                            required
                            minLength={12}
                            autoComplete="new-password"
                            placeholder={t('channels_page.secret_ph')}
                            value={secretForm.data.webhook_secret}
                            onChange={(e) => secretForm.setData('webhook_secret', e.target.value)}
                            className={`${inputCls} font-mono`}
                        />
                    </div>
                    <div className="pt-2 flex justify-end gap-2">
                        <button type="button" onClick={() => setSecretConn(null)} className="px-3.5 py-1.5 rounded-md border border-line-strong bg-white text-zinc-700 font-medium hover:bg-zinc-50">
                            {t('channels_page.cancel')}
                        </button>
                        <button type="submit" disabled={secretForm.processing} className="px-4 py-1.5 rounded-md bg-zinc-900 text-white font-medium hover:bg-zinc-800 disabled:opacity-50">
                            {t('channels_page.update_secret')}
                        </button>
                    </div>
                </form>
            </Modal>
        </AppLayout>
    );
}
