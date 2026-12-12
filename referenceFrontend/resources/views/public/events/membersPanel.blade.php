{{--
    The page of an event for members, for a caller outside its audience (public/events/members.blade.php),
    laid out as the event's own page is (public/events/panel.blade.php): the head (<x-page-header>), with
    "Calendar", the way back to the caller's home ($home), the title, and in its line the mark "For members"
    and who can come beside it, over the kit's two columns (<x-split>). The main column: when it is, the line
    that names each meeting's day for an event of several, that it was canceled with its reason where it
    was, and the server's one sentence that says who it is for, and nothing else of the event. The side: the
    two sides of the registration panel (docs/design.md POR-18, D299), one card: for a visitor the side that
    offers joining (public/events/joinSide.blade.php) above the member's side with the frontend's own
    sign-in, which comes back to this event; for a person signed in who is not in the audience, the side
    that offers joining alone. $event is readEvent's short answer, $panel its words
    (App\Http\Controllers\Public\Events\EventPanel::forMembers()), $forWhom the server's sentence, $join the
    side that offers joining, $signedIn whether a person is signed in, $here this page's path, $home the
    caller's home.
--}}
@use('App\Enums\CalendarTone')
<div class="mh-event-page" id="eventPanel" data-testid="eventPanel">
    <x-page-header :title="$event->title" :back="$home" back-label="Calendar" title-id="eventPanelTitle" data-testid="eventHead">
        <span class="mh-event-page__marks" data-testid="eventMarks">
            <span class="{{ $panel->tone->classes() }}">{{ $panel->mark }}</span>
            @foreach ($panel->who as $words)
                <span class="{{ CalendarTone::Plain->classes() }}">{{ $words }}</span>
            @endforeach
        </span>
    </x-page-header>
    <x-split :sticky="false">
        <x-slot:side>
            <div class="card" data-testid="eventSide">
                @if ($signedIn)
                    <x-feature::events.register id="eventRegister" label="Become a member" testid="eventRegister" :signed-in="true">
                        <x-slot:member>
                            @include('public.events.joinSide')
                        </x-slot:member>
                    </x-feature::events.register>
                @else
                    <x-feature::events.register id="eventRegister" label="Become a member or sign in" testid="eventRegister" :signed-in="false">
                        <x-slot:nonmember>
                            @include('public.events.joinSide')
                        </x-slot:nonmember>
                        <x-slot:member>
                            <x-feature::events.register.side id="eventMemberTitle" title="I am a member" level="2">
                                <x-feature::events.register.sign-in id="eventSignIn" :return-to="$here" level="3" />
                            </x-feature::events.register.side>
                        </x-slot:member>
                    </x-feature::events.register>
                @endif
            </div>
        </x-slot:side>
        <div>
            @if ($panel->details !== [])
                <x-facts testid="eventFacts">
                    @foreach ($panel->details as $fact)
                        <x-facts.fact :label="$fact['label']" :value="$fact['value']" :attention="$fact['attention']" />
                    @endforeach
                </x-facts>
            @endif
            @if ($panel->meetingDays !== null)
                <p class="mh-event-page__line" data-testid="eventMeetings">{{ $panel->meetingDays }}</p>
            @endif
        </div>
        <p class="fw-medium mb-0" data-testid="eventPanelNotice">{{ $event->cancellation !== null ? 'Canceled: '.$event->cancellation->reason.' ' : '' }}{{ $forWhom }}</p>
    </x-split>
</div>
