import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';

/**
 * Subscribes to Laravel Reverb private channel:
 *   tenant.{tenantId}.property.{propertyId}.tape-chart
 * Falls back gracefully to 'standby' if window.Echo is not initialized yet.
 */
export function useTapeChartRealtime(tenantId, propertyId) {
    const [status, setStatus] = useState('standby'); // connected | standby
    const [lastEvent, setLastEvent] = useState(null);

    useEffect(() => {
        if (!tenantId || !propertyId || typeof window === 'undefined' || !window.Echo) {
            setStatus('standby');
            return undefined;
        }

        const channelName = `tenant.${tenantId}.property.${propertyId}.tape-chart`;
        const channel = window.Echo.private(channelName);

        channel.listen('.tape-chart.updated', (payload) => {
            setLastEvent(payload);
            router.reload({
                only: ['matrix', 'openTickets', 'recentPayments', 'channels'],
                preserveScroll: true,
                preserveState: true,
            });
        });

        setStatus('connected');

        return () => {
            try {
                window.Echo.leave(channelName);
            } catch (_) {
                // Ignore disconnect race on unmount
            }
        };
    }, [tenantId, propertyId]);

    return { status, lastEvent };
}
