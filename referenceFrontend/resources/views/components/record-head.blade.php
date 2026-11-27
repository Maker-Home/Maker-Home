{{--
    The head of a record's page that is its form (a course's page, admin/courses/show.blade.php): it stays
    in view under the site's top bar while the page scrolls, and holds in one row the way back to the list
    and stepping through it (`steps`, <x-stepping>, the page's one way back), the record's title (`title`,
    the page's h1, with `line` beside it for a status), the page's acts on the whole record (`actions`, a
    slot: Delete), and, on the right, "Unsaved changes", Discard and Save. Under the row stand the links to
    the page's sections (`sections`, each id => its words), one line that scrolls sideways where it does
    not fit, never two.

    `form` is the id of the page's form, which Save sends (the button's form attribute: Save stands outside
    the form, so it stays in view); null draws neither Save nor Discard. `saveWhyOff` is the kit's few
    words where the person may change nothing of the record: Save is then drawn disabled with them
    (<x-permitted-action>), and Discard, which applies only once a field changes, is not drawn.
    `discard` is the page's own address, which Discard reads again to put every field back as the record
    stands (`redraw` names the parts it redraws, public/assets/parts.js); `part`
    is the head's id, a part of the page. `changed` marks a head drawn over a form sent back with a
    refusal, which starts with its changes not saved.

    With script off Save is drawn to press, Discard and "Unsaved changes" are not shown, and each link
    jumps to its section. public/assets/recordHead.js does the rest: Save is disabled until a field
    changes, Discard and the words show only then, the link of the section in view is underlined
    (aria-current), a link whose section holds a change carries a dot with words for a screen reader,
    the page asks before it is left with changes not saved, and a field at fault is scrolled to.
--}}
@props(['title', 'steps' => null, 'form' => null, 'saveWhyOff' => null, 'sections' => [], 'discard' => null, 'redraw' => null, 'part' => 'recordHead', 'changed' => false, 'line' => null, 'actions' => null])
<div {{ $attributes->class(['mh-record-head']) }} id="{{ $part }}" data-mh-part @if ($form !== null) data-mh-record-head="{{ $form }}" @endif @if ($changed) data-mh-record-changed @endif data-testid="recordHead">
    <div class="mh-record-head__row">
        @if ($steps !== null)
            <x-stepping :steps="$steps" class="mh-record-head__steps" />
        @endif
        <div class="mh-record-head__title">
            <h1 class="page-title">{{ $title }}</h1>
            @if ($line !== null && trim((string) $line) !== '')
                <span class="mh-record-head__line">{{ $line }}</span>
            @endif
        </div>
        <div class="mh-record-head__actions">
            @if ($actions !== null && trim((string) $actions) !== '')
                {{ $actions }}
            @endif
            @if ($form !== null && $saveWhyOff === null)
                <span class="mh-record-head__unsaved" data-mh-record-unsaved hidden data-testid="unsavedChanges">Unsaved changes</span>
                @if ($discard !== null)
                    <x-button :href="$discard" :target="$redraw" data-mh-record-discard hidden testid="discard">Discard</x-button>
                @endif
                <x-button variant="primary" :form="$form" :id="$part.'Save'" data-mh-record-save testid="save">Save</x-button>
            @elseif ($form !== null)
                <x-permitted-action :when="false" label="Save" testid="save" :words="$saveWhyOff" />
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
