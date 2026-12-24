{{ $property->name }} - Thank you for your stay

Hello {{ $reservation->primaryGuest?->first_name }},

@if ($note)
{!! $note !!}
@else
Thank you for staying with us. We hope to welcome you again.
@endif

Booking {{ $reservation->confirmation_code }}, {{ $reservation->check_in_date->toDateString() }} to {{ $reservation->check_out_date->toDateString() }}
