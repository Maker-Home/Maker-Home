{{--
    The form that repeats an event (App\Http\Controllers\Admin\Events\ShowRepeatEvent, EVT-15), as the
    usual calendars draw it: "Repeat", a list of the usual rules worked out from the first meeting
    (App\Support\Admin\Events\RepeatPreset), the first chosen, and Custom…, which alone shows the custom
    rule: "Repeat every" a number and day, week, month or year, said in the number's form; for weeks,
    "Repeat on", a row of seven weekday buttons, Monday first, the event's own day pressed and fixed; for
    months, its day of the month, its numbered weekday where that is the first to the fourth, or the last
    such weekday where it is that. "Ends" is always drawn: Never, On a day, or After a number of
    occurrences, which starts at 13 for a weekly rule and 12 for a monthly one. The parts follow the
    choices by data-mh-shown-when, and the unit's words and the count by the marks of
    public/assets/formFits.js. $start is the first meeting's day in the organization's time zone
    (App\Support\Admin\Events\RepeatStart), for the words alone, or null for an event with no meeting; the
    server judges the rule. The server's words on any part of the recurrence are drawn on its field, or
    under "Repeat" where the field is not drawn. $event is the event as readEvent answered it.
    It is a form's own page (<x-modal-page>): Save creates the events at once, with $idempotencyKey, so a
    second press makes one set. Where the repeats were answered as a double booking, it shows the
    warning, and Save anyway makes them as they are.
--}}
@use('App\ApiClient\RecurrenceFrequency')
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Http\Controllers\Admin\Events\RepeatEvent')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Admin\Events\MonthlyRepeat')
@use('App\Support\Admin\Events\RepeatEnd')
@use('App\Support\Admin\Events\RepeatPreset')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = RepeatEvent::FORM;
    $refused = $faults->form === $form;
    $refusal = $faults->refusalFor($form);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $sent = static function (string $field, string $default) use ($refused): string {
        $value = $refused ? old($field, $default) : $default;

        return is_string($value) ? $value : $default;
    };
    $presets = RepeatPreset::offered($start);
    $preset = $sent(EventInput::REPEAT, '');
    $preset = isset($presets[$preset]) ? $preset : (string) array_key_first($presets);
    $custom = $preset === RepeatPreset::Custom->value;
    $frequency = RecurrenceFrequency::tryFrom($sent('recurrence.frequency', '')) ?? RecurrenceFrequency::Weekly;
    $interval = $sent('recurrence.interval', '1');
    $pressed = $refused && is_array(old('recurrence.byDay')) ? old('recurrence.byDay') : [];
    $end = RepeatEnd::tryFrom($sent(EventInput::REPEAT_ENDS, '')) ?? RepeatEnd::After;
    $counts = [
        RepeatPreset::Weekly->value => 13,
        RepeatPreset::MonthlyWeekday->value => 12,
        RepeatPreset::MonthlyLast->value => 12,
        RepeatPreset::MonthlyDay->value => 12,
    ];
    $count = $sent('recurrence.count', (string) ($counts[$preset] ?? 13));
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
    $months = [];
    if ($start !== null) {
        $months[MonthlyRepeat::Day->value] = 'Monthly on day '.$start->day;
        if ($start->numberedWeekday() !== null) {
            $months[MonthlyRepeat::Weekday->value] = 'Monthly on the '.EventWords::numberedWeekday($start->numberedWeekday());
        }
        if ($start->lastWeekday() !== null) {
            $months[MonthlyRepeat::Last->value] = 'Monthly on the '.EventWords::numberedWeekday($start->lastWeekday());
        }
    }
    $monthly = $sent(EventInput::MONTHLY, '');
    $monthly = isset($months[$monthly]) ? $monthly : MonthlyRepeat::Day->value;
    $presetFault = $custom
        ? $fault(EventInput::REPEAT)
        : $fault(EventInput::REPEAT, 'recurrence', 'recurrence.frequency', 'recurrence.interval', 'recurrence.byDay', 'recurrence.byMonthDay', EventInput::MONTHLY);
    $everyFault = $custom ? $fault('recurrence.interval', 'recurrence.frequency', 'recurrence') : null;
    $weekdayFault = $custom && $frequency === RecurrenceFrequency::Weekly ? $fault('recurrence.byDay') : null;
    $monthlyFault = $custom && $frequency === RecurrenceFrequency::Monthly ? $fault(EventInput::MONTHLY, 'recurrence.byMonthDay', 'recurrence.byDay') : null;
    $frequencyName = 'recurrence[frequency]';
