{{--
    The form an instructor schedules a class with (App\Http\Controllers\Portal\Teaching\ShowScheduleClass,
    EVT-11, POR-12), a page of its own made for a phone (<x-modal-page>): Course, a choice among the
    courses the person teaches ($courses), the one chosen ($course) first; Date; Start time; End time,
    drawn where the course chosen states no length, and otherwise the end worked out from its length and
    shown ($ends); Areas, each with the part it is held for (admin.events.meetingAreas, EVT-25), chosen
    among $areas; and Schedule. With no course, it says so and asks nothing.

    A double booking is the admin's warning at the area and the time (admin.events.doubleBooking), with
    Schedule anyway beside Schedule, which sends the same with the double booking allowed; it is a submit
    button with a name and a value, so it works with script off. Every other refusal is drawn at the top in
    the server's words and at each field it names, with what was typed kept. $idempotencyKey is the key the
    form sends, so a second press makes no second class.
--}}
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Portal\Teaching\ScheduleClass')
@use('App\Http\Controllers\Portal\Teaching\ShowScheduleClass')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refusal = $faults->refusalFor($form);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $courseFault = $faults->fieldFor($form, 'courseId');
@endphp
<x-layouts.portal :title="ShowScheduleClass::TITLE" width="reading">
    @if ($courses === [])
        <x-page-header :title="ShowScheduleClass::TITLE" :back="$back" back-label="Classes" />
        <x-card title="Courses" id="scheduleCourses" testid="scheduleCourses">
            <x-empty icon="calendar-event" testid="noCourseToSchedule">No courses to teach</x-empty>
        </x-card>
    @else
        <x-modal-page :title="ShowScheduleClass::TITLE" id="scheduleClass" testid="scheduleClassForm" save="Schedule"
                      :back="$back" :action="$action" :refusal="$doubleBooked ? null : $refusal">
            <x-slot:actions>
                @if ($doubleBooked)
                    <x-button :name="ScheduleClass::DOUBLE_BOOKING" value="1" testid="scheduleAnyway">Schedule anyway</x-button>
                @endif
            </x-slot:actions>
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            <x-field field="courseId" :id="$form.'-courseId'" label="Course" type="select" :value="$course?->id" :error="$courseFault"
                     :options="collect($courses)->mapWithKeys(static fn ($offered): array => [$offered->id => $offered->name])->all()" />
            <x-field-row>
                <x-field :form="$form" :faults="$faults" field="date" label="Date" type="date" width="short" required />
                <x-field :form="$form" :faults="$faults" field="startTime" label="Start time" type="time" width="short" required api-field="meetings.0.startsAt" />
                @if ($course?->lengthSeconds === null)
                    <x-field :form="$form" :faults="$faults" field="endTime" label="End time" type="time" width="short" required api-field="meetings.0.endsAt" />
                @else
                    <div class="mb-3" data-testid="endShown">
                        <span class="form-label">End time</span>
                        <p class="form-control-plaintext mb-0">{{ $ends }}</p>
                    </div>
                @endif
            </x-field-row>
            @include('admin.events.meetingAreas', ['form' => $form, 'faults' => $faults, 'prefix' => 'meetings.0.areas', 'rows' => \App\Support\Admin\Events\MeetingAreaRows::typed($faults->form === $form && is_array(old('meetings.0.areas')) ? old('meetings.0.areas') : []), 'areaChoices' => \App\Support\Admin\Events\MeetingAreaRows::choices($areas), 'mark' => \App\Support\Kit\Repeater::PLACE])
            @include('admin.events.doubleBooking', ['refusal' => $refusal])
        </x-modal-page>
    @endif
</x-layouts.portal>
