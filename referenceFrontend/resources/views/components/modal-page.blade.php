{{--
    A form's own page, which public/assets/modal.js also shows in a modal over the page it was opened from
    (the kit's modal, `.mh-modal`). The page of its own is the form as it always was, so with script off a
    link to it opens it, and it works; the modal is only an enhancement of it.

    It writes one element marked data-mh-modal-body, the part the script takes: the page's notice
    (<x-notices>, what the last write did, or its refusal that names no form, which the page shell then
    does not draw), the title, the place for a refusal, the form with its method, its address and the forgery token, the fields (the slot), one Save,
    whose words say what it does (`save`, "Assign it"), and Cancel, a link back to `back`. A line under
    the title (`line`, a slot) says what the form is for where the title alone does not. A second button
    beside Save (`actions`, a slot) is drawn where the form gives one.

    `width` is the form's one word for its width (App\Enums\PageWidth), as a page's is: `reading`, the
    default, for a short form of a few fields, held to one column; `full` for a form with rows, columns or
    more than one group, which on a desktop takes most of the screen and lays its groups side by side. A
    full form's slot gives each group as one element, and those stand side by side where there is room
    for them and one under another where there is not; a group that needs the whole row, a table of rows,
    carries the class mh-modal__wide. The box carries the word's classes, and a full one
    carries data-mh-modal-width, which public/assets/modal.js gives the dialog. On a phone every modal
    takes the whole width. The stylesheet holds the measurements.

    A form whose fields hold a list of rows (<x-repeater>) or a line of pills (<x-pills-field>), whose Add
    and Remove are buttons of the form, starts with a copy of Save that the eye and a screen reader skip, so that Enter in a field saves, as
    the browser presses a form's first button, and never adds or removes a row or a pill.

    `refusal` is the API's refusal of this form (App\Support\Api\ShownRefusal), drawn in the server's own
    words where the script moves the focus to; `method` is the form's method, POST by default, with any
    other sent as Laravel's `_method`; `testid` names the form for the tests; `id` keeps the title's id
    apart where a page draws two; `level` is the title's heading level, 1 for a page of its own; `files`
    marks a form that sends a file, which is then sent as multipart form data, by the browser and by the
    script alike, and carries the sentence for a file that did not arrive (data-mh-file-not-arrived,
    App\Support\Kit\FileUploads::notArrived()), which public/assets/parts.js draws beside its file field
    where the web server refused the whole request. The script never sends a form that holds a password field, so a page that changes a
    sign-in secret is never drawn with this (a test of the views holds to that). `shownOnce` marks a form
    whose answer shows a secret once (data-mh-shown-once): the script leaves it to the browser, so that
    answer is always a whole page of its own and never drawn in the modal. `saveShownWhen` stands Save
    only while a choice of the form fits it, and `saveCurrent` is that choice's value as the form is drawn,
    as <x-fits> takes them, where a second button in `actions` stands for the other choice. `etag` is the
    version of the record the form changes, as App\Support\Admin\RecordTags::forForm() gave it, drawn
    beside the forgery token (<x-record-tag>); null for a form that changes no record of its own. `changes`
    marks a page whose read itself changes what the page under the modal shows, as a thread of messages its
    read marks read: its answers stay in the modal (data-mh-modal-stays), and the parts its opener names are
    redrawn once it closes (data-mh-modal-changes). `stays` keeps a box's answers in the modal alone, as a
    sheet of acts whose presses come back to it does.
    `operation` names the call of the API the form's Save makes, by its id, with `also` and `relationships`
    as <x-permitted-action> takes them, and `when` is the server's own answer of whether the person may make
    it, as a record's `yours` gives it: Save is drawn by <x-permitted-action> with them, so that where the
    person may not make the call it is drawn disabled with the kit's one sentence, on the form's own address
    as in the modal, as its opener on the page it was opened from is. Every form of an admin screen names its
    operation or is given the server's answer (DisabledControlsTest). `saveDisabled` is the few words of a
    Save the person may not press for another reason the page knows: Save is then drawn disabled with them,
    shown by `saveShownWhen` as a Save to press is; null, the default, leaves Save to the permission.

    `readOnly` draws a record to read in place of a form, as a message as it was sent, or a call the
    development bar kept: no form element, no Save, the slot as it is, and Close, a link back to `back`, in
    place of Cancel. It takes no `action` and no `save`, and `testid` names the box. A class given is added to
    the box's own, as a part of the page that styles what the box holds.
--}}
@props(['title', 'back', 'action' => null, 'save' => null, 'readOnly' => false, 'method' => 'post', 'refusal' => null, 'testid' => null, 'id' => 'modalPage', 'line' => null, 'actions' => null, 'level' => 1, 'files' => false, 'shownOnce' => false, 'saveShownWhen' => null, 'saveCurrent' => null, 'etag' => null, 'width' => 'reading', 'saveDisabled' => null, 'operation' => null, 'also' => null, 'relationships' => [], 'when' => true, 'changes' => false, 'stays' => false])
@php
    $verb = strtoupper($method);
    $boxWidth = \App\Enums\PageWidth::from($width);
@endphp
<section {{ $attributes->only('class')->class([$boxWidth->modalClasses()]) }} data-mh-modal-body data-mh-modal-title="{{ $title }}"@if ($readOnly && $testid !== null) data-testid="{{ $testid }}"@endif data-mh-modal-title-id="{{ $id }}Title" aria-labelledby="{{ $id }}Title"{!! ($changes || $stays ? ' data-mh-modal-stays' : '').($changes ? ' data-mh-modal-changes' : '') !!}@if ($boxWidth !== \App\Enums\PageWidth::Reading) data-mh-modal-width="{{ $boxWidth->value }}"@endif>
    <x-notices :drawn="$refusal" />
    <x-modal-header :title="$title" :id="$id.'Title'" :level="$level">
        @if ($line !== null && trim((string) $line) !== '')
            <p class="mh-modal__line">{{ $line }}</p>
        @endif
    </x-modal-header>
    @if ($refusal !== null)
        <div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1">
            <x-refusal :refusal="$refusal" />
        </div>
    @endif
    @if ($readOnly)
        <div class="mh-modal__answer">
            {{ $slot }}
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="primary" :href="$back" data-mh-modal-close testid="modalClose">Close</x-button>
        </footer>
    @else
        <form class="mh-modal__form" method="post" action="{{ $action }}"@if ($files) enctype="multipart/form-data" data-mh-file-not-arrived="{{ app(\App\Support\Kit\FileUploads::class)->notArrived() }}"@endif{!! $shownOnce ? ' data-mh-shown-once' : '' !!}@if ($testid !== null) data-testid="{{ $testid }}"@endif>
            @csrf
            @if ($etag !== null)
                <x-record-tag :etag="$etag" />
            @endif
            @if ($verb !== 'POST')
                @method($verb)
            @endif
            @if (str_contains((string) $slot, 'data-mh-repeater') || str_contains((string) $slot, 'data-mh-pills'))
                <button type="submit" class="mh-modal__default" tabindex="-1" aria-hidden="true"{!! \App\Support\Kit\Fits::shownMarks($saveShownWhen, $saveCurrent) !!}>{{ $save }}</button>
            @endif
            <div class="mh-modal__fields">
                {{ $slot }}
            </div>
            <footer class="mh-modal__actions">
                <x-button variant="link" :href="$back" data-mh-modal-close>Cancel</x-button>
                @if ($actions !== null && trim((string) $actions) !== '')
                    {{ $actions }}
                @endif
                @if ($saveDisabled !== null)
                    <x-permitted-action :when="false" :label="$save" testid="modalSave" :words="$saveDisabled" :shown-when="$saveShownWhen" :current="$saveCurrent" />
                @else
                    <x-permitted-action :operation="$operation" :also="$also" :relationships="$relationships" :when="$when" :label="$save" testid="modalSave" :shown-when="$saveShownWhen" :current="$saveCurrent">
                        <x-button variant="primary" :shown-when="$saveShownWhen" :current="$saveCurrent">{{ $save }}</x-button>
                    </x-permitted-action>
                @endif
            </footer>
        </form>
    @endif
</section>
