{{--
    The event's own page under the layout (App\Http\Controllers\Public\Events\ShowEvent), the same for a
    visitor and a person signed in: the head (<x-page-header>) over the kit's two columns (<x-split>).

    The head: "Calendar", the way back to the caller's home, whose calendar it is ($home); the event's title
    as the page's h1; and in its line the marks: the first ($panel->mark, in its colour), the further
    categories and who can come, in the plain colour, and for a person signed in whose registration is
    confirmed "You are registered" after them, the one place the page says it.

    The side, where there is one: the registration panel, one card, which scrolls with the page, since a
    form to register may be taller than the screen. As $panel says
    (App\Http\Controllers\Public\Events\EventPanel): for a visitor where people register here, the two sides
    (<x-feature::events.register>), the nonmember's, "Not a member? Register here", with the nonmember's price, its form and
    the steps that follow it (public/events/nonmemberSide.blade.php), and the member's with the member's
    price and the frontend's own sign-in, which comes back here, the one above the other with the link that
    jumps to the member's, and under both the closing line from the event's terms; for a person signed in,
    the member's side alone, with what registering takes or their registration
    (public/events/memberSide.blade.php); for an event whose waiting list is open, the nonmember's side
    joins it with the email address and the member's side with a press, and a person on it reads their
    place or the seat offered on the member's side (public/events/waitlistButtons.blade.php); one line in
    place of the sides for an event nobody registers for. An event canceled or over has no side.

    The main column: the event's picture where it has one the caller may see, drawn by <x-picture> through
    the pictures' one address for a person signed in and from the one anyone may fetch for a visitor, at
    the column's width and with no words of its own, since the title names the event; then the facts, a part
    of the page (ShowEvent::ABOUT), always drawn, which the member's presses on the waiting list redraw with
    their side: when, where, how long, the prices, who can come, who teaches it, each instructor on a line
    with the photo they gave beside their name (public/events/instructorsFact.blade.php), the seats and the
    materials fee; under them, where a meeting names more than one area or one for a part of it, a line for
    each meeting saying its areas and their times (EVT-25), the certifications a class requires before
    registering, "Requires:" and their names, and those completing it grants, "Grants:" and their names, the
    line that names each meeting's day for an event of several, what the event asks in the server's words,
    and what its waiting list is to the caller (how a seat that opens is given out, to a person waiting, or
    until when a seat open is for the waiting list alone, to anyone else). Then a move or a canceling as one
    sentence, the description, drawn as a document's text is (<x-feature::documents.version-body>), at reading width, the note for this one event where it has one,
    and for a class "Documents", each document its course carries that the server gives the caller, linked
    by its title, with "Sign it before the class", or "Sign it" once the server says it has started
    (`started`), beside each the server names as still the caller's to sign (`yours.toSign`), never beside
    one they have signed (portal.documents.carried), in a part of its own (ShowEvent::DOCUMENTS) that signing
    from the page redraws.

    $event is readEvent's answer, $panel its words, $signedIn whether a person is signed in, $personName
    their name as readPerson answers it, $side the member's side (null for a visitor, or where no sides
    are drawn), $nonmember the nonmember's side (null for a person signed in, or where no sides are
    drawn), $faults what the last press left, $here this page's path, and $home the caller's home.
