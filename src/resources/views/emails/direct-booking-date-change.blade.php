@php($currency = $property->currency_code ?? 'IDR')
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>New Dates for Booking {{ $reservation->confirmation_code }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #f6f5f1; color: #18181b; padding: 24px;">
    <div style="max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #e7e5e0; border-radius: 10px; overflow: hidden;">
        <div style="background: #14171a; color: #ffffff; padding: 20px 24px;">
            <div style="font-size: 16px; font-weight: 600;">{{ $property->name }} ({{ $property->code }})</div>
            <div style="font-size: 12px; color: #a1a1aa; margin-top: 2px;">Booking Dates Changed</div>
        </div>
        <div style="padding: 24px; font-size: 13px; line-height: 1.6;">
            <p style="margin-top: 0;">Hello <strong>{{ $reservation->primaryGuest?->first_name }}</strong>,</p>
            <p>Your booking <strong style="font-family: monospace;">{{ $reservation->confirmation_code }}</strong> has moved to the new dates you chose.</p>

            <table style="width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 12px;">
                <tr>
                    <td style="padding: 6px 0; color: #71717a;">Previous dates</td>
                    <td style="padding: 6px 0; font-family: monospace; text-align: right; color: #71717a; text-decoration: line-through;">{{ $previousCheckIn }} to {{ $previousCheckOut }}</td>
                </tr>
                <tr>
                    <td style="padding: 6px 0; font-weight: 600;">New dates</td>
                    <td style="padding: 6px 0; font-family: monospace; font-weight: 700; text-align: right;">{{ $reservation->check_in_date->toDateString() }} to {{ $reservation->check_out_date->toDateString() }}</td>
                </tr>
                <tr>
                    <td style="padding: 6px 0; color: #71717a; border-top: 1px solid #eceae4;">New total</td>
                    <td style="padding: 6px 0; font-family: monospace; text-align: right; border-top: 1px solid #eceae4;">{{ $currency }} {{ number_format($totalMinor) }}</td>
                </tr>
                <tr>
                    <td style="padding: 6px 0; color: #71717a;">Paid</td>
                    <td style="padding: 6px 0; font-family: monospace; text-align: right;">{{ $currency }} {{ number_format($paidMinor) }}</td>
                </tr>
                @if ($payNowMinor > 0)
                    <tr>
                        <td style="padding: 8px 0; font-weight: 600; border-top: 1px solid #eceae4;">Deposit to pay now</td>
                        <td style="padding: 8px 0; font-family: monospace; font-weight: 700; text-align: right; border-top: 1px solid #eceae4;">{{ $currency }} {{ number_format($payNowMinor) }}</td>
                    </tr>
                @endif
            </table>

            @if ($payNowMinor > 0 && $paymentUrl)
                <p style="text-align: center; margin: 20px 0;">
                    <a href="{{ $paymentUrl }}" style="display: inline-block; background: #14171a; color: #ffffff; padding: 10px 20px; border-radius: 6px; text-decoration: none; font-weight: 600; font-size: 13px;">Pay the deposit</a>
                </p>
                <p style="font-size: 12px; color: #52525b;">The rest of your stay is paid at {{ $property->name }}.</p>
            @elseif ($payNowMinor > 0)
                <p style="font-size: 12px; color: #52525b;">{{ $property->name }} will contact you about the deposit. The rest of your stay is paid at the property.</p>
            @else
                <p style="font-size: 12px; color: #52525b;">Nothing more is due now. Anything left is paid at {{ $property->name }}.</p>
            @endif

            @if ($freeUntil)
                <p style="font-size: 12px; color: #52525b;">Free cancellation is now possible until {{ $freeUntil }}.</p>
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
