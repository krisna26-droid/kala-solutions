@php($currency = $property->currency_code ?? 'IDR')
{{ $property->name }} ({{ $property->code }}) - Booking Cancellation

Hello {{ $reservation->primaryGuest?->first_name }},

Your booking {{ $reservation->confirmation_code }} for {{ $reservation->check_in_date->toDateString() }} to {{ $reservation->check_out_date->toDateString() }} has been cancelled as you requested.

Cancellation fee: {{ $feeMinor > 0 ? $currency . ' ' . number_format($feeMinor) : 'Free' }}
Paid: {{ $currency }} {{ number_format($paidMinor) }}
@if ($refundDueMinor > 0)
To be refunded to you: {{ $currency }} {{ number_format($refundDueMinor) }}
{{ $property->name }} will return this amount to you. Refunds are handled by the property, usually to the method you paid with.
@elseif ($owedMinor > 0)
Fee still to be paid: {{ $currency }} {{ number_format($owedMinor) }}
Under the cancellation terms of your booking, {{ $property->name }} will contact you about the remaining fee.
@endif
@if ($manageUrl !== '')

View your booking (keep this link private): {!! $manageUrl !!}
@endif
