{{--
    One line of the kit's dropdown button (<x-dropdown>), its words the slot. With `href` it is a link:
    `modal` marks one that opens its form's own page in the modal (data-mh-modal, public/assets/modal.js),
    `target` names the parts of the page its answer redraws (data-mh-target, public/assets/parts.js), and
    `current` marks the one chosen (aria-current), which the list ticks. A link to a page of its own
    carries data-mh-page, given as any other attribute. Without `href` it is a button that sends the form
    it stands in, with `name` and `value` as the pair it sends, unless a `type` is given ("button" for one
    that a script acts on). `icon` names an icon of the kit drawn before the words, and `testid` names it
    for the tests, in both states below. `tone` danger draws its words in the kit's danger colour, as a
    confirm's line of a danger act is (<x-confirm-action item>), for an act whose form asks before it is
    done, as closing a case. Any other attribute is written on the element as given, and a
    class given is added to its own.

    `operation`, `also`, `relationships`, `when` and `words` are those of <x-permitted-action>, which this
    is drawn inside: where the person may not use it, it is drawn disabled in the list, muted, with the
    kit's sentence as a second, small line under its words, never left out. `disabled` draws a line that
    applies only later, as Discard changes before a change, which a script makes usable: a link marked
    aria-disabled and out of the order of Tab, or a button disabled.

        <x-dropdown.item :href="$duplicate" modal :target="$parts" operation="createSession" testid="duplicate">Duplicate</x-dropdown.item>
--}}
@props(['href' => null, 'target' => null, 'modal' => false, 'current' => false, 'name' => null, 'value' => null, 'icon' => null, 'testid' => null, 'disabled' => false, 'operation' => null, 'also' => null, 'relationships' => [], 'when' => true, 'words' => \App\Support\Kit\NoPermission::WORDS, 'tone' => null])
@php
    $classes = $attributes->class(['dropdown-item', 'active' => $current, 'text-danger' => $tone === 'danger'])->get('class');
    $marks = ($modal ? ' data-mh-modal' : '').($target !== null ? ' data-mh-target="'.e($target).'"' : '');
    $marks .= \App\Support\Kit\WrittenAttributes::of($attributes, ['class', 'type']);
    $marks .= ($current ? ' aria-current="true"' : '')
        .($testid !== null ? ' data-testid="'.e($testid).'"' : '');
    $sends = ($name !== null ? ' name="'.e($name).'"' : '').($value !== null ? ' value="'.e($value).'"' : '').($disabled ? ' disabled' : '');
@endphp
<x-permitted-action item :operation="$operation" :also="$also" :relationships="$relationships" :when="$when" :words="$words" :label="trim(strip_tags((string) $slot))" :testid="$testid">
@if ($href !== null)
<a class="{{ $classes }}" href="{{ $href }}"{!! $marks !!}@if ($disabled) aria-disabled="true" tabindex="-1"@endif>@if ($icon !== null)<x-icon :name="$icon" /> @endif{{ $slot }}</a>
@else
<button type="{{ $attributes->get('type', 'submit') }}" class="{{ $classes }}"{!! $marks !!}{!! $sends !!}>@if ($icon !== null)<x-icon :name="$icon" /> @endif{{ $slot }}</button>
@endif
</x-permitted-action>
