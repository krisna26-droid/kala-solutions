import React, { useEffect, useState } from 'react';
import { usePage } from '@inertiajs/react';
import CloseButton from './CloseButton';

/** Success and error messages of the last request. Without a `flash` prop it reads the page's shared flash. */
export default function FlashBanner({ flash: flashProp }) {
    const pageFlash = usePage().props.flash;
    const flash = flashProp ?? pageFlash;
    const [dismissedSuccess, setDismissedSuccess] = useState(null);
    const [dismissedError, setDismissedError] = useState(null);

    useEffect(() => {
        setDismissedSuccess(null);
    }, [flash?.success]);

    useEffect(() => {
        setDismissedError(null);
    }, [flash?.error]);

    const showSuccess = Boolean(flash?.success && dismissedSuccess !== flash.success);
    const showError = Boolean(flash?.error && dismissedError !== flash.error);

    if (!showSuccess && !showError) return null;

    return (
        <div className="space-y-2 mb-5">
            {showSuccess && (
                <div className="px-4 py-2 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-900 text-xs font-medium flex items-center justify-between gap-3">
                    <div className="flex items-center gap-2 min-w-0">
                        <span className="w-1.5 h-1.5 rounded-full bg-emerald-600 shrink-0" />
                        <span>{flash.success}</span>
                    </div>
                    <CloseButton
                        onClick={() => setDismissedSuccess(flash.success)}
                        className="text-emerald-700 hover:text-emerald-950 hover:bg-emerald-100"
                    />
                </div>
            )}
            {showError && (
                <div className="px-4 py-2 rounded-lg bg-rose-50 border border-rose-200 text-rose-900 text-xs font-medium flex items-center justify-between gap-3">
                    <div className="flex items-center gap-2 min-w-0">
                        <span className="w-1.5 h-1.5 rounded-full bg-rose-600 shrink-0" />
                        <span>{flash.error}</span>
                    </div>
                    <CloseButton
                        onClick={() => setDismissedError(flash.error)}
                        className="text-rose-700 hover:text-rose-950 hover:bg-rose-100"
                    />
                </div>
            )}
        </div>
    );
}
