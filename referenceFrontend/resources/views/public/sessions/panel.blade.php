{{--
    The session's own page under the layout (App\Http\Controllers\Public\Sessions\ShowSession), the same for a
    visitor and a person signed in, laid out as a program's page is (public/classes/programPage.blade.php,
    POR-8): the head (<x-page-header>) over one column (.mh-session-page__main), the picture, the facts and
    the text, and below them, the full width, the card that holds the options, then the documents.

    The head: "Calendar", the way back to the caller's home, whose calendar it is ($home); the session's title
    as the page's h1; and in its line the marks: the first ($panel->mark, in its colour), the further
    categories and who can come, in the plain colour but "Members" first for a session for members, in the
    teaching colour, as its program's page marks it, and for a person signed in whose registration is
    confirmed "You are registered" after them, the one place the page says it.

    The column: the session's picture where it has one the caller may see, drawn by <x-picture> through
    the pictures' one address for a person signed in and from the one anyone may fetch for a visitor, at
    the column's width and with no words of its own, since the title names the session; then the facts, a part
    of the page (ShowSession::ABOUT), always drawn, which the member's presses on the waiting list redraw with
    their side: when, where, how long, the prices, who can come, who teaches it, each instructor on a line
    with the photo they gave beside their name (public/sessions/instructorsFact.blade.php), the seats and the
    materials fee; under them, where the session books more than one area or one for a part of it, a line
    saying its areas and their times (EVT-25), the certifications a class requires before
    registering, "Requires:" and their names, and those completing it grants, "Grants:" and their names,
    what the session asks in the server's words,
    and what its waiting list is to the caller (how a seat that opens is given out, to a person waiting, or
    until when a seat open is for the waiting list alone, to anyone else). Then a move or a canceling as one
    sentence, and the description, drawn as a document's text is (<x-feature::documents.version-body>), at
    reading width, with the note for this one session under it where it has one (EVT-1).

    Below them, where there is one, the card of the options (.mh-session-page__actions): the registration
    panel, one card the column's width, which scrolls with the page, since a form to register may be taller
    than the screen. As $panel says (App\Http\Controllers\Public\Sessions\SessionPanel): for a visitor where
    people register here, the two sides (<x-feature::sessions.register>), the nonmember's, "Not a member?
    Register here", with the nonmember's price, its form and the steps that follow it
    (public/sessions/nonmemberSide.blade.php), and the member's with the member's price and the frontend's own
    sign-in, which comes back here, side by side where the card is wide and else the one above the other with
    the link that jumps to the member's, and under both the closing line from the session's terms; for a
    person signed in, the member's side alone, with what registering takes or their registration
    (public/sessions/memberSide.blade.php); for a session whose waiting list is open, the nonmember's side
    joins it with the email address and the member's side with a press, and a person on it reads their
    place or the seat offered on the member's side (public/sessions/waitlistButtons.blade.php); one line in
    place of the sides for a session nobody registers for. A session canceled or over has no card. To a
    caller outside the audience of a session for members ($panel->outside), the sides offer joining
    (POR-18, D299), the refusal the last press left at their top: for a visitor, "Become a member or sign in",
    the side that offers joining (public/sessions/joinSide.blade.php, $join) and the member's side with the
    member's price, "for members" under it, and the frontend's own sign-in, which comes back here; for a
    person signed in, "Become a member", the side that offers joining alone.

    Last, for a class, "Documents", each document its program carries that the server gives the caller, linked
    by its title, with "Sign it before the class", or "Sign it" once the server says it has started
    (`started`), beside each the server names as still the caller's to sign (`yours.toSign`), never beside
    one they have signed (portal.documents.carried), in a part of its own (ShowSession::DOCUMENTS) that signing
    from the page redraws.

    $session is readSession's answer, $panel its words, $signedIn whether a person is signed in, $personName
    their name as readPerson answers it, $side the member's side (null for a visitor, or where no sides
    are drawn), $nonmember the nonmember's side (null for a person signed in, or where no sides are
    drawn), $join the side that offers joining (null but for a caller outside the audience of a session for
    members), $faults what the last press left, $here this page's path, and $home the caller's home.
