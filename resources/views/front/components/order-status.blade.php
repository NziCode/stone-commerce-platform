@php
    $tone = match ($record->status) {
        'paid', 'confirmed', 'delivered' => 'ok',
        'pending', 'processing' => 'warn',
        'failed', 'cancelled' => 'bad',
        'shipped' => 'info',
        default => 'neu',
    };
@endphp
<span class="order-status order-status-{{ $tone }}">{{ $record->status_label }}</span>
