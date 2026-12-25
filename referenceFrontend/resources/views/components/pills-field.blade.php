{{--
    A set chosen from many, as one line of pills (`docs/reference/frontend.md`, Fields; App\Support\Kit\Pills):
    the label, its hint under it, the things chosen, each a pill with its remove mark, "None" while there
    is none, and under them the add control, which opens a search of the set by name under the line. It is one field of its
    form: a pill added or removed is a change of the form until Save, as any field's.

    `form` is the form's name on its page and `field` the field a refusal names (categoryIds, or
    access.areaIds): its words, and those of a refusal of one of its things (categoryIds.2), stand under
    the line, unless `error` gives the words. `name` is the line's key, and each pill sends `name[]` with
    its id, unless `shapes` gives the fields each type of thing sends instead, by type, each a field name
    and value where App\Support\Kit\Pills::ID stands for the id ('' for every type). `label` is the
    legend, `hint` the words under it, before the pills. `chosen` is what the record holds, each `['id', 'name', 'type']`,
    the type the words of the thing's type (Area, Tool), shown on its pill, or left out where the set has
    one type. A thing of `chosen` marked `'fixed' => true` is sent as the others are but has no remove mark,
    for a thing the person may keep but not take off (a mailing list the import keeps); it stays so when
    the form is drawn again. A form drawn again after a refusal or a press draws the pills as they were
    sent. `none` is the words while there is none, where None would mislead ("Every area").

    `search` is the address of the set's search page (App\Http\Controllers\Admin\Picks), which lists up to
    20 things by name, with the record it searches within in its query where the set is one record's
    (App\Support\Kit\Pills::WITHIN, a program's instructors), and `addLabel` the add control's words ("+ Add a category"). With script,
    public/assets/pillsField.js, which the page loads, opens a panel under the line holding the kit's
    combobox (<x-combobox picks="many">), which shows the set's first things as it takes the focus and
    those whose name holds what is typed, which the arrow keys move through, Enter picks and Escape
    closes; a pick adds a pill from the line's template for its type, and a remove mark takes its pill
    out, each with no page load. The box has no name, so it sends nothing with the form.
    With script off the remove mark and the add control are buttons of the form
    (App\Support\Kit\Pills::FIELD): the mark draws the form again without its pill, and the add control
    keeps what was typed and opens the search page, which comes back to the form with the thing added.

    `disabled` draws the pills with no add control and no remove marks, and sends none of it, as a field
    another system is in charge of; `noPermission` draws them with no remove marks and sends none of it,
    for a person who may not change the line, with the add control drawn disabled and the kit's one
    sentence as its hint. `unseen` is `noPermission` for a person who may not see the set at all: the
    line draws neither its pills nor "None". `id` names the line on its page in place of its form and name, for a
    form that draws one line in several places, each shown for one choice of another field (<x-fits>).
    `addWhyOff` is the sentence that says why the person cannot search
    the set (the kit's sentence for a list they may not see): the add control is drawn disabled and
    described by it, and the remove marks stay. `testid` names the line for the tests.

        <x-pills-field form="program" field="categoryIds" name="categoryIds" label="Categories" :chosen="$chosen" :search="route('admin.picks.categories')" add-label="+ Add a category" />
--}}
@use('App\Support\Kit\Pills')
@props(['form' => null, 'faults' => null, 'field', 'name', 'label', 'hint' => null, 'chosen' => [], 'none' => 'None', 'search', 'addLabel', 'shapes' => null, 'disabled' => false, 'noPermission' => false, 'unseen' => false, 'addWhyOff' => null, 'error' => null, 'testid' => null, 'id' => null])
@php
    $pills = ['name' => $name, 'shapes' => $shapes ?? Pills::plainShape($name)];
    $faults ??= \App\Support\Admin\FormFaults::fromSession(app(\Illuminate\Contracts\Session\Session::class));
    $noPermission = $noPermission || $unseen;
    $off = $disabled || $noPermission;
    $redrawn = ! $off && $form !== null && $faults->form === $form && is_string(old(Pills::SHAPES.'.'.$name));
    $fixedIds = [];
    foreach ($chosen as $one) {
        if (($one['fixed'] ?? false) === true) {
            $fixedIds[(string) $one['id']] = true;
        }
    }
    $shown = [];
    if ($redrawn) {
        $sentNames = old(Pills::NAMES.'.'.$name);
        $sentTypes = old(Pills::TYPES.'.'.$name);
        foreach (is_array($sentNames) ? $sentNames : [] as $sentId => $sentWords) {
            if (is_string($sentWords)) {
                $shown[] = ['id' => (string) $sentId, 'name' => $sentWords, 'type' => is_array($sentTypes) && is_string($sentTypes[$sentId] ?? null) ? $sentTypes[$sentId] : null, 'fixed' => isset($fixedIds[(string) $sentId])];
            }
        }
    } else {
        foreach ($chosen as $one) {
            $shown[] = ['id' => (string) $one['id'], 'name' => (string) $one['name'], 'type' => $one['type'] ?? null, 'fixed' => isset($fixedIds[(string) $one['id']])];
        }
    }
    $fault = is_string($error) && $error !== '' ? $error : null;
    if ($fault === null && $form !== null) {
        $words = [];
        foreach ($faults->refusalFor($form)?->fields ?? [] as $faultField => $faultWords) {
            if ((string) $faultField === $field || str_starts_with((string) $faultField, $field.'.')) {
                $words[] = $faultWords;
            }
        }
        $fault = $words === [] ? null : implode(' ', array_unique($words));
    }
    $lineId = $id ?? ($form !== null ? $form.'-' : '').$name;
    $searchWord = array_search(parse_url($search, PHP_URL_PATH), Pills::SEARCHES, true);
    parse_str((string) parse_url($search, PHP_URL_QUERY), $searchQuery);
    $searchWithin = is_string($searchQuery[Pills::WITHIN] ?? null) ? ' '.$searchQuery[Pills::WITHIN] : '';
    $hintText = $noPermission ? \App\Support\Kit\NoPermission::WORDS : $hint;
    $describedBy = trim(($hintText !== null ? $lineId.'-hint ' : '').($fault !== null ? $lineId.'-error' : ''));
    $pillsLabel = $label;
    $addLabelText = $addLabel;
    $noneWords = $none;
    unset($name, $shapes, $chosen, $label, $addLabel, $none);
@endphp
<fieldset @class(['mb-3', 'mh-chosen']) id="{{ $lineId }}" data-mh-pills="{{ $pills['name'] }}" @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif @if ($testid !== null) data-testid="{{ $testid }}" @endif>
    <legend class="form-label">{{ $pillsLabel }}</legend>
    @if ($hintText !== null)
        <div class="form-hint mb-2" id="{{ $lineId }}-hint">{{ $hintText }}</div>
    @endif
    <input type="hidden" name="{{ Pills::SHAPES }}[{{ $pills['name'] }}]" value="{{ json_encode($pills['shapes'], JSON_UNESCAPED_SLASHES) }}" @disabled($off)>
    @unless ($unseen)
        <p class="text-secondary mb-1 mh-chosen__none" data-mh-pills-none @if ($shown !== []) hidden @endif>{{ $noneWords }}</p>
        <ul class="mh-chosen__list" data-mh-pills-list @if ($shown === []) hidden @endif>
            @foreach ($shown as $pill)
                @include('components.pills-field.pill', ['pillLine' => $pills['name'], 'pillShapes' => $pills['shapes'], 'pillId' => $pill['id'], 'pillName' => $pill['name'], 'pillType' => $pill['type'], 'pillOff' => $off, 'pillFixed' => $pill['fixed']])
            @endforeach
        </ul>
    @endunless
    @unless ($off)
        @foreach (array_keys($pills['shapes']) as $templateType)
            <template data-mh-pill-template="{{ $templateType }}">
                @include('components.pills-field.pill', ['pillLine' => $pills['name'], 'pillShapes' => $pills['shapes'], 'pillId' => Pills::ID, 'pillName' => '', 'pillType' => $templateType === '' ? null : $templateType, 'pillOff' => false, 'pillFixed' => false])
            </template>
        @endforeach
    @endunless
    @unless ($disabled)
        <div class="mh-chosen__add">
            <x-button small :name="Pills::FIELD" :value="'add '.$pills['name'].' '.($searchWord === false ? '' : $searchWord.$searchWithin)" formnovalidate data-mh-pills-add aria-expanded="false" :aria-controls="$lineId.'-panel'" :disabled="$noPermission || $addWhyOff !== null" :aria-describedby="$noPermission ? $lineId.'-hint' : ($addWhyOff !== null ? $lineId.'-addWhyOff' : null)" :testid="$testid !== null ? $testid.'Add' : null">{{ $addLabelText }}</x-button>
            @unless ($noPermission)
                <div class="mh-chosen__panel" id="{{ $lineId }}-panel" data-mh-pills-panel hidden>
                    <x-combobox :source="$search" label="Search by name" hide-label placeholder="Search by name" name="" picks="many" before="rows" :fewest="1" :id="$lineId.'-find'" />
                </div>
            @endunless
        </div>
        @if ($addWhyOff !== null && ! $noPermission)
            <div class="form-hint" id="{{ $lineId }}-addWhyOff">{{ $addWhyOff }}</div>
        @endif
    @endunless
    @if ($fault !== null)
        <div class="invalid-feedback d-block" id="{{ $lineId }}-error">{{ $fault }}</div>
    @endif
    {{ $slot }}
</fieldset>
