{{--
    The panel of an event for members, for a caller outside its audience (public/events/members.blade.php),
    one <x-event-panel> as the event's own panel is, the modal drawing what follows in itself: the mark "For members", the title, when it is, that it
    was canceled with its reason where it was, and the server's one sentence that says who it is for, and
    nothing else of the event. For a visitor the
    member's side follows, alone, with the frontend's own sign-in, which comes back to this event; a person
    signed in who is not in the audience is shown the sentence alone. No link to joining is drawn, since
    joining has no page yet. $event is readEvent's short answer, $panel its words
    (App\Http\Controllers\Public\Events\EventPanel::forMembers()), $forWhom the server's sentence,
    $signedIn whether a person is signed in, $here this page's path, $home the caller's home, which the close leads back to.
--}}
<x-event-panel id="eventPanel" testid="eventPanel" :title="$event->title" :back="$home" :mark="$panel->mark" :tone="$panel->tone" data-mh-modal-address data-mh-modal-stays>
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
    @unless ($signedIn)
        <x-slot:sides>
            <x-register id="eventRegister" label="Sign in" testid="eventRegister" :signed-in="false">
                <x-slot:member>
                    <x-register.side id="eventMemberTitle" title="I am a member" level="2">
                        <x-register.sign-in id="eventSignIn" :return-to="$here" level="3" />
                    </x-register.side>
                </x-slot:member>
            </x-register>
        </x-slot:sides>
    @endunless
</x-event-panel>
