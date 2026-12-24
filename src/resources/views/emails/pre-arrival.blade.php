<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>See you soon at {{ $property->name }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: #f6f5f1; color: #18181b; padding: 24px;">
    <div style="max-width: 560px; margin: 0 auto; background: #ffffff; border: 1px solid #e7e5e0; border-radius: 10px; overflow: hidden;">
        <div style="background: #14171a; color: #ffffff; padding: 20px 24px;">
            <div style="font-size: 16px; font-weight: 600;">{{ $property->name }}</div>
            <div style="font-size: 12px; color: #a1a1aa; margin-top: 2px;">Your stay is coming up</div>
        </div>
        <div style="padding: 24px; font-size: 13px; line-height: 1.6;">
            <p style="margin-top: 0;">Hello <strong>{{ $reservation->primaryGuest?->first_name }}</strong>,</p>
            <p>Your stay with us is only a few days away.</p>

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
            </table>

            @if ($note)
                <div style="margin: 16px 0; white-space: pre-line;">{{ $note }}</div>
            @endif

            @include('emails.partials.stay-rules', ['property' => $property, 'rules' => $property->stayRules()])

            @if ($manageUrl !== '')
                <p style="margin: 20px 0 0; font-size: 12px; color: #52525b;">
                    Need to change something? <a href="{{ $manageUrl }}" style="color: #18181b;">Manage your booking</a> (keep this link private).
                </p>
            @endif
        </div>
    </div>
</body>
</html>
