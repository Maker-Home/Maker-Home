{{--
    Cards in columns that add themselves: one on a phone, and as many as fit beside each other at the
    narrowest a card may get (--mh-card-min), so two at 1024 pixels, three at 1440 and four at 1920 in the
    admin area. Each child is an <x-card> or any card of the kit.
--}}
<div {{ $attributes->class(['mh-grid']) }}>
    {{ $slot }}
</div>
