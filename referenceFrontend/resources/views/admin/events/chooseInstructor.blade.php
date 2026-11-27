{{--
    The form that adds an instructor to a class (App\Http\Controllers\Admin\Events\ShowChooseEventInstructor,
    EVT-11): a choice among $offered, its course's instructors not named on it yet, carrying the event's
    version tag ($etag). Where none is left to offer, it says so, with a link to the course's page, and Add
    is drawn disabled. For an event of a run it first asks which events take the person
    (admin/events/rangeChoice.blade.php, EVT-15); the button alone carries the count the read answered,
    "Add" or "Save 4 events", following the choice by data-mh-shown-when (public/assets/formFits.js, which
    this page and the event's page load), and a button of a range sends that range itself. A form's own page
    (<x-modal-page>), which Add instructor on the event's card Instructors opens in a modal; its save redraws
    the card with how the instructors are paid (ShowEvent::INSTRUCTORS), and a refusal draws it again here.
--}}
@use('App\ApiClient\EventRange')
@use('App\Http\Controllers\Admin\Events\AddEventInstructor')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Http\Controllers\Admin\Events\EventInstructorCard')
@use('App\Http\Controllers\Admin\Events\ShowChooseEventInstructor')
@php
    $form = EventInstructorCard::FORM;
    $runRanges = $event->ranges !== null && $event->ranges->thisAndFollowing !== null ? $event->ranges : null;
    $rangeCounts = $runRanges === null ? [] : array_filter([EventRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, EventRange::AllEvents->value => $runRanges->allEvents], static fn ($count): bool => $count !== null && $count->events > 0);
    $events = static fn (int $count): string => $count === 1 ? '1 event' : $count.' events';
    $personFault = $faults->fieldFor($form, AddEventInstructor::PERSON);
@endphp
<x-layouts.admin :title="ShowChooseEventInstructor::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="ShowChooseEventInstructor::TITLE" id="chooseInstructor" testid="chooseInstructor" save="Add"
                  :back="route('admin.events.show', ['eventId' => $event->id])" :action="route('admin.events.instructors.add', ['eventId' => $event->id])"
                  :refusal="$faults->refusalFor($form)" :etag="$etag" :saveShownWhen="$runRanges !== null && $offered !== [] ? 'range:'.EventRange::ThisEvent->value : null"
                  :saveDisabled="$offered === [] ? 'Every instructor of the course is on this class already.' : null">
        <x-slot:line>To {{ $event->title }}.</x-slot:line>
        <input type="hidden" name="{{ AddEventInstructor::FROM }}" value="{{ AddEventInstructor::FROM_CHOICE }}">
        @if ($offered === [])
            <p class="mb-0" data-testid="noneOffered">Every instructor of the course is on this class already. Add one to the course first: <a href="{{ route('admin.courses.show', ['courseId' => $event->course?->id ?? '']) }}" data-testid="courseInstructors">Course instructors</a>.</p>
        @else
            @if ($runRanges !== null)
                @include('admin.events.rangeChoice', ['form' => $form.'Add', 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => true])
            @endif
            <div class="mb-3">
                <label class="form-label required" for="addInstructorChoice">Instructor</label>
                <select @class(['form-select', 'is-invalid' => $personFault !== null]) id="addInstructorChoice" name="{{ AddEventInstructor::PERSON }}" required data-testid="instructorChoice"
                        @if ($personFault !== null) aria-invalid="true" aria-describedby="addInstructorChoice-error" @endif>
                    @foreach ($offered as $person)
                        <option value="{{ $person->id }}" @selected(old(AddEventInstructor::PERSON) === $person->id)>{{ $person->name }}</option>
                    @endforeach
                </select>
                @if ($personFault !== null)
                    <div class="invalid-feedback" id="addInstructorChoice-error">{{ $personFault }}</div>
                @endif
            </div>
        @endif
        @if ($offered !== [] && $rangeCounts !== [])
            <x-slot:actions>
                @foreach ($rangeCounts as $range => $rangeCount)
                    <x-button variant="primary" :name="EventInput::RANGE" :value="$range" data-mh-shown-when="range:{{ $range }}" :testid="'addRange-'.$range">Save {{ $events($rangeCount->events) }}</x-button>
                @endforeach
            </x-slot:actions>
        @endif
    </x-modal-page>
</x-layouts.admin>
