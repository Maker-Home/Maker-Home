{{--
    The rows of the form that sets weekly hours (ACC-16, MEM-3), the one set of fields of a plan's Edit
    hours (admin.memberships.hoursForm) and an area's (admin.places.hoursForm), each opened in a modal from
    its Hours card. $form is the form's name on its page, as its refusal names it; $periods the hours as the
    API answered them. One row for each period, or one empty row where there is none, with Remove on each
    and "+ Add hours" under them (<x-repeater>, admin.shared.hoursRow, which says what a row holds). After a
    refused sending, or a press of Add or Remove with script off, every row is drawn as it was sent
    (App\Support\Admin\HoursInput::rows()), a refusal that names a row's field is drawn beside that row,
    and one that names none of them above the rows, each in the server's words. The frontend checks no
    time: the server does.
--}}
@use('App\ApiClient\Weekday')
@use('App\Support\Admin\HoursInput')
@php
    $field = HoursInput::FIELD;
    $hoursRows = HoursInput::rows($periods, $faults->form === $form && is_array(old($field)) ? old($field) : null);
    $rowFaults = [];
    $listFaults = [];
    foreach ($faults->refusalFor($form)?->fields ?? [] as $named => $words) {
        $named = (string) $named;
        if (preg_match('/^'.$field.'\.(\d+)\.(\w+)$/', $named, $at) === 1 && isset($hoursRows[(int) $at[1]])) {
            $rowFaults[(int) $at[1]][$at[2]] = $words;
        } elseif ($named === $field || str_starts_with($named, $field.'.')) {
            $listFaults[$words] = $words;
        }
    }
@endphp
<p class="form-hint mt-0" data-testid="hoursHint">Use 24-hour time, such as 09:00 and 17:30, in the organization's time zone. Use 24:00 for midnight. With no hours, every hour is allowed.</p>
@foreach ($listFaults as $words)
    <div class="invalid-feedback d-block mb-2" data-testid="hoursFault">{{ $words }}</div>
@endforeach
<x-repeater :name="$field" thing="hours" :rows="$hoursRows" :blank="['dayOfWeek' => Weekday::Monday->value, 'opens' => '', 'closes' => '']" row="admin.shared.hoursRow"
            :with="['form' => $form, 'rowFaults' => $rowFaults]" />
