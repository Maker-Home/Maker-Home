{{--
    The kit's alert (docs/codingStandards.md, Pages): a message that stands in a box on the page. A view
    writes it, never the markup. <x-refusal> stays the refusal, and <x-notices> the page's notice. `tone` is
    its colour, a case of App\Enums\Tone or its value, one colour for one meaning. `title` is a heading drawn
    over the words, and `icon` names an icon of the kit drawn before them. Its role is the one its view
    gives, or else the tone's (App\Enums\Tone::alertRole()): `alert` for a fault, `status` for the rest. Any
    other attribute is written on the element as given, a bare one bare, and a class given is added after
    its own.

        <x-alert tone="warning" icon="alert-triangle" title="Double booking" data-testid="doubleBooking">…</x-alert>
--}}
@props(['tone' => \App\Enums\Tone::Info, 'title' => null, 'icon' => null])
@php
    $shade = $tone instanceof \App\Enums\Tone ? $tone : \App\Enums\Tone::from($tone);
    $marks = '';
    foreach ($attributes->except(['class', 'role'])->getAttributes() as $key => $given) {
        if ($given !== false && $given !== null) {
            $marks .= ' '.$key.($given === true ? '' : '="'.trim((string) $given).'"');
        }
    }
@endphp
@if ($icon === null && $title === null)
<div class="{{ trim('alert '.$shade->alertColour().' '.$attributes->get('class', '')) }}" role="{{ $attributes->get('role', $shade->alertRole()) }}"{!! $marks !!}>{{ $slot }}</div>
@else
<div class="{{ trim('alert '.$shade->alertColour().' '.$attributes->get('class', '')) }}" role="{{ $attributes->get('role', $shade->alertRole()) }}"{!! $marks !!}>
    @if ($icon !== null)
    <div class="d-flex">
        <div class="me-2">
            <x-icon :name="$icon" />
        </div>
        <div>
    @endif
    @if ($title !== null)
            <h2 class="alert-title h4">{{ $title }}</h2>
    @endif
            {{ $slot }}
    @if ($icon !== null)
        </div>
    </div>
    @endif
</div>
@endif