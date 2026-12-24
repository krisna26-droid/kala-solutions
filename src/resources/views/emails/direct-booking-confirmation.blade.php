<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Booking Confirmation {{ $reservation->confirmation_code }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #f6f5f1; color: #18181b; padding: 24px;">
    <div style="max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #e7e5e0; border-radius: 10px; overflow: hidden;">
        <div style="background: #14171a; color: #ffffff; padding: 20px 24px;">
            <div style="font-size: 16px; font-weight: 600;">{{ $property->name }} ({{ $property->code }})</div>
            <div style="font-size: 12px; color: #a1a1aa; margin-top: 2px;">Reservation Confirmation</div>
        </div>
        <div style="padding: 24px; font-size: 13px; line-height: 1.6;">
            <p style="margin-top: 0;">Hello <strong>{{ $reservation->primaryGuest?->first_name }}</strong>,</p>
            <p>Your reservation has been confirmed. Here are your stay details:</p>

            <table style="width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 12px;">
                <tr>
                    <td style="padding: 6px 0; color: #71717a;">Confirmation Code</td>
                    <td style="padding: 6px 0; font-family: monospace; font-weight: 700; text-align: right;">{{ $reservation->confirmation_code }}</td>
                </tr>
                <tr>
                    <td style="padding: 6px 0; color: #71717a;">Check-in</td>
                    <td style="padding: 6px 0; font-family: monospace; text-align: right;">{{ $reservation->check_in_date->toDateString() }}</td>
                </tr>
                <tr>
                    <td style="padding: 6px 0; color: #71717a;">Check-out</td>
                    <td style="padding: 6px 0; font-family: monospace; text-align: right;">{{ $reservation->check_out_date->toDateString() }}</td>
                </tr>
                <tr>
                    <td style="padding: 8px 0; color: #18181b; font-weight: 600; border-top: 1px solid #eceae4;">Total (incl. taxes)</td>
                    <td style="padding: 8px 0; font-family: monospace; font-weight: 700; text-align: right; border-top: 1px solid #eceae4;">
                        {{ $property->currency_code ?? 'IDR' }} {{ number_format($totalMinor) }}
                    </td>
                </tr>
                @if (($paidMinor ?? 0) > 0)
                <tr>
                    <td style="padding: 6px 0; color: #71717a;">Paid so far</td>
                    <td style="padding: 6px 0; font-family: monospace; text-align: right;">{{ $property->currency_code ?? 'IDR' }} {{ number_format($paidMinor) }}</td>
                </tr>
                @endif
                <tr>
                    <td style="padding: 6px 0; color: #71717a;">{{ $depositMinor > 0 ? 'Due now' : 'Payment' }}</td>
                    <td style="padding: 6px 0; font-family: monospace; text-align: right;">
                        @if ($depositMinor > 0)
                            {{ $property->currency_code ?? 'IDR' }} {{ number_format($depositMinor) }}
                        @elseif (($paidMinor ?? 0) >= $totalMinor && $totalMinor > 0)
                            Paid in full
                        @elseif (($paidMinor ?? 0) > 0)
                            Balance of {{ $property->currency_code ?? 'IDR' }} {{ number_format($totalMinor - $paidMinor) }} at the property
                        @else
                            Pay at the property
                        @endif
                    </td>
                </tr>
            </table>

            @if ($policy)
                <div style="margin: 16px 0; padding: 12px 14px; background: #fafaf8; border: 1px solid #eceae4; border-radius: 8px; font-size: 12px;">
                    <div style="font-weight: 600; margin-bottom: 4px;">Cancellation policy: {{ $policy['name'] ?? '' }}</div>
                    @include('emails.partials.booking-policy-lines', ['policy' => $policy])
                </div>
            @endif

            @include('emails.partials.stay-rules', ['property' => $property, 'rules' => $property->stayRules()])

            @if ($payment && $payment->checkout_url)
                <p style="margin: 20px 0;">
                    <a href="{{ $payment->checkout_url }}" style="display: inline-block; background: #18181b; color: #ffffff; text-decoration: none; padding: 10px 18px; border-radius: 6px; font-weight: 600; font-size: 12px;">
                        Complete Payment via {{ strtoupper($payment->provider) }}
                    </a>
                </p>
            @endif

            @if ($confirmationUrl !== '')
                <p style="font-size: 12px; color: #52525b;">
                    View live booking &amp; payment status: <a href="{{ $confirmationUrl }}" style="color: #18181b;">{{ $confirmationUrl }}</a>
                </p>
            @endif

            @if ($manageUrl !== '')
                <p style="font-size: 12px; color: #52525b;">
                    <a href="{{ $manageUrl }}" style="color: #18181b; font-weight: 600;">Manage your booking</a>
                    &middot; This link is personal to you; please do not share it.
                </p>
            @endif
        </div>
    </div>
</body>
</html>