--}}
@use('App\Enums\CalendarTone')
@use('App\Http\Controllers\Public\Classes\PublicProgramCard')
@use('App\Http\Controllers\Public\Sessions\SessionPanel')
<div class="mh-session-page" id="eventPanel" data-testid="eventPanel">
    <x-page-header :title="$session->title" :back="$home" back-label="Calendar" title-id="eventPanelTitle" data-testid="eventHead">
        <span class="mh-session-page__marks" data-testid="eventMarks">
            <span class="{{ $panel->tone->classes() }}">{{ $panel->mark }}</span>
            @foreach ($panel->marks as $words)
                <span class="{{ CalendarTone::Plain->classes() }}">{{ $words }}</span>
            @endforeach
            @foreach ($panel->who as $words)
                <span class="{{ ($words === PublicProgramCard::MEMBERS ? CalendarTone::Teaching : CalendarTone::Plain)->classes() }}">{{ $words }}</span>
            @endforeach
            @if ($side !== null && $side->confirmed())
                <span class="{{ CalendarTone::Open->classes() }}" data-testid="eventYoursMark">You are registered</span>
            @endif
        </span>
    </x-page-header>
    <div class="mh-session-page__main">
        <x-picture class="mh-session-picture mh-session-page__picture" :picture="$session->picture" :public="! $signedIn" testid="eventPicture" />
        <div id="{{ \App\Http\Controllers\Public\Sessions\ShowSession::ABOUT }}" data-mh-part>
            @if ($panel->details !== [])
                <x-facts testid="eventFacts">
                    @foreach ($panel->details as $fact)
                        @if (isset($fact['instructors']))
                            @include('public.sessions.instructorsFact', ['label' => $fact['label'], 'instructors' => $fact['instructors']])
                        @else
                            <x-facts.fact :label="$fact['label']" :value="$fact['value']" :attention="$fact['attention']" />
                        @endif
                    @endforeach
                </x-facts>
            @endif
            @inject('areasTime', 'App\Services\Admin\OrganizationTime')
            @php($areasLine = \App\Http\Controllers\Public\Sessions\SessionPanel::areas($session, $areasTime->zone()))
            @if ($areasLine !== null)
                <p class="mh-session-page__line" data-testid="eventAreas">{{ $areasLine }}</p>
            @endif
            @if (($session->requiredCertifications ?? []) !== [])
                <p class="mh-session-page__line" data-testid="eventRequires">Requires: {{ implode(', ', array_map(static fn (\App\ApiClient\Reference $certification): string => $certification->name, $session->requiredCertifications)) }}.</p>
            @endif
            @if (($session->grantedCertifications ?? []) !== [])
                <p class="mh-session-page__line" data-testid="eventGrants">Grants: {{ implode(', ', array_map(static fn (\App\ApiClient\Reference $certification): string => $certification->name, $session->grantedCertifications)) }}.</p>
            @endif
            @if ($panel->asks !== null)
                <p class="mh-session-page__line" data-testid="eventAsks">{{ $panel->asks }}</p>
            @endif
            @if ($panel->waitlist !== null)
                <p class="mh-session-page__line" data-testid="eventWaitlist">{{ $panel->waitlist }}</p>
            @endif
        </div>
        @if ($panel->notice !== null)
            <p class="fw-medium mb-0" data-testid="eventPanelNotice">{{ $panel->notice }}</p>
        @endif
        @if (! $panel->text->isEmpty() || $session->note !== null)
            <div class="mh-session-page__text" data-testid="eventText">
                <x-feature::documents.version-body :body="$panel->text" />
                @if ($session->note !== null)
                    <p class="fw-medium" data-testid="eventNote">{{ $session->note }}</p>
                @endif
            </div>
        @endif
        @if ($panel->line !== null || $panel->sides)
            <div class="mh-session-page__actions" data-testid="eventActions">
                <div class="card" data-testid="eventSide">
                    @if ($panel->line !== null)
                        <p class="card-body mb-0" data-testid="eventWay">{{ $panel->line }}</p>
                    @elseif ($panel->outside)
                        @if ($faults->refusal !== null)
                            <div class="card-body pb-0" data-testid="eventMembersRefused"><x-refusal :refusal="$faults->refusal" /></div>
                        @endif
                        @if ($signedIn)
                            <x-feature::sessions.register id="eventRegister" label="Become a member" testid="eventRegister" :signed-in="true">
                                <x-slot:member>
                                    @include('public.sessions.joinSide')
                                </x-slot:member>
                            </x-feature::sessions.register>
                        @else
                            <x-feature::sessions.register id="eventRegister" label="Become a member or sign in" testid="eventRegister" :signed-in="false">
                                <x-slot:nonmember>
                                    @include('public.sessions.joinSide')
                                </x-slot:nonmember>
                                <x-slot:member>
                                    <x-feature::sessions.register.side id="eventMemberTitle" title="I am a member" :price="$panel->memberPrice" :price-note="SessionPanel::FOR_MEMBERS" level="2" :good="$panel->memberFree">
                                        <x-feature::sessions.register.sign-in id="eventSignIn" :return-to="$here" level="3" />
                                    </x-feature::sessions.register.side>
                                </x-slot:member>
                            </x-feature::sessions.register>
                        @endif
                    @elseif (! $signedIn)
                        <x-feature::sessions.register id="eventRegister" :label="'Register for '.$session->title" testid="eventRegister" :signed-in="false">
                            <x-slot:nonmember>
                                @include('public.sessions.nonmemberSide', ['side' => $nonmember])
                            </x-slot:nonmember>
                            <x-slot:member>
                                <x-feature::sessions.register.side id="eventMemberTitle" title="I am a member" line="Members pay the member price." :price="$panel->memberPrice" price-note="for members" level="2" :good="$panel->memberFree">
                                    <x-feature::sessions.register.sign-in id="eventSignIn" :return-to="$here" level="3" />
                                </x-feature::sessions.register.side>
                            </x-slot:member>
                        </x-feature::sessions.register>
                        @if ($nonmember->closing !== '')
                            <div class="card-footer text-secondary small" data-testid="eventPanelFoot">{{ $nonmember->closing }}</div>
                        @endif
                    @else
                        <x-feature::sessions.register id="eventRegister" :label="'Register for '.$session->title" testid="eventRegister" :signed-in="true">
                            <x-slot:member>
                                @include('public.sessions.memberSide')
                            </x-slot:member>
                        </x-feature::sessions.register>
                    @endif
                </div>
            </div>
        @endif
        @inject('sessionToSign', 'App\Services\Sessions\SessionDocumentsToSign')
        <div id="{{ \App\Http\Controllers\Public\Sessions\ShowSession::DOCUMENTS }}" data-mh-part>
            @include('portal.documents.carried', ['documents' => $session->documents ?? [], 'programLinks' => $session->programLinks ?? [], 'links' => $session->links ?? [], 'heading' => 'Documents', 'toSign' => $sessionToSign->yours($session), 'started' => $session->started === true, 'inPanel' => true, 'testid' => 'eventDocuments'])
        </div>
    </div>
</div>
