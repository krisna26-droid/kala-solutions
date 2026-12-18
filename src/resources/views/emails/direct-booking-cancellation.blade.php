@php($currency = $property->currency_code ?? 'IDR')
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Booking Cancelled {{ $reservation->confirmation_code }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #f6f5f1; color: #18181b; padding: 24px;">
    <div style="max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #e7e5e0; border-radius: 10px; overflow: hidden;">
        <div style="background: #14171a; color: #ffffff; padding: 20px 24px;">
            <div style="font-size: 16px; font-weight: 600;">{{ $property->name }} ({{ $property->code }})</div>
            <div style="font-size: 12px; color: #a1a1aa; margin-top: 2px;">Booking Cancellation</div>
        </div>
        <div style="padding: 24px; font-size: 13px; line-height: 1.6;">
            <p style="margin-top: 0;">Hello <strong>{{ $reservation->primaryGuest?->first_name }}</strong>,</p>
            <p>Your booking <strong style="font-family: monospace;">{{ $reservation->confirmation_code }}</strong> for {{ $reservation->check_in_date->toDateString() }} to {{ $reservation->check_out_date->toDateString() }} has been cancelled as you requested.</p>

            <table style="width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 12px;">
                <tr>
                    <td style="padding: 6px 0; color: #71717a;">Cancellation fee</td>
                    <td style="padding: 6px 0; font-family: monospace; text-align: right;">
                        {{ $feeMinor > 0 ? $currency . ' ' . number_format($feeMinor) : 'Free' }}
                    </td>
                </tr>
                <tr>
                    <td style="padding: 6px 0; color: #71717a;">Paid</td>
                    <td style="padding: 6px 0; font-family: monospace; text-align: right;">{{ $currency }} {{ number_format($paidMinor) }}</td>
                </tr>
                @if ($refundDueMinor > 0)
                    <tr>
                        <td style="padding: 8px 0; font-weight: 600; border-top: 1px solid #eceae4;">To be refunded to you</td>
                        <td style="padding: 8px 0; font-family: monospace; font-weight: 700; text-align: right; border-top: 1px solid #eceae4;">{{ $currency }} {{ number_format($refundDueMinor) }}</td>
                    </tr>
                @elseif ($owedMinor > 0)
                    <tr>
                        <td style="padding: 8px 0; font-weight: 600; border-top: 1px solid #eceae4;">Fee still to be paid</td>
                        <td style="padding: 8px 0; font-family: monospace; font-weight: 700; text-align: right; border-top: 1px solid #eceae4;">{{ $currency }} {{ number_format($owedMinor) }}</td>
                    </tr>
                @endif
            </table>

            @if ($refundDueMinor > 0)
                <p style="font-size: 12px; color: #52525b;">{{ $property->name }} will return this amount to you. Refunds are handled by the property, usually to the method you paid with.</p>
            @elseif ($owedMinor > 0)
                <p style="font-size: 12px; color: #52525b;">Under the cancellation terms of your booking, {{ $property->name }} will contact you about the remaining fee.</p>
            @endif

            @if ($manageUrl !== '')
                <p style="font-size: 12px; color: #52525b;">
                    <a href="{{ $manageUrl }}" style="color: #18181b; font-weight: 600;">View your booking</a>
                    &middot; This link is personal to you; please do not share it.
                </p>
            @endif
        </div>
    </div>
</body>
</html>
