{{--
    Who teaches an event, on the admins' page of it (admin/events/show.blade.php, EVT-11), as $instructors
    says (App\Http\Controllers\Admin\Events\EventInstructorCard): each instructor by name, in the order the
    server answers them, a link to their page where the card gives one, with Remove behind a box that
    asks first; "No instructors yet" for none. Beside each instructor the event names among those not
    certified to teach its course now ($event->instructorsNotCertified, CERT-11), it says so; the class
    keeps them, and nothing is disabled for it. While fewer than eight are named, Add an instructor: for a
    class, a choice among its course's instructors not named on it yet and Add, or, where none is left to
    offer, a link to the course's page; for an event with no course, the page that finds a person, opened
    in a modal whose Add redraws the card. The controls are never drawn on a canceled event, and are drawn disabled, with the kit's
    sentence, for an admin who may not call setEventInstructors. A refusal of a change is drawn at the card in the
    server's words. Every form carries the event's version tag. Every form works with script off. The card is the part #eventInstructors, and Add
    and Remove redraw it with how the instructors are paid (ShowEvent::INSTRUCTORS).

    For an event of a run, Add and Remove's "are you sure" each first ask which events take the change
    (admin/events/rangeChoice.blade.php, EVT-15): This event, This and following events or All events. The
    button alone carries the count the read answered ($event->ranges): "Add" or "Save 4 events", "Remove"
    or "Remove from 4 events", following the choice by data-mh-shown-when, and a button of a range sends
    that range itself. This event is offered and chosen on an event that is over too, since a change of
    instructors acts on it. This event's list, with the person added or taken off, is then set on each
    event of the choice.
--}}
@use('App\ApiClient\EventRange')
@use('App\Http\Controllers\Admin\Events\AddEventInstructor')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Http\Controllers\Admin\Events\EventInstructorCard')
@use('App\Support\Admin\RecordTags')
@php
    $instructorsRefused = $faults->refusalFor(EventInstructorCard::FORM);
    $runRanges = $event->ranges !== null && $event->ranges->thisAndFollowing !== null ? $event->ranges : null;
    $rangeCounts = $runRanges === null ? [] : array_filter([EventRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, EventRange::AllEvents->value => $runRanges->allEvents], static fn ($count): bool => $count !== null && $count->events > 0);
    $events = static fn (int $count): string => $count === 1 ? '1 event' : $count.' events';
@endphp
<section id="eventInstructors" data-mh-part class="card mt-3" aria-labelledby="eventInstructorsTitle" data-testid="instructors">
    <div class="card-header">
        <h2 class="card-title" id="eventInstructorsTitle">Instructors</h2>
        @if ($instructors['room'] && $event->course === null)
            <div class="card-actions">
                <x-permitted-action operation="setEventInstructors" label="Add an instructor" testid="findInstructor" small>
                    <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.events.instructors.find', ['eventId' => $event->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Events\ShowEvent::INSTRUCTORS }}" data-testid="findInstructor">Add an instructor</a>
                </x-permitted-action>
            </div>
        @endif
    </div>
    @if ($instructorsRefused !== null)
        <div class="card-body pb-0" data-testid="instructorsRefused"><x-refusal :refusal="$instructorsRefused" /></div>
    @endif
    @if ($instructors['names'] === [])
        <x-empty icon="user" testid="noInstructors">No instructors yet</x-empty>
    @else
        <x-table label="Instructors" :headings="$instructors['open'] ? ['Name', 'Remove'] : ['Name']" :actions="$instructors['open']">
            @foreach ($instructors['names'] as $instructor)
                <tr data-testid="instructor">
                    <td>
                        @if (isset($instructors['links'][$instructor->id]))
                            <a href="{{ $instructors['links'][$instructor->id] }}">{{ $instructor->name }}</a>
                        @else
                            {{ $instructor->name }}
                        @endif
                        @if (in_array($instructor->id, $event->instructorsNotCertified ?? [], true))
                            <div class="form-hint" data-testid="instructorNotCertified">Not certified to teach this course now.</div>
                        @endif
                    </td>
                    @if ($instructors['open'])
                        <td>
                            <x-permitted-action operation="setEventInstructors" label="Remove" testid="removeInstructor" small>
                                <x-confirm-action :id="'removeInstructor'.$loop->index" testid="removeInstructor" label="Remove" small :title="'Remove '.$instructor->name.' from the instructors?'" confirm="Remove" method="delete"
                                                  :action="route('admin.events.instructors.remove', ['eventId' => $event->id, 'personId' => $instructor->id])" :target="\App\Http\Controllers\Admin\Events\ShowEvent::INSTRUCTORS"
                                                  :etag="RecordTags::forForm(request(), EventInstructorCard::FORM, $event->etag)" :confirmShownWhen="$runRanges !== null ? 'range:'.EventRange::ThisEvent->value : null">
                                    @if ($runRanges !== null)
                                        <x-slot:actions>
                                            @foreach ($rangeCounts as $range => $rangeCount)
                                                <button type="submit" class="btn btn-danger" name="{{ EventInput::RANGE }}" value="{{ $range }}" data-mh-shown-when="range:{{ $range }}" data-testid="removeRange-{{ $range }}">Remove from {{ $events($rangeCount->events) }}</button>
                                            @endforeach
                                        </x-slot:actions>
                                        @include('admin.events.rangeChoice', ['form' => EventInstructorCard::FORM.'Remove'.$loop->index, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => true])
                                    @endif
                                </x-confirm-action>
                            </x-permitted-action>
                        </td>
                    @endif
                </tr>
            @endforeach
        </x-table>
    @endif
    @if ($instructors['room'] && $event->course !== null)
        <div class="card-footer" data-testid="addInstructor">
            <x-permitted-action operation="setEventInstructors" label="Add an instructor" testid="addChosenInstructor">
                @if ($instructors['offered'] === [])
                    <a href="{{ route('admin.courses.show', ['courseId' => $event->course->id]) }}" data-testid="courseInstructors">Course instructors</a>
                @else
                    <form method="post" action="{{ route('admin.events.instructors.add', ['eventId' => $event->id]) }}" class="m-0" data-mh-target="{{ \App\Http\Controllers\Admin\Events\ShowEvent::INSTRUCTORS }}">
                        @csrf
                        <x-record-tag :etag="RecordTags::forForm(request(), EventInstructorCard::FORM, $event->etag)" />
                        @if ($runRanges !== null)
                            @include('admin.events.rangeChoice', ['form' => EventInstructorCard::FORM.'Add', 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => true])
                        @endif
                        <label class="form-label" for="addInstructorChoice">Add an instructor</label>
                        <div class="input-group">
                            <select class="form-select" id="addInstructorChoice" name="{{ AddEventInstructor::PERSON }}">
                                @foreach ($instructors['offered'] as $person)
                                    <option value="{{ $person->id }}">{{ $person->name }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="btn btn-outline-primary" data-testid="addChosenInstructor"@if ($runRanges !== null) data-mh-shown-when="range:{{ EventRange::ThisEvent->value }}"@endif>Add</button>
                            @foreach ($rangeCounts as $range => $rangeCount)
                                <button type="submit" class="btn btn-outline-primary" name="{{ EventInput::RANGE }}" value="{{ $range }}" data-mh-shown-when="range:{{ $range }}" data-testid="addRange-{{ $range }}">Save {{ $events($rangeCount->events) }}</button>
                            @endforeach
                        </div>
                    </form>
                @endif
            </x-permitted-action>
        </div>
    @endif
</section>