@endphp
<x-layouts.admin title="Repeat the event" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="Repeat the event" id="repeatEvent" testid="repeatForm" save="Save"
                  :back="route('admin.events.show', ['eventId' => $event->id])"
                  :action="route('admin.events.makeRepeats', ['eventId' => $event->id])"
                  :refusal="$doubleBooked ? null : $refusal">
        <x-slot:actions>@include('admin.events.saveAnyway', ['refusal' => $refusal])</x-slot:actions>
        <x-slot:line>{{ $event->title }}</x-slot:line>
        @include('admin.events.doubleBooking', ['refusal' => $refusal])
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">

        <div class="mb-3" data-testid="repeatPreset">
            <label class="form-label" for="{{ $form }}-repeat">Repeat</label>
            <select @class(['form-select', 'is-invalid' => $presetFault !== null]) id="{{ $form }}-repeat" name="{{ EventInput::REPEAT }}">
                @foreach ($presets as $value => $words)
                    <option value="{{ $value }}" @selected($value === $preset)>{{ $words }}</option>
                @endforeach
            </select>
            @if ($presetFault !== null)
                <div class="invalid-feedback d-block">{{ $presetFault }}</div>
            @endif
        </div>

        <div data-mh-shown-when="{{ EventInput::REPEAT }}:{{ RepeatPreset::Custom->value }}" data-testid="repeatCustom">
            <div class="mb-3" data-testid="repeatEvery">
                <label class="form-label" for="{{ $form }}-interval">Repeat every</label>
                <div class="d-flex flex-wrap gap-2">
                    <input type="number" min="1" max="99" @class(['form-control', 'w-auto', 'is-invalid' => $everyFault !== null]) id="{{ $form }}-interval" name="recurrence[interval]" value="{{ $interval }}">
                    <select @class(['form-select', 'w-auto', 'is-invalid' => $everyFault !== null]) id="{{ $form }}-frequency" name="{{ $frequencyName }}" aria-label="Day, week, month or year" data-mh-plural-of="recurrence[interval]">
                        @foreach (RecurrenceFrequency::cases() as $case)
                            <option value="{{ $case->value }}" data-mh-one="{{ EventWords::unit($case, 1) }}" data-mh-many="{{ EventWords::unit($case, 2) }}" @selected($case === $frequency)>{{ EventWords::unit($case, $plural ? 2 : 1) }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($everyFault !== null)
                    <div class="invalid-feedback d-block">{{ $everyFault }}</div>
                @endif
            </div>

            @if ($start !== null)
                <fieldset class="mb-3" data-mh-shown-when="{{ $frequencyName }}:{{ RecurrenceFrequency::Weekly->value }}" data-testid="repeatOn">
                    <legend class="form-label">Repeat on</legend>
                    <div class="d-flex flex-nowrap gap-1">
                        @foreach (EventWords::WEEKDAYS as $code => $weekday)
                            @php($own = $start->weekday === $code)
                            <input type="checkbox" class="btn-check" id="{{ $form }}-day-{{ $code }}" name="recurrence[byDay][]" value="{{ $code }}" autocomplete="off" data-testid="weekday-{{ $code }}" @checked($own || in_array($code, $pressed, true)) @disabled($own)>
                            <label class="btn btn-sm btn-icon btn-outline-primary rounded-circle" for="{{ $form }}-day-{{ $code }}"><span aria-hidden="true">{{ $weekday[0] }}</span><span class="visually-hidden">{{ $weekday }}</span></label>
                        @endforeach
                    </div>
                    @if ($weekdayFault !== null)
                        <div class="invalid-feedback d-block">{{ $weekdayFault }}</div>
                    @endif
                </fieldset>

                <div class="mb-3" data-mh-shown-when="{{ $frequencyName }}:{{ RecurrenceFrequency::Monthly->value }}" data-testid="repeatMonthly">
                    <select @class(['form-select', 'is-invalid' => $monthlyFault !== null]) id="{{ $form }}-monthly" name="{{ EventInput::MONTHLY }}" aria-label="Day of the month">
                        @foreach ($months as $value => $words)
                            <option value="{{ $value }}" @selected($value === $monthly)>{{ $words }}</option>
                        @endforeach
                    </select>
                    @if ($monthlyFault !== null)
                        <div class="invalid-feedback d-block">{{ $monthlyFault }}</div>
                    @endif
                </div>
            @endif
        </div>

        <fieldset class="mb-3" data-testid="repeatEnds">
            <legend class="form-label">Ends</legend>
            <div class="form-check">
                <input class="form-check-input" type="radio" id="{{ $form }}-endsNever" name="{{ EventInput::REPEAT_ENDS }}" value="{{ RepeatEnd::Never->value }}" @checked($end === RepeatEnd::Never)>
                <label class="form-check-label" for="{{ $form }}-endsNever">Never</label>
            </div>
            <div class="form-check d-flex flex-wrap align-items-center gap-2">
                <input class="form-check-input" type="radio" id="{{ $form }}-endsOn" name="{{ EventInput::REPEAT_ENDS }}" value="{{ RepeatEnd::On->value }}" @checked($end === RepeatEnd::On)>
                <label class="form-check-label" for="{{ $form }}-endsOn">On</label>
                <input type="date" @class(['form-control', 'w-auto', 'is-invalid' => $fault('recurrence.until') !== null]) name="recurrence[until]" value="{{ $until }}" aria-label="The day it ends">
            </div>
            @if ($fault('recurrence.until') !== null)
                <div class="invalid-feedback d-block">{{ $fault('recurrence.until') }}</div>
            @endif
            <div class="form-check d-flex flex-wrap align-items-center gap-2">
                <input class="form-check-input" type="radio" id="{{ $form }}-endsAfter" name="{{ EventInput::REPEAT_ENDS }}" value="{{ RepeatEnd::After->value }}" @checked($end === RepeatEnd::After)>
                <label class="form-check-label" for="{{ $form }}-endsAfter">After</label>
                <input type="number" min="2" max="367" @class(['form-control', 'w-auto', 'is-invalid' => $fault('recurrence.count') !== null]) name="recurrence[count]" value="{{ $count }}" aria-label="Occurrences"
                       data-mh-value-by="{{ EventInput::REPEAT }}" data-mh-values="{{ json_encode($counts, JSON_THROW_ON_ERROR) }}">
                <span>occurrences</span>
            </div>
            @if ($fault('recurrence.count') !== null)
                <div class="invalid-feedback d-block">{{ $fault('recurrence.count') }}</div>
            @endif
            @if ($fault(EventInput::REPEAT_ENDS) !== null)
                <div class="invalid-feedback d-block">{{ $fault(EventInput::REPEAT_ENDS) }}</div>
            @endif
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
