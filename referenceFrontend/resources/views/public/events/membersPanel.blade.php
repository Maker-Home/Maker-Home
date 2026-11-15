{{--
    The panel of an event for members, for a caller outside its audience (public/events/members.blade.php):
    the server's own sentence as its title, and nothing of the event. For a visitor the member's side
    follows, alone, with the frontend's own sign-in, which comes back to this event; a person signed in
    who is not in the audience is shown the sentence alone. $refusal is the server's refusal
    (App\Support\Api\ShownRefusal), $signedIn whether a person is signed in, $here this page's path.
--}}
<x-event-panel id="eventPanel" testid="eventPanel" :title="$refusal->message" :back="route('events')" data-code="{{ $refusal->code }}">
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
