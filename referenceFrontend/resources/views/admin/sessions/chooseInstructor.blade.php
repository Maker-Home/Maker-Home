{{--
    The form that adds an instructor to a class, a form's own page that Add instructor on the session's card
    Instructors opens in a modal: a choice among the program's instructors not named on it, and for a session of
    a run which sessions take the person (EVT-11, EVT-15). $offered are the instructors to choose from, Add
    drawn disabled with a link to the program's page where none is left; $etag the session's version tag the
    form carries. The button alone carries the count the read answered, "Add" or "Save 4 sessions", following
    the choice, and a button of a range sends that range itself. Its save redraws the card with how the
    instructors are paid, and a refusal draws the form again here.
--}}
@use('App\ApiClient\SessionRange')
@use('App\Http\Controllers\Admin\Sessions\AddSessionInstructor')
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Http\Controllers\Admin\Sessions\SessionInstructorCard')
@use('App\Http\Controllers\Admin\Sessions\ShowChooseSessionInstructor')
@php
    $form = SessionInstructorCard::FORM;
    $runRanges = $session->ranges !== null && $session->ranges->thisAndFollowing !== null ? $session->ranges : null;
    $rangeCounts = $runRanges === null ? [] : array_filter([SessionRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, SessionRange::AllSessions->value => $runRanges->allSessions], static fn ($count): bool => $count !== null && $count->sessions > 0);
    $sessions = static fn (int $count): string => $count === 1 ? '1 session' : $count.' sessions';
    $rangeNow = $runRanges === null ? null : \App\Support\Admin\Sessions\SessionDetailsDrawn::rangeChosen(request(), $runRanges, $faults, $form.'Add', true);
    $personFault = $faults->fieldFor($form, AddSessionInstructor::PERSON);
@endphp
<x-layouts.admin :title="ShowChooseSessionInstructor::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page operation="setSessionInstructors" :title="ShowChooseSessionInstructor::TITLE" id="chooseInstructor" testid="chooseInstructor" save="Add"
                  :back="route('admin.sessions.show', ['sessionId' => $session->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])" :action="route('admin.sessions.instructors.add', ['sessionId' => $session->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])"
                  :refusal="$faults->refusalFor($form)" :etag="$etag" :saveShownWhen="$runRanges !== null && $offered !== [] ? 'range:'.SessionRange::ThisSession->value : null" :saveCurrent="$rangeNow"
                  :saveDisabled="$offered === [] ? 'Every instructor of the program is on this class already.' : null">
        <x-slot:line>To {{ $session->title }}.</x-slot:line>
        <input type="hidden" name="{{ AddSessionInstructor::FROM }}" value="{{ AddSessionInstructor::FROM_CHOICE }}">
        @if ($offered === [])
            <p class="mb-0" data-testid="noneOffered">Every instructor of the program is on this class already. Add one to the program first: <a href="{{ route('admin.programs.show', ['programId' => $session->program?->id ?? '']) }}" data-testid="programInstructors">Program instructors</a>.</p>
        @else
            @if ($runRanges !== null)
                @include('admin.sessions.rangeChoice', ['form' => $form.'Add', 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => true])
            @endif
            <x-field :field="AddSessionInstructor::PERSON" id="addInstructorChoice" label="Instructor" type="select" required :error="$personFault" testid="instructorChoice">
                @foreach ($offered as $person)
                    <option value="{{ $person->id }}" @selected(old(AddSessionInstructor::PERSON) === $person->id)>{{ $person->name }}</option>
                @endforeach
            </x-field>
        @endif
        @if ($offered !== [] && $rangeCounts !== [])
            <x-slot:actions>
                @foreach ($rangeCounts as $range => $rangeCount)
                    <x-button variant="primary" :name="SessionInput::RANGE" :value="$range" :shown-when="'range:'.$range" :current="$rangeNow" :testid="'addRange-'.$range">Save {{ $sessions($rangeCount->sessions) }}</x-button>
                @endforeach
            </x-slot:actions>
        @endif
    </x-modal-page>
</x-layouts.admin>
