{{--
    The kit's button (docs/codingStandards.md, Pages): a view writes it, never the markup. Its words are
    the slot, the word of the button table. `variant` is its look, a case of App\Enums\ButtonVariant or its
    value: primary for the one main act of a form or a head, secondary, the default, for any other, and
    danger only inside a confirm, link for an act of text weight inside a sentence or a row, and soft for
    the buttons of the list bar and its pills. `small` draws the button of a row or a card's head.

    With `href` it is a link that looks as a button; without, a button, which sends its form unless a
    `type` is given ("button" for one that only opens or closes something), with `name` and `value` as the
    pair it sends. `icon` names an icon of the kit drawn before the words. `of` is words only a screen
    reader hears after the slot, which say what the button acts on where a row or a list holds several
    alike ("picture 2"). `modal` marks a link that opens its form's own page in the modal
    (data-mh-modal, public/assets/modal.js), and `target` names the parts of the page its answer redraws
    (data-mh-target, public/assets/parts.js). `new-tab` opens a link in a new tab, with
    `target="_blank"` and `rel="noopener noreferrer"`, as a link to another site is drawn
    (App\Support\Kit\ExternalLink). `shows-only` marks a button whose press only shows something
    and writes nothing, as Preview does (data-mh-shows-only): sent in place, it goes without its form's
    idempotency key, and its form can be sent again once its parts are drawn. A button that saves, sends,
    charges or makes anything is never marked so. `testid` names it for the tests, in both states below. Any
    other attribute is written on the element as given, a bare one bare, and a class given is added to its
    own.

    `operation`, `also`, `relationships` and `when` are those of <x-permitted-action>, which this is drawn
    inside: where the person may not make the call the button makes, or the page's own condition does not
    hold, it is drawn disabled with the kit's one sentence in its place, never left out.

    `shownWhen` is the rule of a choice of its form it stands only while, and `current` that choice's
    value as the form is drawn, as <x-fits> takes them: the button is drawn hidden where they do not fit,
    in either state, and public/assets/formFits.js keeps it in step.

        <x-button variant="primary" :href="route('admin.invoices.create', ['personId' => $person->id])" modal target="accountHead" operation="raiseInvoice" testid="raiseInvoice">Create an invoice</x-button>
--}}
@props(['variant' => \App\Enums\ButtonVariant::Secondary, 'small' => false, 'href' => null, 'name' => null, 'value' => null, 'icon' => null, 'of' => null, 'modal' => false, 'target' => null, 'newTab' => false, 'showsOnly' => false, 'testid' => null, 'operation' => null, 'also' => null, 'relationships' => [], 'when' => true, 'shownWhen' => null, 'current' => null])
@php
    $look = $variant instanceof \App\Enums\ButtonVariant ? $variant : \App\Enums\ButtonVariant::from($variant);
    $classes = $attributes->class(['btn', $look->colour(), 'btn-sm' => $small])->get('class');
    $marks = ($name !== null ? ' name="'.e($name).'"' : '')
        .($value !== null ? ' value="'.e($value).'"' : '')
        .($modal ? ' data-mh-modal' : '')
        .($showsOnly ? ' data-mh-shows-only' : '')
        .($newTab && $href !== null ? ' target="_blank" rel="noopener noreferrer"' : '');
    foreach ($attributes->except(['class', 'type'])->getAttributes() as $key => $given) {
        if ($given !== false && $given !== null) {
            $marks .= ' '.$key.($given === true ? '' : '="'.str_replace('"', '\\"', trim((string) $given)).'"');
        }
    }
    $marks .= ($target !== null ? ' data-mh-target="'.e($target).'"' : '')
        .($testid !== null ? ' data-testid="'.e($testid).'"' : '')
        .\App\Support\Kit\Fits::shownMarks($shownWhen, $current);
@endphp
<x-permitted-action :operation="$operation" :also="$also" :relationships="$relationships" :when="$when" :label="trim(strip_tags((string) $slot))" :testid="$testid" :small="$small" :shown-when="$shownWhen" :current="$current">
@if ($href !== null)
<a class="{{ $classes }}" href="{{ $href }}"{!! $marks !!}>@if ($icon !== null)<x-icon :name="$icon" /> @endif{{ $slot }}@if ($of !== null)<span class="visually-hidden"> {{ $of }}</span>@endif</a>
@else
<button type="{{ $attributes->get('type', 'submit') }}" class="{{ $classes }}"{!! $marks !!}>@if ($icon !== null)<x-icon :name="$icon" /> @endif{{ $slot }}@if ($of !== null)<span class="visually-hidden"> {{ $of }}</span>@endif</button>
@endif
</x-permitted-action>
