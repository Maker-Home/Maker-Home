{{--
    Who teaches a session, on the admins' page of it (admin/sessions/show.blade.php, EVT-11), as $instructors
    says (App\Http\Controllers\Admin\Sessions\SessionInstructorCard): each instructor by name, in the order the
    server answers them, a link to their page where the card gives one, with Remove behind a box that
    asks first; "No instructors yet" for none. Beside each instructor the session names among those not
    certified to teach its program now ($session->instructorsNotCertified, CERT-11), it says so; the class
    keeps them, and nothing is disabled for it. While fewer than eight are named, Add instructor stands in
    the card's head and opens in a modal, for a class, the form that chooses among its program's instructors
    not named on it yet (admin/sessions/chooseInstructor.blade.php), and for a session of an Event program, whose
    hosts are anyone on the roll, the page that finds a person; the save of either redraws the card. The controls are never drawn on a canceled session, and are drawn disabled, with the kit's
    sentence, for an admin who may not call setSessionInstructors. A refusal of a change is drawn at the card in the
    server's words. Where the new session's page picked people to teach it and their setting was refused once it
    was made, the card names them as not added, from what that page sent. Remove's form carries the session's version tag. Every form works with script off. The card is the part #eventInstructors, and Add
    and Remove redraw it and the page's head (ShowSession::INSTRUCTORS), and with them the page's form where
    $instructorsRedrawForm says the form draws Instructor pay, whose shares the change adds or removes
    (ShowSession::INSTRUCTORS_AND_PAY).

    For a session of a run, Remove's "are you sure" first asks which sessions take the change
    (admin/sessions/rangeChoice.blade.php, EVT-15): This session, This and following sessions or All sessions. The
    button alone carries the count the read answered ($session->ranges): "Remove"
    or "Remove from 4 sessions", following the choice (<x-fits>), and a button of a range sends
    that range itself. This session is offered and chosen on a session that is over too, since a change of
    instructors acts on it. This session's list, with the person added or taken off, is then set on each
    session of the choice.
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
<section id="eventInstructors" data-mh-part class="card mt-3" aria-labelledby="eventInstructorsTitle" data-testid="instructors">
    <div class="card-header">
        <h2 class="card-title" id="eventInstructorsTitle">Instructors</h2>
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
                            @if ($instructorsRedrawForm)
                            <x-permitted-action operation="setSessionInstructors" label="Remove" testid="removeInstructor" small>
                                <x-confirm-action :id="'removeInstructor'.$loop->index" testid="removeInstructor" label="Remove" small :title="'Remove '.$instructor->name.' from the instructors?'" confirm="Remove" method="delete"
                                                  :action="route('admin.sessions.instructors.remove', ['sessionId' => $session->id, 'personId' => $instructor->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])" :target="\App\Http\Controllers\Admin\Sessions\ShowSession::INSTRUCTORS_AND_PAY"
                                                  :etag="RecordTags::forForm(request(), SessionInstructorCard::FORM, $session->etag)" :confirmShownWhen="$runRanges !== null ? 'range:'.SessionRange::ThisSession->value : null" :confirmCurrent="$removeRange">
                                    @if ($runRanges !== null)
                                        <x-slot:actions>
                                            @foreach ($rangeCounts as $range => $rangeCount)
                                                <x-button variant="danger" :name="SessionInput::RANGE" :value="$range" :testid="'removeRange-'.($range)" :shown-when="'range:'.$range" :current="$removeRange">Remove from {{ $sessions($rangeCount->sessions) }}</x-button>
                                            @endforeach
                                        </x-slot:actions>
                                        @include('admin.sessions.rangeChoice', ['form' => SessionInstructorCard::FORM.'Remove'.$loop->index, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => true])
                                    @endif
                                </x-confirm-action>
                            </x-permitted-action>
                            @else
                            <x-permitted-action operation="setSessionInstructors" label="Remove" testid="removeInstructor" small>
                                <x-confirm-action :id="'removeInstructor'.$loop->index" testid="removeInstructor" label="Remove" small :title="'Remove '.$instructor->name.' from the instructors?'" confirm="Remove" method="delete"
                                                  :action="route('admin.sessions.instructors.remove', ['sessionId' => $session->id, 'personId' => $instructor->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])" :target="\App\Http\Controllers\Admin\Sessions\ShowSession::INSTRUCTORS"
                                                  :etag="RecordTags::forForm(request(), SessionInstructorCard::FORM, $session->etag)" :confirmShownWhen="$runRanges !== null ? 'range:'.SessionRange::ThisSession->value : null" :confirmCurrent="$removeRange">
                                    @if ($runRanges !== null)
                                        <x-slot:actions>
                                            @foreach ($rangeCounts as $range => $rangeCount)
                                                <x-button variant="danger" :name="SessionInput::RANGE" :value="$range" :testid="'removeRange-'.($range)" :shown-when="'range:'.$range" :current="$removeRange">Remove from {{ $sessions($rangeCount->sessions) }}</x-button>
                                            @endforeach
                                        </x-slot:actions>
                                        @include('admin.sessions.rangeChoice', ['form' => SessionInstructorCard::FORM.'Remove'.$loop->index, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => true])
                                    @endif
                                </x-confirm-action>
                            </x-permitted-action>
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </x-table>
    @endif
</section>
