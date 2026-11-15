{{--
    A standing as a badge with its label, its colour saying whether it needs attention: $standing is the
    client's Standing, or the text of one a newer server sends that this frontend does not know, which
    reads as its words in grey. The labels are the ones the list of people offers as its filter.
--}}
@php
    $value = $standing instanceof \BackedEnum ? (string) $standing->value : $standing;
    $label = match ($value) {
        'pending' => 'Not started',
        'good' => 'Good standing',
        'grace' => 'Payment late (grace period)',
        'lapsed', 'paused', 'suspended', 'ended' => ucfirst($value),
        default => \App\Support\Admin\Words::of($value),
    };
    $tone = match ($value) {
        'good' => 'bg-success-lt',
        'grace', 'pending', 'paused' => 'bg-warning-lt',
        'lapsed', 'suspended' => 'bg-danger-lt',
        default => 'bg-secondary-lt',
    };
@endphp
<span class="badge {{ $tone }}" data-testid="standingBadge">{{ $label }}</span>
