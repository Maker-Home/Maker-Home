{{--
    The form that repeats an event (App\Http\Controllers\Admin\Events\ShowRepeatEvent, EVT-15): how it
    repeats as three plain choices, the weeks apart for the first, and how many events to make. Pressing
    on goes to a step that says how many events will be made before anything is made
    (admin.events.repeatReview). $managed is the event as readManagedEvent answered it, $event its
    calendar part. It is a form's own page (<x-modal-page>).
--}}
@use('App\ApiClient\EventRepeatPattern')
@use('App\Http\Controllers\Admin\Events\RepeatEvent')
@use('App\Support\Admin\Events\EventWords')
@php
    $form = RepeatEvent::FORM;
    $refused = $faults->form === $form;
    $pattern = $refused && is_string(old('pattern')) ? old('pattern') : EventRepeatPattern::EveryWeeks->value;
    $patterns = [];
    foreach (EventRepeatPattern::cases() as $case) {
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
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $event->title }}. Each repeat is an event of its own, at the same time of day, with the same facts and location. The next step says how many it creates before anything is created.</x-slot:line>
        <div class="mb-3">
            <x-choices name="pattern" id="{{ $form }}-pattern" label="How it repeats" :value="$pattern" :choices="$patterns" />
            @if ($faults->fieldFor($form, 'pattern') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'pattern') }}</div>
            @endif
            <div class="form-hint">On the same weekday, the second Saturday stays the second Saturday. On the last such weekday, the last Friday stays the last Friday. A fifth weekday of a month repeats only as the last.</div>
        </div>
        <div data-mh-shown-when="pattern:{{ EventRepeatPattern::EveryWeeks->value }}">
            @include('admin.shared.field', ['form' => $form, 'field' => 'weeks', 'name' => 'weeks', 'label' => 'How many weeks apart', 'type' => 'number', 'value' => '1', 'hint' => 'From 1, every week, to 8.'])
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => 'times', 'name' => 'times', 'label' => 'How many more events', 'type' => 'number', 'required' => true, 'value' => '', 'hint' => 'From 1 to 52. A night every week for a year is 51 more after this one.'])
    </x-modal-page>
</x-layouts.admin>
