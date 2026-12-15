{{--
    How a session repeats, as one part of the group that gives its day and times (EVT-15,
    admin/sessions/dateAndTime.blade.php), drawn directly under the times, as the usual calendars draw it.

    "Repeat" is one select: "Does not repeat", first and chosen, then the usual rules worked out from the
    session's day (App\Support\Admin\Sessions\RepeatPreset), then Custom…, which alone shows the custom
    rule: "Repeat every" a number and day, week, month or year, said in the number's form; for weeks,
    "Repeat on", a row of seven weekday buttons, Monday first, the session's own day pressed and
    fixed where it is known; for months, its day of the month, its numbered weekday where that is the
    first to the fourth, or the last such weekday where it is that (App\Support\Admin\Sessions\MonthlyRepeat).
    "Ends" shows only while a rule is chosen: Never, On a day, or After a number of occurrences, which
    starts at 13 for a weekly rule and 12 for a monthly one. Every rule is drawn, and those the day does
    not fit are hidden; the words of each, and which are hidden, follow the start as it is typed in the
    field named $dayFrom (data-mh-day-from, public/assets/formFits.js), and with script off or no day they
    say how often alone ("Weekly"). The parts follow the choices (<x-fits>, drawn by the rule and the
    unit chosen), and the unit's words and the count by the marks of the same script.

    $form is the form's name; $start the session's day in the organization's time zone
    (App\Support\Admin\Sessions\RepeatStart), as drawn or as typed, or null; $dayFrom the field of its
    start. The server's words on any part of the recurrence are drawn on its field, or under "Repeat" where
    the field is not drawn.

    For a session of a run ($ofRun), the rule cannot be changed: "Repeat" is drawn disabled with the run's
    rule ($rule, as readSession answered it, worded from $ruleDay) and its end under it, and the few words
    that say why, and nothing of it is sent.
--}}
@use('App\ApiClient\RecurrenceFrequency')
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Support\Admin\Sessions\SessionWords')
@use('App\Support\Admin\Sessions\MonthlyRepeat')
@use('App\Support\Admin\Sessions\RepeatEnd')
@use('App\Support\Admin\Sessions\RepeatPreset')
@use('App\Support\Admin\Sessions\RepeatStart')
@php
    $refused = $faults->form === $form;
    $doubleBooked = $faults->refusalFor($form)?->knownCode() === RefusalCode::AreaClash;
    $sent = static function (string $field, string $default) use ($refused): string {
        $value = $refused ? old($field, $default) : $default;

        return is_string($value) ? $value : $default;
    };
    $preset = RepeatPreset::tryFrom($sent(SessionInput::REPEAT, ''));
    while ($preset !== null && ! RepeatStart::takes($start, $preset->fit())) {
        $preset = $preset->instead();
    }
    $presetValue = $preset?->value ?? '';
    $ruleValues = implode(' ', array_map(static fn (RepeatPreset $case): string => $case->value, RepeatPreset::cases()));
    $custom = $preset === RepeatPreset::Custom;
    $frequency = RecurrenceFrequency::tryFrom($sent('recurrence.frequency', '')) ?? RecurrenceFrequency::Weekly;
    $interval = $sent('recurrence.interval', '1');
    $pressed = $refused && is_array(old('recurrence.byDay')) ? old('recurrence.byDay') : [];
    $end = RepeatEnd::tryFrom($sent(SessionInput::REPEAT_ENDS, '')) ?? RepeatEnd::After;
    $counts = [
        RepeatPreset::Weekly->value => 13,
        RepeatPreset::MonthlyWeekday->value => 12,
        RepeatPreset::MonthlyDay->value => 12,
        RepeatPreset::MonthlyLast->value => 12,
    ];
    $count = $sent('recurrence.count', (string) ($counts[$presetValue] ?? 13));
    $until = $sent('recurrence.until', '');
    $plural = trim($interval) !== '1';
    $fault = static function (string ...$fields) use ($faults, $form, $doubleBooked): ?string {
        foreach ($doubleBooked ? [] : $fields as $field) {
            $words = $faults->fieldFor($form, $field);
            if ($words !== null) {
                return $words;
            }
        }

        return null;
    };
    $monthly = MonthlyRepeat::tryFrom($sent(SessionInput::MONTHLY, ''));
    $monthly = $monthly !== null && RepeatStart::takes($start, $monthly->fit()) ? $monthly : MonthlyRepeat::Day;
    $presetFault = $custom
        ? $fault(SessionInput::REPEAT)
        : $fault(SessionInput::REPEAT, 'recurrence', 'recurrence.frequency', 'recurrence.interval', 'recurrence.byDay', 'recurrence.byMonthDay', SessionInput::MONTHLY);
    $everyFault = $custom ? $fault('recurrence.interval', 'recurrence.frequency', 'recurrence') : null;
    $weekdayFault = $custom && $frequency === RecurrenceFrequency::Weekly ? $fault('recurrence.byDay') : null;
    $monthlyFault = $custom && $frequency === RecurrenceFrequency::Monthly ? $fault(SessionInput::MONTHLY, 'recurrence.byMonthDay', 'recurrence.byDay') : null;
    $frequencyName = 'recurrence[frequency]';
    $ofRun = (bool) ($ofRun ?? false);
