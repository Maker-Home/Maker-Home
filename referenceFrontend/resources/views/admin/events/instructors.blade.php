{{--
    Who teaches an event, on the admins' page of it (admin/events/show.blade.php, EVT-11), as $instructors
    says (App\Http\Controllers\Admin\Events\EventInstructorCard): each instructor by name, in the order the
    server answers them, a link to their page where the card gives one, with Remove behind a box that
    asks first; "No instructors yet" for none. Beside each instructor the event names among those not
    certified to teach its course now ($event->instructorsNotCertified, CERT-11), it says so; the class
    keeps them, and nothing is disabled for it. While fewer than eight are named, Add instructor stands in
    the card's head and opens in a modal, for a class, the form that chooses among its course's instructors
    not named on it yet (admin/events/chooseInstructor.blade.php), and for an event with no course, the page
    that finds a person; the save of either redraws the card. The controls are never drawn on a canceled event, and are drawn disabled, with the kit's
    sentence, for an admin who may not call setEventInstructors. A refusal of a change is drawn at the card in the
    server's words. Where the new event's page picked people to teach it and their setting was refused once it
    was made, the card names them as not added, from what that page sent. Remove's form carries the event's version tag. Every form works with script off. The card is the part #eventInstructors, and Add
    and Remove redraw it and the page's head (ShowEvent::INSTRUCTORS), and with them the page's form where
    $instructorsRedrawForm says the form draws Instructor pay, whose shares the change adds or removes
    (ShowEvent::INSTRUCTORS_AND_PAY).

    For an event of a run, Remove's "are you sure" first asks which events take the change
    (admin/events/rangeChoice.blade.php, EVT-15): This event, This and following events or All events. The
    button alone carries the count the read answered ($event->ranges): "Remove"
    or "Remove from 4 events", following the choice (<x-fits>), and a button of a range sends
    that range itself. This event is offered and chosen on an event that is over too, since a change of
    instructors acts on it. This event's list, with the person added or taken off, is then set on each
    event of the choice.
--}}
@use('App\ApiClient\EventRange')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Http\Controllers\Admin\Events\EventInstructorCard')
@use('App\Support\Admin\RecordTags')
@php
    $instructorsRefused = $faults->refusalFor(EventInstructorCard::FORM);
    // The people picked on the new event's page whose setting was refused once it was made, by name.
    $picked = $faults->form === \App\Http\Controllers\Admin\Events\ChangeEvent::FORM ? old(\App\Support\Kit\Pills::NAMES.'.'.\App\Http\Controllers\Admin\Events\CreateEvent::INSTRUCTORS) : null;
    $notAdded = is_array($picked) ? array_values(array_filter($picked, is_string(...))) : [];
    $runRanges = $event->ranges !== null && $event->ranges->thisAndFollowing !== null ? $event->ranges : null;
    $rangeCounts = $runRanges === null ? [] : array_filter([EventRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, EventRange::AllEvents->value => $runRanges->allEvents], static fn ($count): bool => $count !== null && $count->events > 0);
    $events = static fn (int $count): string => $count === 1 ? '1 event' : $count.' events';
@endphp
<section id="eventInstructors" data-mh-part class="card mt-3" aria-labelledby="eventInstructorsTitle" data-testid="instructors">
    <div class="card-header">
        <h2 class="card-title" id="eventInstructorsTitle">Instructors</h2>
        @if ($instructors['room'])
            <div class="card-actions">
                @if ($instructorsRedrawForm)
                    <x-button small :href="$event->course === null ? route('admin.events.instructors.find', ['eventId' => $event->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())]) : route('admin.events.instructors.choose', ['eventId' => $event->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())])" modal :target="\App\Http\Controllers\Admin\Events\ShowEvent::INSTRUCTORS_AND_PAY" operation="setEventInstructors" testid="addInstructor">Add instructor</x-button>
                @else
                    <x-button small :href="$event->course === null ? route('admin.events.instructors.find', ['eventId' => $event->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())]) : route('admin.events.instructors.choose', ['eventId' => $event->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())])" modal :target="\App\Http\Controllers\Admin\Events\ShowEvent::INSTRUCTORS" operation="setEventInstructors" testid="addInstructor">Add instructor</x-button>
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
                        @if (in_array($instructor->id, $event->instructorsNotCertified ?? [], true))
                            <div class="form-hint" data-testid="instructorNotCertified">Not certified to teach this course now.</div>
                        @endif
                    </td>
                    @if ($instructors['open'])
                        <td>
                            @php($removeRange = $runRanges === null ? null : \App\Support\Admin\Events\EventDetailsDrawn::rangeChosen(request(), $runRanges, $faults, EventInstructorCard::FORM.'Remove'.$loop->index, true))
                            @if ($instructorsRedrawForm)
                            <x-permitted-action operation="setEventInstructors" label="Remove" testid="removeInstructor" small>
                                <x-confirm-action :id="'removeInstructor'.$loop->index" testid="removeInstructor" label="Remove" small :title="'Remove '.$instructor->name.' from the instructors?'" confirm="Remove" method="delete"
                                                  :action="route('admin.events.instructors.remove', ['eventId' => $event->id, 'personId' => $instructor->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())])" :target="\App\Http\Controllers\Admin\Events\ShowEvent::INSTRUCTORS_AND_PAY"
                                                  :etag="RecordTags::forForm(request(), EventInstructorCard::FORM, $event->etag)" :confirmShownWhen="$runRanges !== null ? 'range:'.EventRange::ThisEvent->value : null" :confirmCurrent="$removeRange">
                                    @if ($runRanges !== null)
                                        <x-slot:actions>
                                            @foreach ($rangeCounts as $range => $rangeCount)
                                                <x-button variant="danger" :name="EventInput::RANGE" :value="$range" :testid="'removeRange-'.($range)" :shown-when="'range:'.$range" :current="$removeRange">Remove from {{ $events($rangeCount->events) }}</x-button>
                                            @endforeach
                                        </x-slot:actions>
                                        @include('admin.events.rangeChoice', ['form' => EventInstructorCard::FORM.'Remove'.$loop->index, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => true])
                                    @endif
                                </x-confirm-action>
                            </x-permitted-action>
                            @else
                            <x-permitted-action operation="setEventInstructors" label="Remove" testid="removeInstructor" small>
                                <x-confirm-action :id="'removeInstructor'.$loop->index" testid="removeInstructor" label="Remove" small :title="'Remove '.$instructor->name.' from the instructors?'" confirm="Remove" method="delete"
                                                  :action="route('admin.events.instructors.remove', ['eventId' => $event->id, 'personId' => $instructor->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())])" :target="\App\Http\Controllers\Admin\Events\ShowEvent::INSTRUCTORS"
                                                  :etag="RecordTags::forForm(request(), EventInstructorCard::FORM, $event->etag)" :confirmShownWhen="$runRanges !== null ? 'range:'.EventRange::ThisEvent->value : null" :confirmCurrent="$removeRange">
                                    @if ($runRanges !== null)
                                        <x-slot:actions>
                                            @foreach ($rangeCounts as $range => $rangeCount)
                                                <x-button variant="danger" :name="EventInput::RANGE" :value="$range" :testid="'removeRange-'.($range)" :shown-when="'range:'.$range" :current="$removeRange">Remove from {{ $events($rangeCount->events) }}</x-button>
                                            @endforeach
                                        </x-slot:actions>
                                        @include('admin.events.rangeChoice', ['form' => EventInstructorCard::FORM.'Remove'.$loop->index, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => true])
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
