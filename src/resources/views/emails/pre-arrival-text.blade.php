{{ $property->name }} - Your stay is coming up

Hello {{ $reservation->primaryGuest?->first_name }},

Your stay with us is only a few days away.

Confirmation Code: {{ $reservation->confirmation_code }}
Check-in: {{ $reservation->check_in_date->toDateString() }}
Check-out: {{ $reservation->check_out_date->toDateString() }}
@if ($note)

{!! $note !!}
@endif

@include('emails.partials.stay-rules', ['property' => $property, 'rules' => $property->stayRules(), 'plain' => true])
@if ($manageUrl !== '')

Manage your booking (keep this link private): {!! $manageUrl !!}
@endif
