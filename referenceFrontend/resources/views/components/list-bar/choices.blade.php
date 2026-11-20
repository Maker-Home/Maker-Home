{{--
    The fields of one filter of the list's bar (<x-list-bar>, docs/design.md ADM-1), which belong to the
    bar's one form and are sent by its Apply: for a choice, yes or no, a record, or the order, a radio for
    each choice, "Any" first, the one the address holds checked; for text, its field; for a range of days,
    its panel (App\Support\Admin\Lists\BarRange): its two day fields, and where the operation also takes a
    preset, the modes beside them. Such a panel: on its left a radio for each mode, every one sending the preset's field, Custom range sending
    it empty, so it is left out; on its right a line with the days the chosen preset covers today, and the
    two day fields of Custom range. With script off both are drawn and every field is sent, and the list's
    reader keeps the preset alone where one is chosen. With script (assets/listBar.js) the day fields are
    shown, and sent, only while Custom range is chosen, and the line only while a preset is. A radio the
    person is not shown (an order of Sort) is drawn disabled with no name, saying the kit's one sentence. A
    person's menu ends with "Find a person…", a link that opens the kit's search of the roll in a modal
    (App\Http\Controllers\Admin\Lists\FindListPerson), drawn disabled for a person who may not list people;
    with script, assets/listBar.js adds the person picked there to the radios, checked (data-mh-person-radios).
--}}
@props(['pill'])
@if ($pill->range !== null)
    @php($range = $pill->range)
    <div class="mh-bar__range" data-mh-range data-year="{{ $range->year }}" data-through="{{ $range->lastDayIncluded ? 'yes' : 'no' }}">
        @if ($range->modes !== [])
            <div class="mh-bar__radios" role="radiogroup" aria-label="{{ $pill->label }}">
                @foreach ($range->modes as $mode)
                    <label class="mh-bar__choice mh-bar__radio">
                        <input type="radio" class="form-check-input" name="{{ $range->field }}" value="{{ $mode->value }}" data-days="{{ $mode->days }}" @checked($mode->checked)>
                        <span>{{ $mode->label }}</span>
                    </label>
                @endforeach
                <label class="mh-bar__choice mh-bar__radio">
                    <input type="radio" class="form-check-input" name="{{ $range->field }}" value="" data-mh-range-custom @checked($range->custom)>
                    <span>{{ \App\Support\Admin\Lists\BarRange::CUSTOM }}</span>
                </label>
            </div>
        @endif
        <div class="mh-bar__range-side">
            @if ($range->modes !== [])
                @php($chosen = array_values(array_filter($range->modes, static fn ($mode): bool => $mode->checked))[0] ?? null)
                <p class="mh-bar__range-days text-secondary mb-0" data-mh-range-days data-testid="rangeDays" @if ($chosen === null) hidden @endif>{{ $chosen?->days }}</p>
            @endif
            <div class="mh-bar__fieldset" data-mh-range-fields>
                @foreach ($range->days as $field)
                    <label class="form-label" for="bar-{{ $field->name }}">{{ $field->label }}</label>
                    <input type="date" class="form-control" id="bar-{{ $field->name }}" name="{{ $field->name }}" value="{{ $field->value }}">
                @endforeach
            </div>
        </div>
    </div>
@elseif ($pill->fields === [])
    <div class="mh-bar__radios" role="radiogroup" aria-label="{{ $pill->label }}"@if ($pill->find !== null) data-mh-person-radios @endif>
        @foreach ($pill->choices as $choice)
            @if ($choice->disabled)
                <label class="mh-bar__choice mh-bar__radio" title="{{ \App\Support\Kit\NoPermission::WORDS }}">
                    <input type="radio" class="form-check-input" disabled>
                    <span>{{ $choice->label }}<span class="visually-hidden">, {{ \App\Support\Kit\NoPermission::WORDS }}</span></span>
                </label>
            @else
                <label class="mh-bar__choice mh-bar__radio">
                    <input type="radio" class="form-check-input" name="{{ $pill->field }}" value="{{ $choice->value }}" @checked($choice->checked)>
                    <span>{{ $choice->label }}</span>
                </label>
            @endif
        @endforeach
    </div>
    @if ($pill->find !== null)
        @if ($pill->find->disabled)
            <span class="mh-bar__choice mh-bar__choice--disabled" aria-disabled="true" title="{{ \App\Support\Kit\NoPermission::WORDS }}" data-testid="findPerson-{{ $pill->field }}">{{ $pill->find->label }}<span class="visually-hidden">, {{ \App\Support\Kit\NoPermission::WORDS }}</span></span>
        @else
            <a class="mh-bar__choice" href="{{ $pill->find->href }}" data-mh-modal data-mh-page data-mh-person-find="{{ $pill->field }}" data-testid="findPerson-{{ $pill->field }}">{{ $pill->find->label }}</a>
        @endif
    @endif
@else
    <div class="mh-bar__fieldset">
        @foreach ($pill->fields as $field)
            <label class="form-label" for="bar-{{ $field->name }}">{{ $field->label }}</label>
            <input type="{{ $field->type }}" class="form-control" id="bar-{{ $field->name }}" name="{{ $field->name }}" value="{{ $field->value }}">
        @endforeach
    </div>
@endif
