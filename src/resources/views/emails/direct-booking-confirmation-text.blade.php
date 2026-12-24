{{ $property->name }} ({{ $property->code }}) - Booking Confirmation

Confirmation Code: {{ $reservation->confirmation_code }}
Guest: {{ trim(($reservation->primaryGuest?->first_name ?? '') . ' ' . ($reservation->primaryGuest?->last_name ?? '')) }}
Check-in: {{ $reservation->check_in_date->toDateString() }}
Check-out: {{ $reservation->check_out_date->toDateString() }}
Total (incl. taxes): {{ $property->currency_code ?? 'IDR' }} {{ number_format($totalMinor) }}
@if (($paidMinor ?? 0) > 0)
Paid so far: {{ $property->currency_code ?? 'IDR' }} {{ number_format($paidMinor) }}
@endif
@if ($depositMinor > 0)
Due now: {{ $property->currency_code ?? 'IDR' }} {{ number_format($depositMinor) }}
@elseif (($paidMinor ?? 0) >= $totalMinor && $totalMinor > 0)
Payment: paid in full
@elseif (($paidMinor ?? 0) > 0)
Payment: balance of {{ $property->currency_code ?? 'IDR' }} {{ number_format($totalMinor - $paidMinor) }} at the property
@else
Payment: pay at the property
@endif
@if ($policy)

Cancellation policy: {{ $policy['name'] ?? '' }}
@include('emails.partials.booking-policy-lines', ['policy' => $policy, 'plain' => true])
@endif

@include('emails.partials.stay-rules', ['property' => $property, 'rules' => $property->stayRules(), 'plain' => true])

@if ($payment && $payment->checkout_url)
Payment Link: {!! $payment->checkout_url !!}
@endif
@if ($confirmationUrl !== '')
Confirmation Page: {!! $confirmationUrl !!}
@endif
@if ($manageUrl !== '')
Manage your booking (keep this link private): {!! $manageUrl !!}
@endif
