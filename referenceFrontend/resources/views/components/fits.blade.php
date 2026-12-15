{{--
    A part of a form that stands only while a choice of that form fits it (docs/codingStandards.md, Pages;
    App\Support\Kit\Fits). The server decides how it is drawn from the choice's current value, and
    public/assets/formFits.js keeps it in step as the person changes the choice. It takes one rule:
    `when`, `name:value other`, hidden while the choice does not fit it; `filled`, the name of a field,
    hidden while that field is empty; `notZero`, the name of a number field, hidden while it holds 0 and
    shown while it is empty or holds another number; or `enabledWhen`, `name:value`, disabled while the choice does not
    fit it, for a fieldset or an option that is to be seen and not hidden. `current` is the value the form
    is drawn with, as the view fills the field: a string, a list of the values ticked for several check
    boxes, or null where none is chosen. With no rule it is drawn as it stands. `disabled` draws it disabled
    whatever the choice, as a record that may no longer change it. Inside a part of `enabledWhen`, the few
    words that say why it is disabled are <x-fits.words>, shown only while it is.

    `as` is the element drawn, a div by default; any other attribute is written on it as given, a bare one
    bare, and a class given is kept.

        <x-fits when="renewalMethods[]:program refresherProgram" :current="$methodsChosen" data-testid="renewalDays">…</x-fits>
        <x-fits as="fieldset" enabled-when="donation:0" :current="$donation ? '1' : ''">… <x-fits.words>Not for a donation.</x-fits.words></x-fits>
--}}
@props(['when' => null, 'filled' => null, 'notZero' => null, 'enabledWhen' => null, 'current' => null, 'as' => 'div', 'disabled' => false])
@use('App\Support\Kit\Fits')
@php
    $tag = in_array($as, ['div', 'span', 'p', 'section', 'fieldset', 'option', 'tr', 'td', 'th'], true) ? $as : throw new \InvalidArgumentException('<x-fits> draws no '.$as.'.');
    $marks = Fits::shownMarks($when, $current);
    if ($filled !== null) {
        $marks .= ' '.Fits::SHOWN_WHEN_FILLED.'="'.e($filled).'"'.(Fits::filled($current) ? '' : ' hidden');
    }
    if ($notZero !== null) {
        $marks .= ' '.Fits::SHOWN_WHEN_NOT_ZERO.'="'.e($notZero).'"'.(Fits::notZero($current) ? '' : ' hidden');
    }
    if ($enabledWhen !== null) {
        $marks .= ' '.Fits::ENABLED_WHEN.'="'.e($enabledWhen).'"';
    }
    if ($disabled || ($enabledWhen !== null && ! Fits::choice($enabledWhen, $current))) {
        $marks .= ' disabled';
    }
@endphp
<{{ $tag }}{!! \App\Support\Kit\WrittenAttributes::of($attributes, []) !!}{!! $marks !!}>{{ $slot }}</{{ $tag }}>
