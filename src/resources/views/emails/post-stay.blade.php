<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Thank you for staying at {{ $property->name }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #f6f5f1; color: #18181b; padding: 24px;">
    <div style="max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #e7e5e0; border-radius: 10px; overflow: hidden;">
        <div style="background: #14171a; color: #ffffff; padding: 20px 24px;">
            <div style="font-size: 16px; font-weight: 600;">{{ $property->name }}</div>
            <div style="font-size: 12px; color: #a1a1aa; margin-top: 2px;">Thank you for your stay</div>
        </div>
        <div style="padding: 24px; font-size: 13px; line-height: 1.6;">
            <p style="margin-top: 0;">Hello <strong>{{ $reservation->primaryGuest?->first_name }}</strong>,</p>
            @if ($note)
                <div style="white-space: pre-line;">{{ $note }}</div>
            @else
                <p>Thank you for staying with us. We hope to welcome you again.</p>
            @endif
            <p style="margin-bottom: 0; font-size: 12px; color: #71717a;">Booking {{ $reservation->confirmation_code }}, {{ $reservation->check_in_date->toDateString() }} to {{ $reservation->check_out_date->toDateString() }}</p>
        </div>
    </div>
</body>
</html>
