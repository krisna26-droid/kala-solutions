@php
    $currency = $property->currency_code ?? 'IDR';
    $lateLine = null;
    if ($rules['late_check_out_until'] !== null) {
        $lateLine = 'Late check-out until ' . $rules['late_check_out_until'] . ': ' . match (true) {
            $rules['late_check_out_fee_minor'] === null => 'on request',
            $rules['late_check_out_fee_minor'] === 0 => 'free of charge',
            default => $currency . ' ' . number_format($rules['late_check_out_fee_minor']),
        };
    }
    $lines = array_values(array_filter([
        'Check-in from ' . $rules['check_in_time'] . ' (local time)',
        'Check-out by ' . $rules['check_out_time'],
        $lateLine,
        'Children: ' . ($rules['children_allowed'] ? 'welcome' : 'not allowed'),
        'Pets: ' . ($rules['pets_allowed'] ? 'allowed' : 'not allowed'),
    ]));
@endphp
@if (! empty($plain))
Stay rules
@foreach ($lines as $line)
{{ $line }}
@endforeach
@if ($rules['house_rules'])
{!! $rules['house_rules'] !!}
@endif
@else
<div style="margin: 16px 0; padding: 12px 14px; background: #fafaf8; border: 1px solid #eceae4; border-radius: 8px; font-size: 12px;">
    <div style="font-weight: 600; margin-bottom: 4px;">Stay rules</div>
@foreach ($lines as $line)
    <div style="color: #52525b;">{{ $line }}</div>
@endforeach
@if ($rules['house_rules'])
    <div style="color: #52525b; margin-top: 6px; white-space: pre-line;">{{ $rules['house_rules'] }}</div>
@endif
</div>
@endif
