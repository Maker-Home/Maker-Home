{{--
    The form an instructor schedules a class with (App\Http\Controllers\Portal\Teaching\ShowScheduleClass,
    EVT-11, POR-12), a page of its own made for a phone (<x-modal-page>): Course, a choice among the
    courses the person teaches ($courses), the one chosen ($course) first; Date; Start time; End time,
    drawn where the course chosen states no length, and otherwise the end worked out from its length and
    shown ($ends); Area, a choice among $areas; and Schedule. With no course, it says so and asks nothing.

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
    $refused = $faults->form === $form;
    $areaNow = $refused && is_string(old('areaId')) ? old('areaId') : '';
    $courseFault = $faults->fieldFor($form, 'courseId');
    $areaFault = $faults->fieldFor($form, 'areaId');
@endphp
<x-layouts.portal :title="ShowScheduleClass::TITLE" width="reading">
    @if ($courses === [])
        <x-page-header :title="ShowScheduleClass::TITLE" :back="$back" back-label="Teaching" />
        <x-card title="Courses" id="scheduleCourses" testid="scheduleCourses">
            <x-empty icon="calendar-event" testid="noCourseToSchedule">No courses to teach</x-empty>
        </x-card>
    @else
        <x-modal-page :title="ShowScheduleClass::TITLE" id="scheduleClass" testid="scheduleClassForm" save="Schedule"
                      :back="$back" :action="$action" :refusal="$doubleBooked ? null : $refusal">
            <x-slot:actions>
                @if ($doubleBooked)
                    <button type="submit" class="btn btn-warning" name="{{ ScheduleClass::DOUBLE_BOOKING }}" value="1" data-testid="scheduleAnyway">Schedule anyway</button>
                @endif
            </x-slot:actions>
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            <div class="mb-3">
                <label class="form-label" for="{{ $form }}-courseId">Course</label>
                <select @class(['form-select', 'is-invalid' => $courseFault !== null]) id="{{ $form }}-courseId" name="courseId"
                        @if ($courseFault !== null) aria-invalid="true" aria-describedby="{{ $form }}-courseId-error" @endif>
                    @foreach ($courses as $offered)
                        <option value="{{ $offered->id }}" @selected($course?->id === $offered->id)>{{ $offered->name }}</option>
                    @endforeach
                </select>
                @if ($courseFault !== null)
                    <div class="invalid-feedback" id="{{ $form }}-courseId-error">{{ $courseFault }}</div>
                @endif
            </div>
            @include('admin.shared.field', ['form' => $form, 'field' => 'date', 'name' => 'date', 'label' => 'Date', 'type' => 'date', 'required' => true])
            @include('admin.shared.field', ['form' => $form, 'field' => 'startTime', 'apiField' => 'meetings.0.startsAt', 'name' => 'startTime', 'label' => 'Start time', 'type' => 'time', 'required' => true])
            @if ($course?->lengthSeconds === null)
                @include('admin.shared.field', ['form' => $form, 'field' => 'endTime', 'apiField' => 'meetings.0.endsAt', 'name' => 'endTime', 'label' => 'End time', 'type' => 'time', 'required' => true])
            @else
                <div class="mb-3" data-testid="endShown">
                    <span class="form-label">End time</span>
                    <p class="form-control-plaintext mb-0">{{ $ends }}</p>
                </div>
            @endif
            <div class="mb-3">
                <label class="form-label required" for="{{ $form }}-areaId">Area</label>
                <select @class(['form-select', 'is-invalid' => $areaFault !== null]) id="{{ $form }}-areaId" name="areaId" required
                        @if ($areaFault !== null) aria-invalid="true" aria-describedby="{{ $form }}-areaId-error" @endif>
                    <option value="">Choose an area</option>
                    @foreach ($areas as $area)
                        <option value="{{ $area->id }}" @selected($areaNow === $area->id)>{{ $area->name }}</option>
                    @endforeach
                </select>
                @if ($areaFault !== null)
                    <div class="invalid-feedback" id="{{ $form }}-areaId-error">{{ $areaFault }}</div>
                @endif
            </div>
            @include('admin.events.doubleBooking', ['refusal' => $refusal])
        </x-modal-page>
    @endif
</x-layouts.portal>
