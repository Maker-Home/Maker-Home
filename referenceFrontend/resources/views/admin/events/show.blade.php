{{--
    One event's page (App\Http\Controllers\Admin\Events\ShowEvent, ADM-1, W-39, W-54, EVT-8, EVT-15).
    Above its head stands the way back to the list (<x-stepping>, $steps): opened from the list of events,
    Back, Previous and Next through that list, with its place, or that it is no longer in the list; opened
    any other way, Back alone, to the list with nothing set. The page is led by its actions as $actions
    offers them for the event's state (App\Support\Admin\Events\EventActions), each drawn disabled where
    the person may not make its call (publishEvent, createEvent, cancelEvent, setEventMeetings): Publish and Cancel are "are you sure" boxes, Cancel
    with its reason, and the rest open their forms in a modal. An event with no meeting yet offers Give it
    a time under Meetings, which opens Edit, where its times are set. Below, the summary beside the event's
    text, meetings, who teaches it (admin/events/instructors.blade.php), for a class where $pay is given how
    they are paid (admin/instructorPay/card.blade.php, set in Edit, which $editEnabled enables for a person
    who may call changeEvent or may set the pay or the links, as the server answers them), place and what it asks, every word from what
    readEvent answered: $event. The summary's Documents lists a class's course's documents and then the
    event's own links (EVT-11, portal.documents.carried), each opening in a new tab with its host, with no
    press of their own: Edit sets the links. A move and a canceling are said
    with their reasons; an event of a run says, under its meetings, one line as a calendar does, its
    recurrence in words with its end ("Repeats weekly on Tuesday, 13 times"), and All events in this
    series, which leads to the list of events kept to the run (EVT-15); a request of an instructor's to move
    or cancel it that waits is a line that leads to the request's page. A refusal of publishing, which names
    what the event lacks, is drawn at the top in the server's words. $publishKey and $cancelKey are the
    boxes' idempotency keys. For an event of a run, Cancel first asks which events
    (admin/events/rangeChoice.blade.php): This event, This and following events or All events. The
    button carries the count the read answered ($event->ranges), "Cancel event" or "Cancel 4 events", and
    one line under the choice, where anyone is registered, how many will be told and refunded; each
    follows the choice. Under the rest, who is registered (admin/events/registrations.blade.php), then
    who is waiting (admin/events/waitlist.blade.php), then the seats being held (admin/events/holds.blade.php).
    For an event people register for here, what a registration lets its holder into stands after its place
    (admin/events/accessCard.blade.php), which Edit sets, and who came in on its passes after who is registered
    (admin/events/accessLog.blade.php, $accessLog). After where it is posted, the card of the check-in
    tablets (hardware/tablet/card.blade.php, $tablets, #checkInTablets), whose presses redraw it alone.

    Every press acts in place (public/assets/parts.js). The page's parts: its head, with its actions and
    the boxes of Publish and Cancel (#eventHead), and everything under it (#eventBody), which holds the
    summary (#eventSummaryCard), who teaches it (#eventInstructors), how they are paid (#instructorPay),
    who is registered (#registrantsList), who is waiting (#eventWaitlist) and the seats held
    (#eventHolds), with the Access card (#eventAccess) and the Access log (#eventAccessLog). Each press names its parts by a set of ShowEvent: Publish, Cancel and the save of
    Edit, opened from Edit or Give it a time, the whole page (WHOLE); a registration's
    Cancel the list, the summary's seats, the waiting list and the seats held (REGISTRATIONS); Release
    the seats held and the summary (HOLDS); the instructors' Add and Remove the instructors with their pay
    (INSTRUCTORS); the log's pager the log. Duplicate's save leads to the new event's page, so it is a page of its own. A refusal
    of publishing is drawn under the head, inside the body; a refusal of canceling is drawn in the box,
    which opens again over the page with it, or, where Cancel is no longer offered, under the head as
    Publish's is.

    The summary opens with the event's picture (EVT-42), at most 320 pixels wide, from the admin's own
    address, or "No picture."; Edit's form sets and removes it, so it has no control of its own, but for a
    canceled event, which offers no Edit: there Remove the picture is an "are you sure" box that redraws the
    whole page, and setting one is drawn disabled with the reason. $pictureNotSaved is the notice that
    stays, where the event was just created and its picture refused; $taxClassesNotSaved the one where a tax
    class of its lines was refused.

    After what it asks, where it is posted (admin/events/listings/card.blade.php, #eventListings), whose
    marks redraw it alone (ShowEvent::LISTINGS).
--}}
@use('App\ApiClient\EventPlaceType')
@use('App\ApiClient\EventRange')
@use('App\ApiClient\EventRegistration')
@use('App\ApiClient\EventState')
@use('App\Http\Controllers\Admin\Events\RemoveEventPicture')
@use('App\Http\Controllers\Admin\Events\ShowEvent')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Events\ChangeRequestWords')
@php
    $money = static fn ($price): string => $price === null ? 'None stated' : ($price->amount === 0 ? 'Free' : MoneyAmount::shown($price->amount, $price->currency));
    $publishRefusal = $faults->refusalFor(ShowEvent::PUBLISH_FORM);
    $cancelRefusal = $faults->refusalFor(ShowEvent::CANCEL_FORM);
    $lines = preg_split('/\r\n|\r|\n/', $event->description) ?: [];
    $here = route('admin.events.show', ['eventId' => $event->id]);
    $runRanges = $event->ranges !== null && $event->ranges->thisAndFollowing !== null ? $event->ranges : null;
    $firstOfRun = $event->firstOfRunId ?? $event->id;
    $ruleDay = $event->meetings === [] ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', $event->meetings[0]->day) ?: null);
@endphp
<x-layouts.admin :title="$event->title">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        <script src="/assets/copy.js?v={{ (int) filemtime(public_path('assets/copy.js')) }}" defer></script>
    </x-slot:scripts>
    <x-stepping :steps="$steps" class="mb-2" />
    <x-page-header :title="$event->title" id="eventHead" data-mh-part>
        {{ EventWords::type($event) }}
        <x-slot:actions>
            @if ($actions->publish)
                <x-permitted-action operation="publishEvent" label="Publish" testid="publishBox">
                    <x-confirm-action id="publishEvent" testid="publishBox" label="Publish" title="Publish this event?" tone="primary" confirm="Publish it" :action="route('admin.events.publish', ['eventId' => $event->id])" :keep="$here" :target="\App\Http\Controllers\Admin\Events\ShowEvent::WHOLE"
                                      :etag="RecordTags::forForm(request(), ShowEvent::PUBLISH_FORM, $event->etag)">
                        <x-slot:fields>
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $publishKey }}">
                        </x-slot:fields>
                        <p class="mb-2">It goes on the calendar for {{ strtolower(EventWords::audience($event->whoCanCome->audience)) }}.</p>
                        <p class="mb-0">A published event is never taken back: from then on it can only be canceled.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
            @if ($actions->edit)
                @if ($editEnabled)
                    <a class="btn btn-outline-secondary" href="{{ route('admin.events.edit', ['eventId' => $event->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Events\ShowEvent::WHOLE }}" data-testid="editEvent">Edit</a>
                @else
                    <button type="button" class="btn btn-outline-secondary" disabled title="{{ \App\Support\Kit\NoPermission::WORDS }}" data-testid="editEvent">Edit<span class="visually-hidden">, {{ \App\Support\Kit\NoPermission::WORDS }}</span></button>
                @endif
            @endif
            @if ($actions->startFrom)
                <x-permitted-action operation="createEvent" label="Duplicate" testid="duplicateEvent">
                    <a class="btn btn-outline-secondary" href="{{ route('admin.events.new', ['from' => $event->id]) }}" data-mh-modal data-mh-page data-testid="duplicateEvent">Duplicate</a>
                </x-permitted-action>
            @endif
            @if ($actions->cancel)
                <x-permitted-action operation="cancelEvent" label="Cancel the event" testid="cancelBox">
                    <x-confirm-action id="cancelEvent" testid="cancelBox" label="Cancel the event" title="Cancel this event?" :confirm="$runRanges !== null ? 'Cancel event' : 'Cancel it'" :action="route('admin.events.cancel', ['eventId' => $event->id])" :keep="$here" :opens="$cancelRefusal !== null" :target="\App\Http\Controllers\Admin\Events\ShowEvent::WHOLE"
                                      :etag="RecordTags::forForm(request(), ShowEvent::CANCEL_FORM, $event->etag)" :confirmShownWhen="$runRanges !== null ? 'range:'.EventRange::ThisEvent->value : null">
                        <x-slot:fields>
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $cancelKey }}">
                        </x-slot:fields>
                        @if ($runRanges !== null)
                            <x-slot:actions>
                                @foreach ([EventRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, EventRange::AllEvents->value => $runRanges->allEvents] as $range => $rangeCount)
                                    @if ($rangeCount !== null && $rangeCount->events > 0)
                                        <button type="submit" class="btn btn-danger" data-mh-shown-when="range:{{ $range }}" data-testid="cancelRange-{{ $range }}">Cancel {{ $rangeCount->events === 1 ? '1 event' : $rangeCount->events.' events' }}</button>
                                    @endif
                                @endforeach
                            </x-slot:actions>
                        @endif
                        @if ($cancelRefusal !== null)
                            <div data-testid="cancelRefused"><x-refusal :refusal="$cancelRefusal" /></div>
                        @endif
                        @if ($runRanges !== null)
                            @include('admin.events.rangeChoice', ['form' => ShowEvent::CANCEL_FORM, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to cancel'])
                            @foreach ([EventRange::ThisEvent->value => $runRanges->thisEvent, EventRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, EventRange::AllEvents->value => $runRanges->allEvents] as $range => $rangeCount)
                                @if ($rangeCount !== null && $rangeCount->events > 0 && $rangeCount->people > 0)
                                    <p data-mh-shown-when="range:{{ $range }}" data-testid="cancelPeople-{{ $range }}">{{ $rangeCount->people === 1 ? '1 registered person' : $rangeCount->people.' registered people' }} will be told and refunded.</p>
                                @endif
                            @endforeach
                        @else
                            <p>It frees its area. A published event stays on the calendar, marked canceled with your reason, until it is over. This cannot be undone.</p>
                        @endif
                        @include('admin.shared.field', ['form' => ShowEvent::CANCEL_FORM, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'hint' => 'People read it on the calendar.'])
                    </x-confirm-action>
                </x-permitted-action>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($pictureNotSaved !== null)
        <div class="alert alert-danger" role="alert" data-mh-notice data-testid="pictureNotSaved">{{ $pictureNotSaved }}</div>
    @endif
    @if ($taxClassesNotSaved !== null)
        <div class="alert alert-danger" role="alert" data-mh-notice data-testid="taxClassesNotSaved">{{ $taxClassesNotSaved }}</div>
    @endif
    <div id="eventBody" data-mh-part>
        @if ($publishRefusal !== null)
            <div data-testid="publishRefused"><x-refusal :refusal="$publishRefusal" /></div>
        @endif
        @if ($cancelRefusal !== null && ! $actions->cancel)
            <div data-testid="cancelRefused"><x-refusal :refusal="$cancelRefusal" /></div>
        @endif
        @if ($event->cancellation !== null)
            <div class="alert alert-danger" role="status" data-testid="canceled">
                <h2 class="alert-title h4">Canceled</h2>
                <p class="mb-1">{{ $event->cancellation->reason }}</p>
                <p class="mb-0 text-secondary">Canceled <x-moment :at="$event->cancellation->canceledAt" />.</p>
            </div>
        @endif
        @if ($event->move !== null)
            <div class="alert alert-warning" role="status" data-testid="moved">
                <h2 class="alert-title h4">Moved after it was published</h2>
                <p class="mb-1">{{ $event->move->reason }}</p>
                <p class="mb-0 text-secondary">Moved <x-moment :at="$event->move->movedAt" />.</p>
            </div>
        @endif
        @if ($event->pendingChangeRequest !== null && ChangeRequestWords::anInstructors($event->pendingChangeRequest->type) !== null)
            <div class="alert alert-info" role="status" data-testid="changeRequestPending">
                <a href="{{ route('admin.events.changeRequests.show', ['eventId' => $event->id, 'eventChangeRequestId' => $event->pendingChangeRequest->id]) }}">{{ ChangeRequestWords::anInstructors($event->pendingChangeRequest->type) }}</a>
            </div>
        @endif
        @if ($event->over && $event->cancellation === null)
            <div class="alert alert-info" role="status" data-testid="over">Its last meeting has ended.</div>
        @endif

        <x-split>
            <x-slot:side>
                <x-card title="Summary" id="eventSummary" part="eventSummaryCard" testid="summary">
                    <div class="mb-3" data-testid="eventPicture">
                        @if ($event->picture !== null)
                            <img class="mh-event-picture mh-event-picture--small" src="{{ route('admin.events.picture', ['eventId' => $event->id, 'eventPictureId' => $event->picture->id]) }}" width="{{ $event->picture->width }}" height="{{ $event->picture->height }}" alt="{{ $event->title }}" data-testid="eventPictureImage">
                        @else
                            <p class="text-secondary mb-0" data-testid="noPicture">{{ EventWords::NO_PICTURE }}</p>
                        @endif
                        @if ($event->state === EventState::Canceled)
                            <div class="d-flex flex-wrap gap-2 mt-2">
                                @if ($event->picture !== null)
                                    <x-permitted-action operation="removeEventPicture" :relationships="$relationships" label="Remove the picture" testid="removeEventPicture" small>
                                        <x-confirm-action id="removeEventPicture" testid="removeEventPicture" label="Remove the picture" title="Remove the picture?" confirm="Remove it" method="delete" small
                                                          :action="route('admin.events.removePicture', ['eventId' => $event->id])" :keep="$here" :target="\App\Http\Controllers\Admin\Events\ShowEvent::WHOLE"
                                                          :etag="RecordTags::forForm(request(), RemoveEventPicture::FORM, $event->etag)">
                                            <p>It is no longer shown on the event's page or the calendar.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                @endif
                                <x-permitted-action operation="setEventPicture" :when="false" label="Set a picture" testid="setEventPicture" small :words="EventWords::CANCELED_PICTURE" />
                            </div>
                            @if ($faults->refusalFor(RemoveEventPicture::FORM) !== null)
                                <div class="mt-2" data-testid="removeEventPictureRefused"><x-refusal :refusal="$faults->refusalFor(RemoveEventPicture::FORM)" /></div>
                            @endif
                        @endif
                    </div>
                    <dl class="mb-0">
                        <dt>Status</dt>
                        <dd><span class="badge {{ EventWords::stateBadge($event->state) }}" data-testid="state">{{ EventWords::state($event->state) }}</span></dd>
                        <dt>Who it is for</dt>
                        <dd data-testid="audience">{{ $event->private ? EventWords::PRIVATE : EventWords::audience($event->whoCanCome->audience) }}</dd>
                        @if ($event->course !== null)
                            <dt>Course</dt>
                            <dd data-testid="course"><a href="{{ route('admin.courses.show', ['courseId' => $event->course->id]) }}">{{ $event->course->name }}</a>: what it is, who can attend, its prices and its seats are set there.</dd>
                        @endif
                        <dt>Registration</dt>
                        <dd data-testid="registration">{{ EventWords::registration($event->registration) }}</dd>
                        <dt>Seats</dt>
                        <dd data-testid="seats">{{ EventWords::seats($event) }}</dd>
                        @if ($event->registration === EventRegistration::Here)
                            <dt>When a seat frees</dt>
                            <dd data-testid="waitlistMode">{{ EventWords::waitlistMode($event->waitlistMode) }}</dd>
                        @endif
                        @php
                            $shownLevels = \App\Http\Controllers\Admin\Courses\CourseWords::offered($event->pricingLevels ?? []);
                        @endphp
                        @if (count($shownLevels) <= 1)
                            <dt>A member's price</dt>
                            <dd data-testid="memberPrice">{{ $money(($shownLevels[0] ?? null)?->memberPrice) }}</dd>
                            <dt>A nonmember's price</dt>
                            <dd data-testid="nonmemberPrice">{{ $money(($shownLevels[0] ?? null)?->nonmemberPrice) }}</dd>
                            <dt>Materials fee</dt>
                            <dd data-testid="materialsFee">{{ ($shownLevels[0] ?? null)?->materialsFee === null ? 'None' : $money($shownLevels[0]->materialsFee) }}</dd>
                        @else
                            <dt>Pricing levels</dt>
                            <dd data-testid="pricingLevels">
                                @foreach ($shownLevels as $shownLevel)
                                    <div data-testid="pricingLevel"><strong>{{ $shownLevel->name }}</strong>: {{ \App\Http\Controllers\Admin\Courses\CourseWords::levelPrices($shownLevel) }}{{ $shownLevel->soldOut === true ? ' (sold out)' : '' }}</div>
                                @endforeach
                            </dd>
                        @endif
                        <dt>Categories</dt>
                        <dd data-testid="categories">{{ implode(', ', array_map(static fn ($category): string => $category->name, $event->categories ?? [])) ?: 'None' }}</dd>
                        <dt>Documents</dt>
                        <dd data-testid="eventDocuments">
                            @if (($event->documents ?? []) === [] && ($event->links ?? []) === [])
                                None
                            @else
                                @include('portal.documents.carried', ['documents' => $event->documents ?? [], 'links' => $event->links ?? [], 'layout' => 'lines', 'testid' => 'eventDocumentList'])
                            @endif
                        </dd>
                        <dt>Created</dt>
                        <dd><x-moment :at="$event->createdAt" /></dd>
                        <dt>Published</dt>
                        <dd class="mb-0">@if ($event->publishedAt !== null)<x-moment :at="$event->publishedAt" />@else Not published @endif</dd>
                    </dl>
                </x-card>
            </x-slot:side>

            <x-card title="Meetings" id="eventMeetingsTitle" testid="meetings" flush>
                @if ($event->meetings === [])
                    <x-empty icon="calendar-event" testid="noMeetings">
                        It has no meeting yet.
                        @if ($actions->meetings)
                            <x-slot:action>
                                <x-permitted-action operation="setEventMeetings" label="Give it a time" testid="giveTime">
                                    <a class="btn btn-outline-secondary" href="{{ route('admin.events.edit', ['eventId' => $event->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Events\ShowEvent::WHOLE }}" data-testid="giveTime">Give it a time</a>
                                </x-permitted-action>
                            </x-slot:action>
                        @endif
                    </x-empty>
                @else
                    <x-table label="Meetings" :headings="['Meeting', 'Starts', 'Ends']">
                        @foreach ($event->meetings as $meeting)
                            <tr>
                                <td>{{ $loop->iteration }}</td>
                                <td><x-moment :at="$meeting->startsAt" /></td>
                                <td><x-moment :at="$meeting->endsAt" /></td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                @if ($event->runEndsOn !== null || $event->recurrence !== null)
                    <div class="card-footer" data-testid="run">
                        @if ($event->recurrence !== null)
                            <span data-testid="runRule">Repeats {{ lcfirst(EventWords::recurrence($event->recurrence, $ruleDay)) }}</span> ·
                        @endif
                        <a href="{{ route('admin.events.index', ['firstOfRunId' => $firstOfRun]) }}" data-testid="runEvents">All events in this series</a>
                    </div>
                @endif
            </x-card>

            @include('admin.events.instructors')
            <div id="instructorPay" data-mh-part>
                @if ($pay !== null)
                    @include('admin.instructorPay.card')
                @endif
            </div>

            <x-card title="Location" id="eventPlaceTitle" testid="place" class="mt-3">
                <p class="mb-0" data-testid="placeWords">{{ EventWords::place($event->place) }}</p>
                @if ($event->place !== null && $event->place->type === EventPlaceType::Online && $event->onlineLink !== null)
                    <p class="mb-0 mt-2">The link, which only admins see here: <span class="text-break" data-testid="onlineLink">{{ $event->onlineLink }}</span></p>
                @endif
            </x-card>
            @if ($event->registration === EventRegistration::Here)
                @include('admin.events.accessCard')
            @endif

            <x-card title="What it is" id="eventTextTitle" testid="description" class="mt-3">
                @if (trim($event->description) === '')
                    <p class="text-secondary mb-0">No text yet.</p>
                @else
                    <p class="mb-0">@foreach ($lines as $line){{ $line }}@if (! $loop->last)<br>@endif @endforeach</p>
                @endif
            </x-card>

            <x-card title="Requirements" id="eventAsksTitle" testid="asks" class="mt-3">
                @if (($event->asks ?? []) !== [])
                    <ul class="mb-2">
                        @foreach ($event->asks ?? [] as $ask)
                            <li>{{ $ask->words }}</li>
                        @endforeach
                    </ul>
                @else
                    <p class="mb-2">Nothing is required of a person who attends.</p>
                @endif
                <p class="fw-medium mb-1">By age</p>
                <ul class="mb-0" data-testid="ageLines">
                    @foreach ($event->whoCanCome->ageLines as $line)
                        <li>{{ EventWords::ageLine($line) }}</li>
                    @endforeach
                </ul>
                @if ($event->note !== null)
                    <p class="fw-medium mb-1 mt-2">A note for this one</p>
                    <p class="mb-0" data-testid="note">{{ $event->note }}</p>
                @endif
            </x-card>

            @include('admin.events.listings.card')
            @include('hardware.tablet.card', ['tablets' => $tablets])

            @include('admin.events.registrations')
            @if ($accessLog !== null)
                @include('admin.events.accessLog')
            @endif
            @include('admin.events.waitlist')
            @include('admin.events.holds')
        </x-split>
    </div>
</x-layouts.admin>
