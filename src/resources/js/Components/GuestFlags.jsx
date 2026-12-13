import React from 'react';

/** C5.2: VIP and blacklist badges next to a guest's name. */
export function GuestBadges({ guest, t }) {
    if (!guest) return null;
    return (
        <>
            {guest.is_vip && (
                <span className="inline-block px-1.5 py-0.5 rounded border border-amber-200 bg-amber-50 text-amber-800 text-[10px] font-semibold tracking-wide">
                    {t('guests.vip')}
                </span>
            )}
            {guest.is_blacklisted && (
                <span className="inline-block px-1.5 py-0.5 rounded border border-rose-200 bg-rose-50 text-rose-700 text-[10px] font-semibold tracking-wide">
                    {t('guests.blacklisted')}
                </span>
            )}
        </>
    );
}

/** C5.2: what the desk should know before serving the guest. Warns; blocks nothing. */
export function GuestAlert({ guest, t }) {
    if (!guest || (!guest.is_blacklisted && !guest.is_vip && !guest.preferences)) return null;
    return (
        <div className="space-y-2">
            {guest.is_blacklisted && (
                <div role="alert" className="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800">
                    <div className="font-semibold">{t('guests.blacklist_warning')}</div>
                    {guest.blacklist_reason && <div className="mt-0.5">{guest.blacklist_reason}</div>}
                    <div className="mt-0.5 text-[11px] text-rose-700">{t('guests.blacklist_warning_hint')}</div>
                </div>
            )}
            {(guest.is_vip || guest.preferences) && (
                <div className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                    {guest.is_vip && <div className="font-semibold">{t('guests.vip_note')}</div>}
                    {guest.preferences && (
                        <div className="mt-0.5 whitespace-pre-line"><span className="font-medium">{t('guests.preferences')}:</span> {guest.preferences}</div>
                    )}
                </div>
            )}
        </div>
    );
}
