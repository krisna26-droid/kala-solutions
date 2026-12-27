import React from 'react';

/** Ways staff record money taken at the property; the same list as FolioEntry::PAYMENT_METHODS. */
export const PAYMENT_METHODS = ['cash', 'edc', 'transfer', 'ota'];

/** A transfer or an OTA payment is matched later with the bank statement or the payout, so it needs a reference. */
export const needsReference = (method) => method === 'transfer' || method === 'ota';

/** Placeholder of the reference field for the chosen method. */
export const referencePlaceholder = (method, t) => t(`payments.reference_ph_${needsReference(method) ? method : 'optional'}`);

/** The <option>s of a payment method select. Cash is only offered while the user's cash shift is open. */
export default function PaymentMethodOptions({ cashOpen, t }) {
    return PAYMENT_METHODS.map((method) => (
        <option key={method} value={method} disabled={method === 'cash' && !cashOpen}>
            {t(`payments.method_${method}`)}{method === 'cash' && !cashOpen ? ` (${t('payments.no_shift')})` : ''}
        </option>
    ));
}
