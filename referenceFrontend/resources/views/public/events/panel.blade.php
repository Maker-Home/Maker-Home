{{--
    The event's panel (App\Http\Controllers\Public\Events\ShowEvent), one <x-event-panel>, which marks the
    modal's body itself and asks the modal to show this page's own address while it is open
    (data-mh-modal-address, public/assets/modal.js), and to draw in itself what follows a press of its
    forms, the signing of an agreement among them, so the page under the modal is not drawn again
    (data-mh-modal-stays). Its close link leads to the calendar.

    Across the top: the first mark and any further categories, the title, the event's picture where it has
    one the caller may see, from the address read by their session for a person signed in and from the
    one anyone may fetch for a visitor (App\Support\Events\ShownEventPicture), the full width of the column at most
    and with no words of its own, since the title above it names the event, the description as plain
    text, the note for this one event where it has one, under them for a class "Documents", each document
    its course carries that the server gives the caller, linked by its title, with "Sign it before the
    class", or "Sign it" once the server says it has started (`started`), beside each the server names as still the caller's to sign
    (`yours.toSign`), never beside one they have signed (portal.documents.carried), in a part of its own
    (ShowEvent::DOCUMENTS) that signing from the panel redraws, the facts (who teaches it, each instructor on a
    line with the photo they gave beside their name, public/events/instructorsFact.blade.php), under them, where a meeting names more than one area or one for a part of it, a line for each meeting saying its areas and their times (EVT-25), the certifications a class requires
    before registering, "Requires:" and their names, and those completing it grants, "Grants:" and their names, the line that names each meeting's day for an event of several, what the event asks
    in the server's words, what its waiting list is to the caller (how a seat that opens is given out, to a
    person waiting, or until when a seat open is for the waiting list alone, to anyone else), and a move or
    a canceling as one sentence. Under it, as $panel says
    (App\Http\Controllers\Public\Events\EventPanel): for a visitor where people register here, the
    nonmember's side, "Not a member? Register here", with the nonmember's price, its form and the steps
    that follow it (public/events/nonmemberSide.blade.php), and the member's side with the member's price
    and the frontend's own sign-in, which comes back here, and under both the closing line from the
    event's terms; for a person signed in, the member's side alone, with what
    registering takes or their registration (public/events/memberSide.blade.php), and, once it is
    confirmed, the mark "You are registered" after the others, as the kit's sample panel draws it, the one
    place the panel says it; for an event whose waiting list is open, the nonmember's side joins it with the
    email address and the member's side with a press, and a person on it reads their place or the seat
    offered on the member's side (public/events/waitlistButtons.blade.php); one line in place of the sides for an event nobody registers for; or nothing.

    $event is readEvent's answer, $panel its words, $signedIn whether a person is signed in, $personName
    their name as readPerson answers it, $side the member's side (null for a visitor, or where no sides
    are drawn), $nonmember the nonmember's side (null for a person signed in, or where no sides are
    drawn), $faults what the last press left, $here this page's path, and $home the caller's home, which the close leads back to.

    Where the nonmember's side draws the check a payment asks, the panel is shown in the dialog as ever:
    the page that opened it draws the check's widget there (public/assets/widgets.js).

    For a person signed in the mark "You are registered" stands in a part of its own (ShowEvent::MARK),
    always drawn and empty where they are not, which a modal opened from the calendar under the panel
    redraws when it closes. The facts are a part of the page (ShowEvent::ABOUT), always drawn, which the member's presses on the
    waiting list redraw with their side where the panel is a page of its own (public/assets/parts.js).
--}}
@php
    $twoSides = $panel->sides && ! $signedIn;
