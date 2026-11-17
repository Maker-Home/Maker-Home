{{--
    The panel of an event for members, for a caller outside its audience (public/events/members.blade.php),
    one <x-event-panel> as the event's own panel is, the modal drawing what follows in itself: the mark "For members", the title, when it is, that it
    was canceled with its reason where it was, and the server's one sentence that says who it is for, and
    nothing else of the event. Then the two sides of the registration panel (docs/design.md POR-18, D299):
    for a visitor, on the left the side that offers joining (public/events/joinSide.blade.php) and on the
    right the member's side with the frontend's own sign-in, which comes back to this event; for a person
    signed in who is not in the audience, the side that offers joining alone. $event is readEvent's short
    answer, $panel its words (App\Http\Controllers\Public\Events\EventPanel::forMembers()), $forWhom
    the server's sentence, $join the side that offers joining, $signedIn whether a person is signed in,
    $here this page's path, $home the caller's home, which the close leads back to.
--}}
<x-event-panel id="eventPanel" testid="eventPanel" :title="$event->title" :back="$home" :mark="$panel->mark" :tone="$panel->tone" :jump-to="$signedIn ? null : 'eventRegisterMember'" data-mh-modal-address data-mh-modal-stays>
    <x-slot:facts>
        @if ($panel->facts !== [])
            <x-facts testid="eventFacts">
                @foreach ($panel->facts as $fact)
                    <x-facts.fact :label="$fact['label']" :value="$fact['value']" :attention="$fact['attention']" />
                @endforeach
            </x-facts>
        @endif
        @if ($panel->meetingDays !== null)
            <p class="mh-modal__notice" data-testid="eventMeetings">{{ $panel->meetingDays }}</p>
        @endif
    </x-slot:facts>
    <x-slot:notice>{{ $event->cancellation !== null ? 'Canceled: '.$event->cancellation->reason.' ' : '' }}{{ $forWhom }}</x-slot:notice>
    <x-slot:sides>
        @if ($signedIn)
            <x-register id="eventRegister" label="Become a member" testid="eventRegister" :signed-in="true">
                <x-slot:member>
                    @include('public.events.joinSide')
                </x-slot:member>
            </x-register>
        @else
            <x-register id="eventRegister" label="Become a member or sign in" testid="eventRegister" :signed-in="false" :jump="false">
                <x-slot:nonmember>
                    @include('public.events.joinSide')
                </x-slot:nonmember>
                <x-slot:member>
                    <x-register.side id="eventMemberTitle" title="I am a member" level="2">
                        <x-register.sign-in id="eventSignIn" :return-to="$here" level="3" />
                    </x-register.side>
                </x-slot:member>
            </x-register>
        @endif
    </x-slot:sides>
</x-event-panel>
