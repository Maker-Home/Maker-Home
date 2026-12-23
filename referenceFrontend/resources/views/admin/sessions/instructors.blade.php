{{--
    Who teaches it, the card of a session's tab Session on the admin's page of it: each instructor by name with
    Remove behind a box that asks first, and Add instructor in the card's head (EVT-11, EVT-15, CERT-11).
    $instructors is the card's reading of the instructors, each a link to their page where it gives one, "No
    instructors yet" for none; $session the session, whose instructors not certified to teach its program now
    are said so beside their name, kept and nothing disabled, and whose ranges give Remove's button its count
    for a session of a run, "Remove" or "Remove from 4 sessions", a button of a range sending that range itself;
    $instructorsRedrawForm whether the page's form draws Instructor pay, when Add and Remove redraw it too. Add
    instructor stands while fewer than eight are named, under the hint that a class is not published without
    one, and opens in a modal the form that chooses among the program's instructors, or for an Event program the
    page that finds a person; the controls are never drawn on a canceled session and are drawn disabled with the
    kit's sentence for an admin who may not set the instructors. Where the new session's page picked people and
    their setting was refused, the card names them as not added. The card is the part #eventInstructors, Add and
    Remove redraw it and the page's head, a refusal is drawn at the card in the server's words, and every form
    works with script off.
--}}
@use('App\ApiClient\SessionRange')
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Http\Controllers\Admin\Sessions\SessionInstructorCard')
@use('App\Support\Admin\RecordTags')
@php
    $instructorsRefused = $faults->refusalFor(SessionInstructorCard::FORM);
    // The people picked on the new session's page whose setting was refused once it was made, by name.
    $picked = $faults->form === \App\Http\Controllers\Admin\Sessions\ChangeSession::FORM ? old(\App\Support\Kit\Pills::NAMES.'.'.\App\Http\Controllers\Admin\Sessions\CreateSession::INSTRUCTORS) : null;
    $notAdded = is_array($picked) ? array_values(array_filter($picked, is_string(...))) : [];
    $runRanges = $session->ranges !== null && $session->ranges->thisAndFollowing !== null ? $session->ranges : null;
    $rangeCounts = $runRanges === null ? [] : array_filter([SessionRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, SessionRange::AllSessions->value => $runRanges->allSessions], static fn ($count): bool => $count !== null && $count->sessions > 0);
    $sessions = static fn (int $count): string => $count === 1 ? '1 session' : $count.' sessions';
@endphp
<section id="eventInstructors" data-mh-part class="card mh-card mb-3" aria-labelledby="eventInstructorsTitle" data-testid="instructors">
    <div class="card-header">
        <h3 class="card-title" id="eventInstructorsTitle">Who teaches it</h3>
        @if ($instructors['room'])
            <div class="card-actions">
                @if ($instructorsRedrawForm)
                    <x-button small :href="SessionInstructorCard::fromTheRoll($session) ? route('admin.sessions.instructors.find', ['sessionId' => $session->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())]) : route('admin.sessions.instructors.choose', ['sessionId' => $session->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])" modal :target="\App\Http\Controllers\Admin\Sessions\ShowSession::INSTRUCTORS_AND_PAY" operation="setSessionInstructors" testid="addInstructor">Add instructor</x-button>
                @else
                    <x-button small :href="SessionInstructorCard::fromTheRoll($session) ? route('admin.sessions.instructors.find', ['sessionId' => $session->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())]) : route('admin.sessions.instructors.choose', ['sessionId' => $session->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])" modal :target="\App\Http\Controllers\Admin\Sessions\ShowSession::INSTRUCTORS" operation="setSessionInstructors" testid="addInstructor">Add instructor</x-button>
                @endif
            </div>
        @endif
    </div>
    @if ($session->type !== \App\ApiClient\ProgramType::Event)
        <div class="card-body pb-0"><p class="form-hint mb-0" data-testid="instructorsHint">A session of a class is not published without one.</p></div>
    @endif
    @if ($instructorsRefused !== null)
        <div class="card-body pb-0" data-testid="instructorsRefused"><x-refusal :refusal="$instructorsRefused" /></div>
    @endif
    @if ($notAdded !== [])
        <div class="card-body pb-0" data-testid="instructorsNotAdded">Not added: {{ implode(', ', $notAdded) }}.</div>
    @endif
    @if ($instructors['names'] === [])
        <x-empty icon="user" testid="noInstructors">No instructors yet</x-empty>
    @else
        <x-table label="Instructors" :headings="$instructors['open'] ? ['Name', 'Remove'] : ['Name']" :actions="$instructors['open']">
            @foreach ($instructors['names'] as $instructor)
                <tr data-testid="instructor">
                    <td>
                        <x-person-link :person="$instructor" :href="$instructors['links'][$instructor->id] ?? false" />
                        @if (in_array($instructor->id, $session->instructorsNotCertified ?? [], true))
                            <div class="form-hint" data-testid="instructorNotCertified">Not certified to teach this program now.</div>
                        @endif
                    </td>
                    @if ($instructors['open'])
                        <td>
                            @php($removeRange = $runRanges === null ? null : \App\Support\Admin\Sessions\SessionDetailsDrawn::rangeChosen(request(), $runRanges, $faults, SessionInstructorCard::FORM.'Remove'.$loop->index, true))
                            @php($removeForm = SessionInstructorCard::removeFormId($loop->index))
                            <x-permitted-action operation="setSessionInstructors" label="Remove" testid="removeInstructor" small>
                                <x-confirm-action :id="'removeInstructor'.$loop->index" testid="removeInstructor" label="Remove" small :title="'Remove '.$instructor->name.' from the instructors?'" confirm="Remove"
                                                  :form="$removeForm" :confirmShownWhen="$runRanges !== null ? 'range:'.SessionRange::ThisSession->value : null" :confirmCurrent="$removeRange">
                                    @if ($runRanges !== null)
                                        <x-slot:actions>
                                            @foreach ($rangeCounts as $range => $rangeCount)
                                                <x-button variant="danger" :form="$removeForm" :name="SessionInput::RANGE" :value="$range" :testid="'removeRange-'.($range)" :shown-when="'range:'.$range" :current="$removeRange">Remove from {{ $sessions($rangeCount->sessions) }}</x-button>
                                            @endforeach
                                        </x-slot:actions>
                                        @include('admin.sessions.rangeChoice', ['form' => SessionInstructorCard::FORM.'Remove'.$loop->index, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => true, 'formAttribute' => $removeForm])
                                    @endif
                                </x-confirm-action>
                            </x-permitted-action>
                        </td>
                    @endif
                </tr>
            @endforeach
        </x-table>
    @endif
</section>
