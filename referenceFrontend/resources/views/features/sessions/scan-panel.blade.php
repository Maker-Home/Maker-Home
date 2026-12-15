{{--
    The scan panel at the top of the roster: one wide main button, "Scan a code" or the page's own words
    (`label`), that opens the
    camera's view in place under it, and a line under that for the last answer. The view is the slot,
    drawn `hidden` until the panel is `open`; the button says whether it is open, and names the view it
    opens. The answer is the server's own sentence (`answer`) in one of three tones (`tone`,
    App\Enums\ScanTone): accepted, a warning or a refusal, each with its colour, its icon and its word
    read aloud first, so the colour is never the only sign. The line is a live region, there before any
    answer, so each new answer is read out; it stays as it is for the next person. `id` names the view;
    `testid` names the panel, its button, its view and its answer for the tests. Under an answer, the
    slot `offer` draws what the page offers for it, such as a button; it is part of the answer line, so a
    page that takes the line in place takes the offer with it.

    Where `form` names a form of the page by its id, the button submits that form, as the code panel's
    buttons do, and the panel has no view: for a page that reads no code with a camera.

    The panel holds no script and reads no code: the page that uses it brings the camera and what reads
    the code.

        <x-feature::sessions.scan-panel id="scan" :open="true" answer="Sample Person is checked in." :tone="\App\Enums\ScanTone::Accepted">
            The camera's view
        </x-feature::sessions.scan-panel>

        <x-feature::sessions.scan-panel id="scan" form="scanForm" />

    Classes: .mh-scan, .mh-scan__button, .mh-scan__view, .mh-scan__answer, .mh-scan__answer--accepted,
    .mh-scan__answer--warning, .mh-scan__answer--refused, .mh-scan__word.
--}}
@props(['id' => 'scan', 'open' => false, 'answer' => null, 'tone' => null, 'form' => null, 'label' => 'Scan a code', 'testid' => 'scanPanel'])
@php
    $shown = $answer !== null && $answer !== '' && $tone instanceof \App\Enums\ScanTone;
    $toneClass = $shown ? 'mh-scan__answer--'.$tone->value : null;
    $offered = $shown && isset($offer) && $offer->isNotEmpty() ? new \Illuminate\Support\HtmlString('<span class="d-block mt-2">'.$offer->toHtml().'</span>') : '';
@endphp
<div {{ $attributes->class(['mh-scan']) }} data-testid="{{ $testid }}">
    @if (is_string($form) && $form !== '')
        <x-button variant="primary" icon="qrcode" :testid="($testid).'Button'" class="w-100 mh-scan__button" form="{{ $form }}">{{ $label }}</x-button>
    @else
        <x-button variant="primary" icon="qrcode" :testid="($testid).'Button'" class="w-100 mh-scan__button" type="button" aria-controls="{{ $id }}View" aria-expanded="{{ $open ? 'true' : 'false' }}">{{ $label }}</x-button>
        <div class="mh-scan__view" id="{{ $id }}View" data-testid="{{ $testid }}View" @if (! $open) hidden @endif>{{ $slot }}</div>
    @endif
    <p class="{{ $toneClass === null ? 'mh-scan__answer' : 'mh-scan__answer '.$toneClass }}" role="status" data-testid="{{ $testid }}Answer">@if ($shown)<x-icon :name="$tone->icon()" /> <span class="mh-scan__word visually-hidden">{{ $tone->word() }}:</span> {{ $answer }}{{ $offered }}@endif</p>
</div>
