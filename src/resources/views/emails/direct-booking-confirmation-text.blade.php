{{ $property->name }} ({{ $property->code }}) - Booking Confirmation

Confirmation Code: {{ $reservation->confirmation_code }}
Guest: {{ trim(($reservation->primaryGuest?->first_name ?? '') . ' ' . ($reservation->primaryGuest?->last_name ?? '')) }}
Check-in: {{ $reservation->check_in_date->toDateString() }}
Check-out: {{ $reservation->check_out_date->toDateString() }}
Total (incl. taxes): {{ $property->currency_code ?? 'IDR' }} {{ number_format($totalMinor) }}

@if ($payment && $payment->checkout_url)
Payment Link: {{ $payment->checkout_url }}
@endif
@if ($confirmationUrl !== '')
Confirmation Page: {{ $confirmationUrl }}
@endif
