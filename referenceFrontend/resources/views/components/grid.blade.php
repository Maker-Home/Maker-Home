{{--
    Cards in columns that add themselves: one on a phone, and as many as fit beside each other at the
    narrowest a card may get (--mh-card-min), so two at 1024 pixels, three at 1440 and four at 1920 in the
    admin area. Each child is an <x-card> or any card of the kit. `two` draws two cards side by side, each
    half the width, from the kit's medium breakpoint, whatever the narrowest a card may get, and one column
    below it: for a pair of short cards in a column narrower than two cards at their narrowest, as a record's
    section beside its aside.
--}}
@props(['two' => false])
<div {{ $attributes->class(['mh-grid', 'mh-grid--two' => $two]) }}>
    {{ $slot }}
</div>
