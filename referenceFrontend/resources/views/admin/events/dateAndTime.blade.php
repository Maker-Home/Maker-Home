{{--
    An event's day and times with how it repeats, one group, Date and time (EVT-15), as the usual calendars
    draw it: the form that makes an event (admin/events/new.blade.php) and the event's Edit
    (admin/events/edit.blade.php) both draw it, and how it repeats (admin.events.repeatFields) stands
    directly under the times.

    For a new event ($rows null) the times are its first meeting's Starts and Ends. For an event that
    exists, a row for each meeting it has, or one empty row where it has none, with Remove on each and
    "+ Add meeting" under them (<x-repeater>, admin.events.meetingRow); $rows holds each row's values
    (`id`, `startsAt`, `endsAt`, `shownStartsAt`, `shownEndsAt`), as drawn or as typed. A refusal the server
    gives the meetings as a whole, a refusal of the range among them, is drawn under the rows.

    $form is the form's name; $start the first meeting's day in the organization's zone
    (App\Support\Admin\Events\RepeatStart), as drawn or as typed, or null; $ofRun, $rule and $ruleDay say,
    for an event of a run, the rule drawn disabled (admin.events.repeatFields).
--}}
@use('App\ApiClient\RefusalCode')
@php
    $cells = ['id', 'startsAt', 'endsAt', 'shownStartsAt', 'shownEndsAt'];
    $wholeFault = $faults->refusalFor($form)?->knownCode() === RefusalCode::AreaClash ? null : $faults->fieldFor($form, 'meetings');
@endphp
<fieldset class="mb-3" data-testid="dateAndTime">
    <legend class="form-label">Date and time</legend>
    @if ($rows === null)
        @include('admin.shared.field', ['form' => $form, 'field' => 'meetings.0.startsAt', 'name' => 'meetings[0][startsAt]', 'label' => 'Starts', 'type' => 'datetime-local', 'hint' => 'Left empty, the event has no time yet.'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'meetings.0.endsAt', 'name' => 'meetings[0][endsAt]', 'label' => 'Ends', 'type' => 'datetime-local', 'hint' => 'For a class, leave it empty to use the course\'s duration.'])
    @else
        <div class="mb-3" data-testid="meetingRows">
            <p class="form-hint mt-0">An end left empty is the start and the event's duration.</p>
            <x-repeater name="meetings" thing="meeting" :rows="$rows" :blank="array_fill_keys($cells, '')" row="admin.events.meetingRow"
                        :with="['form' => $form, 'faults' => $faults]" />
            @if ($wholeFault !== null)
                <div class="invalid-feedback d-block" data-testid="meetingsRefused">{{ $wholeFault }}</div>
            @endif
        </div>
    @endif
    @include('admin.events.repeatFields', ['form' => $form, 'start' => $start, 'dayFrom' => 'meetings[0][startsAt]', 'onRepeat' => null, 'ofRun' => $ofRun ?? false, 'rule' => $rule ?? null, 'ruleDay' => $ruleDay ?? null])
</fieldset>
