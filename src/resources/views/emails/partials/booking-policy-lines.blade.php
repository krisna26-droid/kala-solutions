@php
    $describe = function (?string $type, $percent): string {
        return match ($type) {
            'first_night' => 'first night',
            'percent' => ((int) $percent) . '% of the stay',
            'full_stay' => 'full stay',
            default => 'no charge',
        };
    };
    $lines = array_values(array_filter([
        $policy['description'] ?? null,
        ($policy['free_cancellation_days'] ?? null) === null
            ? 'Non-refundable.'
            : 'Free cancellation until ' . (int) $policy['free_cancellation_days'] . ' day(s) before arrival.',
        'Late cancellation: ' . $describe($policy['cancellation_penalty_type'] ?? null, $policy['cancellation_penalty_percent'] ?? null) . '.',
        'No-show: ' . $describe($policy['no_show_penalty_type'] ?? null, $policy['no_show_penalty_percent'] ?? null) . '.',
    ]));
@endphp
@if (! empty($plain))
@foreach ($lines as $line)
{{ $line }}
@endforeach
@else
@foreach ($lines as $line)
<div style="color: #52525b;">{{ $line }}</div>
@endforeach
@endif