@endphp
<x-event-panel id="eventPanel" testid="eventPanel" :title="$event->title" :back="$home" :mark="$panel->mark" :tone="$panel->tone" :jump-to="$twoSides ? 'eventRegisterMember' : null" data-mh-modal-address data-mh-modal-stays>
    @if ($panel->marks !== [] || $side !== null)
        <x-slot:marks>
            @foreach ($panel->marks as $category)
                <span class="{{ \App\Enums\CalendarTone::Plain->classes() }}">{{ $category }}</span>
            @endforeach
            @if ($side !== null)
                <span id="{{ \App\Http\Controllers\Public\Events\ShowEvent::MARK }}" data-mh-part>
                    @if ($side->confirmed())
                        <span class="{{ \App\Enums\CalendarTone::Open->classes() }}" data-testid="eventYoursMark">You are registered</span>
                    @endif
                </span>
            @endif
        </x-slot:marks>
    @endif
    @php
        $eventPicture = \App\Support\Events\ShownEventPicture::of($event, $signedIn);
    @endphp
    @if ($eventPicture !== null)
        <img class="mh-event-picture mb-3" src="{{ $eventPicture->path }}" width="{{ $eventPicture->picture->width }}" height="{{ $eventPicture->picture->height }}" alt="" data-testid="eventPicture">
    @endif
    @foreach ($panel->text as $paragraph)
        <p>{{ $paragraph }}</p>
    @endforeach
    @if ($event->note !== null)
        <p class="fw-medium" data-testid="eventNote">{{ $event->note }}</p>
    @endif
    @inject('eventToSign', 'App\Services\Events\EventToSign')
    <div id="{{ \App\Http\Controllers\Public\Events\ShowEvent::DOCUMENTS }}" data-mh-part>
        @include('portal.documents.carried', ['documents' => $event->documents ?? [], 'links' => $event->links ?? [], 'heading' => 'Documents', 'toSign' => $eventToSign->yours($event), 'started' => $event->started === true, 'inPanel' => true, 'testid' => 'eventDocuments'])
    </div>
    <x-slot:facts>
        <div id="{{ \App\Http\Controllers\Public\Events\ShowEvent::ABOUT }}" data-mh-part>
            @if ($panel->facts !== [])
                <x-facts testid="eventFacts">
                    @foreach ($panel->facts as $fact)
                        @if (isset($fact['instructors']))
                            @include('public.events.instructorsFact', ['label' => $fact['label'], 'instructors' => $fact['instructors'], 'eventId' => $event->id])
                        @else
                            <x-facts.fact :label="$fact['label']" :value="$fact['value']" :attention="$fact['attention']" />
                        @endif
                    @endforeach
                </x-facts>
            @endif
            @if (\App\Support\Admin\Events\EventWords::areasByMeeting($event->meetings))
                @inject('meetingTime', 'App\Services\Admin\OrganizationTime')
                <ul class="list-unstyled mb-2" data-testid="eventMeetingAreas">
                    @foreach ($event->meetings as $meeting)
                        <li>{{ \App\Support\Admin\Events\EventWords::meetingAreas($meeting, $meetingTime->zone()) }}</li>
                    @endforeach
                </ul>
            @endif
            @if (($event->requiredCertifications ?? []) !== [])
                <p class="mh-modal__notice" data-testid="eventRequires">Requires: {{ implode(', ', array_map(static fn (\App\ApiClient\Reference $certification): string => $certification->name, $event->requiredCertifications)) }}.</p>
            @endif
            @if (($event->grantedCertifications ?? []) !== [])
                <p class="mh-modal__notice" data-testid="eventGrants">Grants: {{ implode(', ', array_map(static fn (\App\ApiClient\Reference $certification): string => $certification->name, $event->grantedCertifications)) }}.</p>
            @endif
            @if ($panel->meetingDays !== null)
                <p class="mh-modal__notice" data-testid="eventMeetings">{{ $panel->meetingDays }}</p>
            @endif
            @if ($panel->asks !== null)
                <p class="mh-modal__notice" data-testid="eventAsks">{{ $panel->asks }}</p>
            @endif
            @if ($panel->waitlist !== null)
                <p class="mh-modal__notice" data-testid="eventWaitlist">{{ $panel->waitlist }}</p>
            @endif
        </div>
    </x-slot:facts>
    @if ($panel->notice !== null)
        <x-slot:notice>{{ $panel->notice }}</x-slot:notice>
    @endif
    @if ($panel->line !== null)
        <x-slot:sides>
            <p data-testid="eventWay">{{ $panel->line }}</p>
        </x-slot:sides>
    @elseif ($twoSides)
        <x-slot:sides>
            <x-register id="eventRegister" :label="'Register for '.$event->title" testid="eventRegister" :signed-in="false" :jump="false">
                <x-slot:nonmember>
                    @include('public.events.nonmemberSide', ['side' => $nonmember])
                </x-slot:nonmember>
                <x-slot:member>
                    <x-register.side id="eventMemberTitle" title="I am a member" line="Members pay the member price." :price="$panel->memberPrice" price-note="for members" level="2" :good="$panel->memberFree">
                        <x-register.sign-in id="eventSignIn" :return-to="$here" level="3" />
                    </x-register.side>
                </x-slot:member>
            </x-register>
        </x-slot:sides>
        @if ($nonmember->closing !== '')
            <x-slot:foot>{{ $nonmember->closing }}</x-slot:foot>
        @endif
    @elseif ($panel->sides && $side !== null)
        <x-slot:sides>
            <x-register id="eventRegister" :label="'Register for '.$event->title" testid="eventRegister" :signed-in="true">
                <x-slot:member>
                    @include('public.events.memberSide')
                </x-slot:member>
            </x-register>
        </x-slot:sides>
    @endif
</x-event-panel>
