{{--
    The form that corrects when an instructor started and stopped one meeting of a class
    (App\Http\Controllers\Admin\Events\ShowCorrectTimeEntry, INS-2). It is a form's own page
    (<x-modal-page>): the Class time card opens it in a modal, and it is a page of its own with script off.
    The meeting, the instructor and the scheduled times are facts ($shown), with the last correction's
    reason and who made it when ($corrected, null for none). Started and Ended are each a date and a time
    in the organization's time zone, filled with what is recorded ($started, $stopped, empty for not recorded),
    each carrying beside it the moment it showed; Reason. A refusal comes back here, in the server's
    words, by its field, with what was typed.
--}}
@use('App\Http\Controllers\Admin\Events\CorrectTimeEntry')
@use('App\Http\Controllers\Admin\Events\ShowCorrectTimeEntry')
@php
    $refused = $faults->refusalFor(CorrectTimeEntry::FORM);
    $again = $faults->form === CorrectTimeEntry::FORM;
    $times = [
        'startedAt' => ['label' => 'Started', 'id' => 'correctTimeStarted', 'value' => $started, 'moment' => $entry->startedAt],
        'stoppedAt' => ['label' => 'Ended', 'id' => 'correctTimeEnded', 'value' => $stopped, 'moment' => $entry->stoppedAt],
    ];
@endphp
<x-layouts.admin :title="ShowCorrectTimeEntry::TITLE" width="reading">
    <x-modal-page :title="ShowCorrectTimeEntry::TITLE" id="correctTime" testid="correctTimeForm" save="Save" method="put"
                  :back="route('admin.events.attendance.meeting', ['eventId' => $eventId, 'meetingId' => $entry->meetingId])"
                  :action="route('admin.events.attendance.timeEntry.correct', ['eventId' => $eventId, 'meetingId' => $entry->meetingId, 'personId' => $entry->instructor->id])"
                  :refusal="$refused" :etag="\App\Support\Admin\RecordTags::forForm(request(), CorrectTimeEntry::FORM, $entry->etag)">
        <x-facts class="mb-3" testid="correctTimeFacts">
            <x-facts.fact label="Meeting" :value="$shown['day']" />
            <x-facts.fact label="Instructor" :value="$shown['instructor']" />
            <x-facts.fact label="Scheduled" :value="$shown['scheduled']" />
            @if ($corrected !== null)
                <x-facts.fact label="Corrected" :value="$corrected" />
            @endif
        </x-facts>
        @foreach ($times as $field => $time)
            <div class="mb-3">
                <label class="form-label" for="{{ $time['id'] }}">{{ $time['label'] }}</label>
                <input type="datetime-local" @class(['form-control', 'is-invalid' => $refused?->concerns($field)]) id="{{ $time['id'] }}" name="{{ $field }}" value="{{ $again ? old($field, '') : $time['value'] }}" aria-describedby="{{ $time['id'] }}Error">
                <input type="hidden" name="{{ $field.CorrectTimeEntry::SHOWN }}" value="{{ $time['moment']?->format(DATE_ATOM) }}">
                <x-admin.field-error :field="$field" :id="$time['id'].'Error'" />
            </div>
        @endforeach
        <div class="mb-3">
            <label class="form-label required" for="correctTimeReason">Reason</label>
            <textarea @class(['form-control', 'is-invalid' => $refused?->concerns('reason')]) id="correctTimeReason" name="reason" rows="2" maxlength="500" required aria-describedby="correctTimeReasonError">{{ $again ? old('reason', '') : '' }}</textarea>
            <x-admin.field-error field="reason" id="correctTimeReasonError" />
        </div>
    </x-modal-page>
</x-layouts.admin>
