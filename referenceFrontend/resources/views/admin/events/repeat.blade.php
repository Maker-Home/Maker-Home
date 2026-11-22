{{--
    The form that repeats an event (App\Http\Controllers\Admin\Events\ShowRepeatEvent, EVT-15): how it
    repeats as three plain choices, the weeks apart for the first, and how many events to make, sent as a
    recurrence; the server's words on any part of the recurrence are drawn under the choice. Pressing
    on goes to a step that says how many events will be made before anything is made
    (admin.events.repeatReview). $event is the event as readEvent answered it.
    It is a form's own page (<x-modal-page>). Where the repeats were answered as a double
    booking, it shows the warning, and Save anyway beside Continue makes them as they are, with
    $idempotencyKey, so a second press makes one set.
--}}
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Events\RepeatEvent')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Admin\Events\RepeatChoice')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = RepeatEvent::FORM;
    $refused = $faults->form === $form;
    $refusal = $faults->refusalFor($form);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $pattern = $refused && is_string(old('pattern')) ? old('pattern') : RepeatChoice::EveryWeeks->value;
    $patterns = [];
    foreach (RepeatChoice::cases() as $case) {
        $patterns[$case->value] = EventWords::pattern($case);
    }
@endphp
<x-layouts.admin title="Repeat the event" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="Repeat the event" id="repeatEvent" testid="repeatForm" save="Continue"
                  :back="route('admin.events.show', ['eventId' => $event->id])"
                  :action="route('admin.events.reviewRepeat', ['eventId' => $event->id])"
                  :refusal="$doubleBooked ? null : $refusal">
        <x-slot:actions>@include('admin.events.saveAnyway', ['refusal' => $refusal, 'formAction' => route('admin.events.makeRepeats', ['eventId' => $event->id])])</x-slot:actions>
        <x-slot:line>{{ $event->title }}. Each repeat is an event of its own, at the same time of day, with the same facts and location. The next step says how many it creates before anything is created.</x-slot:line>
        @include('admin.events.doubleBooking', ['refusal' => $refusal])
        @if ($doubleBooked)
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @endif
        <div class="mb-3">
            <x-choices name="pattern" id="{{ $form }}-pattern" label="How it repeats" :value="$pattern" :choices="$patterns" />
            @php($patternFault = $faults->fieldFor($form, 'pattern') ?? $faults->fieldFor($form, 'recurrence') ?? $faults->fieldFor($form, 'recurrence.byDay') ?? $faults->fieldFor($form, 'recurrence.count'))
            @if ($patternFault !== null && ! $doubleBooked)
                <div class="invalid-feedback d-block">{{ $patternFault }}</div>
            @endif
            <div class="form-hint">On the same weekday, the second Saturday stays the second Saturday. On the last such weekday, the last Friday stays the last Friday. A fifth weekday of a month repeats only as the last.</div>
        </div>
        <div data-mh-shown-when="pattern:{{ RepeatChoice::EveryWeeks->value }}">
            @include('admin.shared.field', ['form' => $form, 'field' => 'weeks', 'name' => 'weeks', 'label' => 'How many weeks apart', 'type' => 'number', 'value' => '1', 'hint' => 'From 1, every week, to 8.'])
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => 'times', 'name' => 'times', 'label' => 'How many more events', 'type' => 'number', 'required' => true, 'value' => '', 'hint' => 'From 1 to 52. A night every week for a year is 51 more after this one.'])
    </x-modal-page>
</x-layouts.admin>
