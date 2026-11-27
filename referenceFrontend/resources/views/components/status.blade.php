{{--
    The kit's status (docs/codingStandards.md, Pages): a badge that says how a thing stands (Active,
    Canceled, Paid). A view writes it, never the markup. Its words are the slot. `tone` is its colour, a
    case of App\Enums\Tone or its value, one colour for one meaning: where a record's status is turned into
    words in several views, the record's words class gives its tone beside its words. Any other attribute
    is written on the element as given, a bare one bare, and a class given is added after its own.

        <x-status :tone="ItemWords::stateTone($holding->state)" data-testid="recurringState">{{ ItemWords::state($holding->state) }}</x-status>
--}}
@props(['tone' => \App\Enums\Tone::Neutral])
@php
    $shade = $tone instanceof \App\Enums\Tone ? $tone : \App\Enums\Tone::from($tone);
    $marks = '';
    foreach ($attributes->except(['class'])->getAttributes() as $key => $given) {
        if ($given !== false && $given !== null) {
            $marks .= ' '.$key.($given === true ? '' : '="'.trim((string) $given).'"');
        }
    }
@endphp
<span class="{{ trim('badge '.$shade->statusColour().' '.$attributes->get('class', '')) }}"{!! $marks !!}>{{ $slot }}</span>