@endphp
@if ($ofRun)
    <div class="mb-3" data-testid="repeatPreset">
        <label class="form-label" for="{{ $form }}-repeat">Repeat</label>
        <select class="form-select" id="{{ $form }}-repeat" disabled aria-describedby="{{ $form }}-repeat-hint">
            <option selected>{{ $rule !== null ? SessionWords::repeats($rule, $ruleDay) : 'Repeats' }}</option>
        </select>
        @if ($rule !== null)
            <div class="mt-1" data-testid="repeatEndsShown">{{ SessionWords::ends($rule, $ruleDay) }}</div>
        @endif
        <div class="form-hint" id="{{ $form }}-repeat-hint">Can't be changed after it repeats</div>
    </div>
@else
    <div data-testid="repeatPreset">
        <x-field :field="SessionInput::REPEAT" :id="$form.'-repeat'" label="Repeat" type="select" :error="$presetFault" :data-mh-day-from="$dayFrom">
            <option value="" @selected($preset === null)>Does not repeat</option>
            @foreach (RepeatPreset::cases() as $case)
                <option value="{{ $case->value }}" data-mh-alone="{{ $case->words(null) }}" @if ($case->onDay() !== null) data-mh-on-day="{{ $case->onDay() }}" @endif @if ($case->fit() !== null) data-mh-fits="{{ $case->fit() }}" data-mh-instead="{{ $case->instead()?->value }}" @endif @selected($case === $preset) @if (! RepeatStart::takes($start, $case->fit())) hidden @endif>{{ $case->words($start) }}</option>
            @endforeach
        </x-field>
    </div>

    <x-fits :when="SessionInput::REPEAT.':'.RepeatPreset::Custom->value" :current="$presetValue" data-testid="repeatCustom">
        <div class="mb-3" data-testid="repeatEvery">
            <label class="form-label" for="{{ $form }}-interval">Repeat every</label>
            <div class="d-flex flex-wrap gap-2">
                <input type="number" min="1" max="99" @class(['form-control', 'w-auto', 'is-invalid' => $everyFault !== null]) id="{{ $form }}-interval" name="recurrence[interval]" value="{{ $interval }}">
                <select @class(['form-select', 'w-auto', 'is-invalid' => $everyFault !== null]) id="{{ $form }}-frequency" name="{{ $frequencyName }}" aria-label="Day, week, month or year" data-mh-plural-of="recurrence[interval]">
                    @foreach (RecurrenceFrequency::cases() as $case)
                        <option value="{{ $case->value }}" data-mh-one="{{ SessionWords::unit($case, 1) }}" data-mh-many="{{ SessionWords::unit($case, 2) }}" @selected($case === $frequency)>{{ SessionWords::unit($case, $plural ? 2 : 1) }}</option>
                    @endforeach
                </select>
            </div>
            @if ($everyFault !== null)
                <div class="invalid-feedback d-block">{{ $everyFault }}</div>
            @endif
        </div>

        <x-fits as="fieldset" class="mb-3" :when="$frequencyName.':'.RecurrenceFrequency::Weekly->value" :current="$frequency->value" data-testid="repeatOn">
            <legend class="form-label">Repeat on</legend>
            <div class="d-flex flex-nowrap gap-1">
                @foreach (SessionWords::WEEKDAYS as $code => $weekday)
                    @php($own = $start?->weekday === $code)
                    <input type="checkbox" class="btn-check" id="{{ $form }}-day-{{ $code }}" name="recurrence[byDay][]" value="{{ $code }}" autocomplete="off" data-testid="weekday-{{ $code }}" @checked($own || in_array($code, $pressed, true)) @disabled($own)>
                    <label class="btn btn-sm btn-icon btn-outline-primary rounded-circle" for="{{ $form }}-day-{{ $code }}"><span aria-hidden="true">{{ $weekday[0] }}</span><span class="visually-hidden">{{ $weekday }}</span></label>
                @endforeach
            </div>
            @if ($weekdayFault !== null)
                <div class="invalid-feedback d-block">{{ $weekdayFault }}</div>
            @endif
        </x-fits>

        <x-fits class="mb-3" :when="$frequencyName.':'.RecurrenceFrequency::Monthly->value" :current="$frequency->value" data-testid="repeatMonthly">
            <select @class(['form-select', 'is-invalid' => $monthlyFault !== null]) id="{{ $form }}-monthly" name="{{ SessionInput::MONTHLY }}" aria-label="Day of the month" data-mh-day-from="{{ $dayFrom }}">
                @foreach (MonthlyRepeat::cases() as $case)
                    <option value="{{ $case->value }}" data-mh-alone="{{ $case->words(null) }}" data-mh-on-day="{{ $case->onDay() }}" @if ($case->fit() !== null) data-mh-fits="{{ $case->fit() }}" data-mh-instead="{{ $case->instead()?->value }}" @endif @selected($case === $monthly) @if (! RepeatStart::takes($start, $case->fit())) hidden @endif>{{ $case->words($start) }}</option>
                @endforeach
            </select>
            @if ($monthlyFault !== null)
                <div class="invalid-feedback d-block">{{ $monthlyFault }}</div>
            @endif
        </x-fits>
    </x-fits>

    <x-fits as="fieldset" class="mb-3" :when="SessionInput::REPEAT.':'.$ruleValues" :current="$presetValue" data-testid="repeatEnds">
        <legend class="form-label">Ends</legend>
        <div class="form-check">
            <input class="form-check-input" type="radio" id="{{ $form }}-endsNever" name="{{ SessionInput::REPEAT_ENDS }}" value="{{ RepeatEnd::Never->value }}" @checked($end === RepeatEnd::Never)>
            <label class="form-check-label" for="{{ $form }}-endsNever">Never</label>
        </div>
        <div class="form-check d-flex flex-wrap align-items-center gap-2">
            <input class="form-check-input" type="radio" id="{{ $form }}-endsOn" name="{{ SessionInput::REPEAT_ENDS }}" value="{{ RepeatEnd::On->value }}" @checked($end === RepeatEnd::On)>
            <label class="form-check-label" for="{{ $form }}-endsOn">On</label>
            <input type="date" @class(['form-control', 'w-auto', 'is-invalid' => $fault('recurrence.until') !== null]) name="recurrence[until]" value="{{ $until }}" aria-label="The day it ends">
        </div>
        @if ($fault('recurrence.until') !== null)
            <div class="invalid-feedback d-block">{{ $fault('recurrence.until') }}</div>
        @endif
        <div class="form-check d-flex flex-wrap align-items-center gap-2">
            <input class="form-check-input" type="radio" id="{{ $form }}-endsAfter" name="{{ SessionInput::REPEAT_ENDS }}" value="{{ RepeatEnd::After->value }}" @checked($end === RepeatEnd::After)>
            <label class="form-check-label" for="{{ $form }}-endsAfter">After</label>
            <input type="number" min="2" max="367" @class(['form-control', 'w-auto', 'is-invalid' => $fault('recurrence.count') !== null]) name="recurrence[count]" value="{{ $count }}" aria-label="Occurrences"
                   data-mh-value-by="{{ SessionInput::REPEAT }}" data-mh-values="{{ json_encode($counts, JSON_THROW_ON_ERROR) }}">
            <span>occurrences</span>
        </div>
        @if ($fault('recurrence.count') !== null)
            <div class="invalid-feedback d-block">{{ $fault('recurrence.count') }}</div>
        @endif
        @if ($fault(SessionInput::REPEAT_ENDS) !== null)
            <div class="invalid-feedback d-block">{{ $fault(SessionInput::REPEAT_ENDS) }}</div>
        @endif
    </x-fits>
@endif
