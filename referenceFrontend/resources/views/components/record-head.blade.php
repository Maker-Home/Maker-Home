{{--
    The head of a record's page that is its form (a course's page, admin/courses/show.blade.php): it stays
    in view under the site's top bar while the page scrolls. It holds the way back to the list and
    stepping through it (`steps`, <x-stepping>, the page's one way back), the record's title (`title`, the
    page's h1, under the row of buttons, with `line` beside it for a status where the record has one, which a narrow screen draws as a mark pressed to read it), and on the right of the row More and Save. More is the kit's menu
    that drops down (a <details> element, which public/assets/menu.js closes on Escape or a press
    elsewhere) and holds the page's acts on the whole record (`actions`, a slot: Delete), each drawn
    disabled with the kit's words where the person may not use it. Under the row stand the links to the
    page's sections (`sections`, each id => its words), one line that scrolls sideways where it does not
    fit, never two.

    On a wide screen, from the kit's small breakpoint, the row is the stepping, the title, then
    "Unsaved changes", Discard, More and Save. Below it the head is two rows above the links: the stepping
    (Back as its arrow alone, its word for a screen reader), with More and Save at the right; then the
    title on one line, cut short with an ellipsis, and its status. Discard is then "Discard changes" in More,
    drawn disabled until a field changes, and "Unsaved changes" is heard by a screen reader alone, the dots
    of the links and Save saying it to the eye. More is drawn where it holds an act at that width: on a
    narrow screen Discard changes alone is one.

    `form` is the id of the page's form, which Save sends (the button's form attribute: Save stands outside
    the form, so it stays in view); null draws neither Save nor Discard. `saveWhyOff` is the kit's few
    words where the person may change nothing of the record: Save is then drawn disabled with them
    (<x-permitted-action>), and Discard, which applies only once a field changes, is not drawn.
    `discard` is the page's own address, which Discard reads again to put every field back as the record
    stands (`redraw` names the parts it redraws, public/assets/parts.js); `part`
    is the head's id, a part of the page. `changed` marks a head drawn over a form sent back with a
    refusal, which starts with its changes not saved.

    With script off Save is drawn to press, Discard is not shown, More opens in place, and each link jumps
    to its section. public/assets/recordHead.js does the rest: Save is disabled until a field changes,
    Discard shows and Discard changes can be pressed only then, "Unsaved changes" is written into its
    live region, the link of the section in view is underlined (aria-current), a link whose section holds
    a change carries a dot with words for a screen reader, the page asks before it is left with changes
    not saved, and a field at fault is scrolled to.
--}}
@props(['title', 'steps' => null, 'form' => null, 'saveWhyOff' => null, 'sections' => [], 'discard' => null, 'redraw' => null, 'part' => 'recordHead', 'changed' => false, 'line' => null, 'actions' => null])
@php
    $acts = $actions !== null && trim((string) $actions) !== '';
    $discards = $form !== null && $saveWhyOff === null && $discard !== null;
@endphp
<div {{ $attributes->class(['mh-record-head']) }} id="{{ $part }}" data-mh-part @if ($form !== null) data-mh-record-head="{{ $form }}" @endif @if ($changed) data-mh-record-changed @endif data-testid="recordHead">
    <div class="mh-record-head__row">
        @if ($steps !== null)
            <x-stepping :steps="$steps" class="mh-record-head__steps" />
        @endif
        <div class="mh-record-head__title">
            @if ($line !== null && trim((string) $line) !== '')
                <div class="mh-record-head__name">
                    <h1 class="page-title">{{ $title }}</h1>
                    <button type="button" class="mh-record-head__mark" data-mh-record-mark aria-expanded="false" aria-controls="{{ $part }}Line" hidden data-testid="statusMark"><x-icon name="alert-circle" /><span class="visually-hidden">Status</span></button>
                </div>
                <span class="mh-record-head__line" id="{{ $part }}Line">{{ $line }}</span>
            @else
                <h1 class="page-title">{{ $title }}</h1>
            @endif
        </div>
        <div class="mh-record-head__actions">
            @if ($form !== null && $saveWhyOff === null)
                <span class="mh-record-head__unsaved" role="status" data-mh-record-unsaved data-testid="unsavedChanges"></span>
                @if ($discards)
                    <x-button small :href="$discard" :target="$redraw" class="mh-record-head__discard" data-mh-record-discard hidden testid="discard">Discard</x-button>
                @endif
            @endif
            @if ($acts || $discards)
                <details @class(['mh-record-head__more', 'mh-record-head__more--narrow' => ! $acts]) data-testid="more">
                    <summary class="btn btn-outline-secondary btn-sm">More<x-icon name="chevron-down" /></summary>
                    <div class="mh-record-head__list">
                        @if ($discards)
                            <a class="mh-record-head__item mh-record-head__narrow" href="{{ $discard }}" @if ($redraw !== null) data-mh-target="{{ $redraw }}" @endif data-mh-record-discard-item aria-disabled="true" tabindex="-1" hidden data-testid="discardItem">Discard changes</a>
                        @endif
                        @if ($acts && $discards)
                            <div class="mh-record-head__rule mh-record-head__narrow" role="separator"></div>
                        @endif
                        @if ($acts)
                            {{ $actions }}
                        @endif
                    </div>
                </details>
            @endif
            @if ($form !== null && $saveWhyOff === null)
                <x-button small variant="primary" :form="$form" :id="$part.'Save'" data-mh-record-save testid="save">Save</x-button>
            @elseif ($form !== null)
                <x-permitted-action :when="false" label="Save" testid="save" small :words="$saveWhyOff" />
            @endif
        </div>
    </div>
    @if ($sections !== [])
        <nav class="mh-record-head__links" aria-label="Sections of this page" data-testid="sectionLinks">
            <ul>
                @foreach ($sections as $sectionId => $words)
                    <li><a href="#{{ $sectionId }}" data-mh-record-link="{{ $sectionId }}">{{ $words }}<span class="mh-record-head__dot" data-mh-record-dot hidden><span class="visually-hidden">, unsaved changes</span></span></a></li>
                @endforeach
            </ul>
        </nav>
    @endif
</div>
