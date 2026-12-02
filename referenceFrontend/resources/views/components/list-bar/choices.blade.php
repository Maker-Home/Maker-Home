{{--
    The fields of one filter of the list's bar (<x-list-bar>, docs/design.md ADM-1), which belong to the
    bar's one form and are sent by its Apply: for a choice, yes or no, a record, or the order, a radio for
    each choice, "Any" first, the one the address holds checked; for text, its field; for a range of days,
    its panel (App\Support\Admin\Lists\BarRange): its two day fields, and where the operation also takes a
    preset, the modes beside them. Such a panel: on its left a radio for each mode, every one sending the
    preset's field: Today, Yesterday; Last, with its number and unit; Period to date, This period and
    Previous period, each a group of four; Quarter, with the last four quarters by name; Custom range, sending
    it empty, so it is left out. On its right a line with the days the chosen mode covers today, and the two
    day fields of Custom range. With script off everything is drawn and sent, Last and Quarter with fields
    of their own, and the list's reader makes the one preset, or the quarter's days, and keeps the preset
    alone where one is chosen. With script (assets/listBar.js) the day fields are shown only while Custom
    range is chosen and sent only while it or Quarter is, the line only while a mode is, and Last's and
    Quarter's own fields are never sent: Last's radio sends the one preset, and Quarter sends its days. A
    radio the person is not shown (an order of Sort) is drawn disabled with no name, saying the kit's one
    sentence. A person's menu ends with "Find a person…", a link that opens the kit's search of the roll in
    a modal (App\Http\Controllers\Admin\Lists\FindListPerson), drawn disabled for a person who may not list
    people; with script, assets/listBar.js adds the person picked there to the radios, checked
    (data-mh-person-radios). A record's menu whose choices were not read when the page opened holds "Any"
    alone and ends with "Show choices…", a link to the page of its choices
    (App\Http\Controllers\Admin\Lists\ShowListChoices); with script, assets/listBar.js fetches the choices
    from it as JSON when the pill is opened and adds each to the radios in the link's place (data-mh-choices-from).
--}}
@props(['pill'])
@if ($pill->range !== null)
    @php($range = $pill->range)
    <div class="mh-bar__range" data-mh-range data-year="{{ $range->year }}" data-through="{{ $range->lastDayIncluded ? 'yes' : 'no' }}" data-today="{{ $range->today }}">
        @if ($range->modes !== [])
            <div class="mh-bar__radios mh-bar__modes" role="radiogroup" aria-label="{{ $pill->label }}">
                @foreach ($range->group('') as $mode)
                    <label class="mh-bar__choice mh-bar__radio">
                        <input type="radio" class="form-check-input" name="{{ $range->field }}" value="{{ $mode->value }}" data-days="{{ $mode->days }}" data-name="{{ $mode->name }}" @checked($mode->checked)>
                        <span>{{ $mode->label }}</span>
                    </label>
                @endforeach
                <div class="mh-bar__mode-line">
                    <label class="mh-bar__choice mh-bar__radio">
                        <input type="radio" class="form-check-input" name="{{ $range->field }}" value="{{ \App\Support\Admin\Lists\BarRange::LAST }}" data-mh-range-last data-days="{{ $range->lastDays }}" @checked($range->last)>
                        <span>Last</span>
                    </label>
                    <input type="number" class="form-control form-control-sm mh-bar__mode-count" name="{{ $range->field }}{{ \App\Support\Admin\Lists\BarRange::COUNT }}" value="{{ $range->count }}" min="1" max="{{ \App\Support\Admin\Lists\DatePreset::MOST_COUNT }}" step="1" inputmode="numeric" aria-label="Number" data-mh-range-helper data-mh-range-count>
                    <select class="form-select form-select-sm mh-bar__mode-unit" name="{{ $range->field }}{{ \App\Support\Admin\Lists\BarRange::UNIT }}" aria-label="Unit" data-mh-range-helper data-mh-range-unit>
                        @foreach (\App\Support\Admin\Lists\DatePreset::COUNT_UNITS as $unit => $words)
                            <option value="{{ $unit }}" @selected($unit === $range->unit)>{{ $unit }}</option>
                        @endforeach
                    </select>
                </div>
                @foreach ($range->groups() as $group)
                    <fieldset class="mh-bar__mode-group">
                        <legend class="mh-bar__mode-heading">{{ $group }}</legend>
                        <div class="mh-bar__mode-grid">
                            @foreach ($range->group($group) as $mode)
                                <label class="mh-bar__choice mh-bar__radio">
                                    <input type="radio" class="form-check-input" name="{{ $range->field }}" value="{{ $mode->value }}" data-days="{{ $mode->days }}" data-name="{{ $mode->name }}" @checked($mode->checked)>
                                    <span>{{ $mode->label }}</span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endforeach
                @if ($range->quarters !== [])
                    <div class="mh-bar__mode-line">
                        <label class="mh-bar__choice mh-bar__radio">
                            <input type="radio" class="form-check-input" name="{{ $range->field }}" value="{{ \App\Support\Admin\Lists\BarRange::QUARTER }}" data-mh-range-quarter data-mh-range-helper @checked($range->quarter)>
                            <span>Quarter</span>
                        </label>
                        <select class="form-select form-select-sm mh-bar__mode-unit" name="{{ $range->field }}{{ \App\Support\Admin\Lists\BarRange::QUARTER_FIELD }}" aria-label="Quarter" data-mh-range-helper data-mh-range-quarters>
                            @foreach ($range->quarters as $quarter)
                                <option value="{{ $quarter->value }}" data-from="{{ $quarter->from }}" data-until="{{ $quarter->until }}" data-days="{{ $quarter->days }}" @selected($quarter->selected)>{{ $quarter->label }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <label class="mh-bar__choice mh-bar__radio">
                    <input type="radio" class="form-check-input" name="{{ $range->field }}" value="" data-mh-range-custom @checked($range->custom)>
                    <span>{{ \App\Support\Admin\Lists\BarRange::CUSTOM }}</span>
                </label>
            </div>
        @endif
        <div class="mh-bar__range-side">
            @if ($range->modes !== [])
                @php($chosen = $range->chosenDays())
                <p class="mh-bar__range-days text-secondary mb-0" data-mh-range-days data-testid="rangeDays" @if ($chosen === null) hidden @endif>{{ $chosen }}</p>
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
    <div class="mh-bar__radios" role="radiogroup" aria-label="{{ $pill->label }}"@if ($pill->find !== null) data-mh-person-radios @endif @if ($pill->choicesFrom !== null) data-mh-choices-from="{{ $pill->choicesFrom->href }}" @endif>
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
        <x-dropdown.item :when="! $pill->find->disabled" :href="$pill->find->href" modal data-mh-page :data-mh-person-find="$pill->field" :testid="'findPerson-'.$pill->field">{{ $pill->find->label }}</x-dropdown.item>
    @endif
    @if ($pill->choicesFrom !== null)
        <x-dropdown.item :href="$pill->choicesFrom->href" data-mh-page data-mh-choices-link :testid="'showChoices-'.$pill->field">{{ $pill->choicesFrom->label }}</x-dropdown.item>
    @endif
@else
    <div class="mh-bar__fieldset">
        @foreach ($pill->fields as $field)
            <label class="form-label" for="bar-{{ $field->name }}">{{ $field->label }}</label>
            <input type="{{ $field->type }}" class="form-control" id="bar-{{ $field->name }}" name="{{ $field->name }}" value="{{ $field->value }}">
        @endforeach
    </div>
@endif