--}}
@use('App\Enums\CalendarTone')
<div class="mh-event-page" id="eventPanel" data-testid="eventPanel">
    <x-page-header :title="$event->title" :back="$home" back-label="Calendar" title-id="eventPanelTitle" data-testid="eventHead">
        <span class="mh-event-page__marks" data-testid="eventMarks">
            <span class="{{ $panel->tone->classes() }}">{{ $panel->mark }}</span>
            @foreach ([...$panel->marks, ...$panel->who] as $words)
                <span class="{{ CalendarTone::Plain->classes() }}">{{ $words }}</span>
            @endforeach
            @if ($side !== null && $side->confirmed())
                <span class="{{ CalendarTone::Open->classes() }}" data-testid="eventYoursMark">You are registered</span>
            @endif
        </span>
    </x-page-header>
    <x-split :sticky="false">
        @if ($panel->line !== null || $panel->sides)
            <x-slot:side>
                <div class="card" data-testid="eventSide">
                    @if ($panel->line !== null)
                        <p class="card-body mb-0" data-testid="eventWay">{{ $panel->line }}</p>
                    @elseif (! $signedIn)
                        <x-feature::events.register id="eventRegister" :label="'Register for '.$event->title" testid="eventRegister" :signed-in="false">
                            <x-slot:nonmember>
                                @include('public.events.nonmemberSide', ['side' => $nonmember])
                            </x-slot:nonmember>
                            <x-slot:member>
                                <x-feature::events.register.side id="eventMemberTitle" title="I am a member" line="Members pay the member price." :price="$panel->memberPrice" price-note="for members" level="2" :good="$panel->memberFree">
                                    <x-feature::events.register.sign-in id="eventSignIn" :return-to="$here" level="3" />
                                </x-feature::events.register.side>
                            </x-slot:member>
                        </x-feature::events.register>
                        @if ($nonmember->closing !== '')
                            <div class="card-footer text-secondary small" data-testid="eventPanelFoot">{{ $nonmember->closing }}</div>
                        @endif
                    @else
                        <x-feature::events.register id="eventRegister" :label="'Register for '.$event->title" testid="eventRegister" :signed-in="true">
                            <x-slot:member>
                                @include('public.events.memberSide')
                            </x-slot:member>
                        </x-feature::events.register>
                    @endif
                </div>
            </x-slot:side>
        @endif
        <x-picture class="mh-event-picture mh-event-page__picture" :picture="$event->picture" :public="! $signedIn" testid="eventPicture" />
        <div id="{{ \App\Http\Controllers\Public\Events\ShowEvent::ABOUT }}" data-mh-part>
            @if ($panel->details !== [])
                <x-facts testid="eventFacts">
                    @foreach ($panel->details as $fact)
                        @if (isset($fact['instructors']))
                            @include('public.events.instructorsFact', ['label' => $fact['label'], 'instructors' => $fact['instructors']])
                        @else
                            <x-facts.fact :label="$fact['label']" :value="$fact['value']" :attention="$fact['attention']" />
                        @endif
                    @endforeach
                </x-facts>
            @endif
            @if (\App\Support\Admin\Events\EventWords::areasByMeeting($event->meetings))
                @inject('meetingTime', 'App\Services\Admin\OrganizationTime')
                <ul class="list-unstyled mh-event-page__line" data-testid="eventMeetingAreas">
                    @foreach ($event->meetings as $meeting)
                        <li>{{ \App\Support\Admin\Events\EventWords::meetingAreas($meeting, $meetingTime->zone()) }}</li>
                    @endforeach
                </ul>
            @endif
            @if (($event->requiredCertifications ?? []) !== [])
                <p class="mh-event-page__line" data-testid="eventRequires">Requires: {{ implode(', ', array_map(static fn (\App\ApiClient\Reference $certification): string => $certification->name, $event->requiredCertifications)) }}.</p>
            @endif
            @if (($event->grantedCertifications ?? []) !== [])
                <p class="mh-event-page__line" data-testid="eventGrants">Grants: {{ implode(', ', array_map(static fn (\App\ApiClient\Reference $certification): string => $certification->name, $event->grantedCertifications)) }}.</p>
            @endif
            @if ($panel->meetingDays !== null)
                <p class="mh-event-page__line" data-testid="eventMeetings">{{ $panel->meetingDays }}</p>
            @endif
            @if ($panel->asks !== null)
                <p class="mh-event-page__line" data-testid="eventAsks">{{ $panel->asks }}</p>
            @endif
            @if ($panel->waitlist !== null)
                <p class="mh-event-page__line" data-testid="eventWaitlist">{{ $panel->waitlist }}</p>
            @endif
        </div>
        @if ($panel->notice !== null)
            <p class="fw-medium mb-0" data-testid="eventPanelNotice">{{ $panel->notice }}</p>
        @endif
        @if (! $panel->text->isEmpty() || $event->note !== null)
            <div class="mh-event-page__text" data-testid="eventText">
                <x-feature::documents.version-body :body="$panel->text" />
                @if ($event->note !== null)
                    <p class="fw-medium" data-testid="eventNote">{{ $event->note }}</p>
                @endif
            </div>
        @endif
        @inject('eventToSign', 'App\Services\Events\EventToSign')
        <div id="{{ \App\Http\Controllers\Public\Events\ShowEvent::DOCUMENTS }}" data-mh-part>
            @include('portal.documents.carried', ['documents' => $event->documents ?? [], 'links' => $event->links ?? [], 'heading' => 'Documents', 'toSign' => $eventToSign->yours($event), 'started' => $event->started === true, 'inPanel' => true, 'testid' => 'eventDocuments'])
        </div>
    </x-split>
</div>
