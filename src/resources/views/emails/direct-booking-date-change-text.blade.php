@php($currency = $property->currency_code ?? 'IDR')
{{ $property->name }} ({{ $property->code }}) - Booking Dates Changed

Hello {{ $reservation->primaryGuest?->first_name }},

Your booking {{ $reservation->confirmation_code }} has moved to the new dates you chose.

Previous dates: {{ $previousCheckIn }} to {{ $previousCheckOut }}
New dates: {{ $reservation->check_in_date->toDateString() }} to {{ $reservation->check_out_date->toDateString() }}
New total: {{ $currency }} {{ number_format($totalMinor) }}
Paid: {{ $currency }} {{ number_format($paidMinor) }}
@if ($payNowMinor > 0)
Deposit to pay now: {{ $currency }} {{ number_format($payNowMinor) }}
@if ($paymentUrl)
Pay the deposit: {!! $paymentUrl !!}
The rest of your stay is paid at {{ $property->name }}.
@else
{{ $property->name }} will contact you about the deposit. The rest of your stay is paid at the property.
@endif
@else
Nothing more is due now. Anything left is paid at {{ $property->name }}.
@endif
@if ($freeUntil)
Free cancellation is now possible until {{ $freeUntil }}.
@endif
@if ($manageUrl !== '')

View your booking (keep this link private): {!! $manageUrl !!}
@endif
