{{--
    The session's panel as a visitor sees it, opened by its own address (kit/sketch.blade.php): the top with
    its mark, title, text and four facts, the seats amber, and the jump to the member's side; the nonmember's
    side and the member's with the line between them; and the closing line. The nonmember's button sends
    nothing. The member's side is the frontend's own sign-in, and comes back here.
--}}
@php
    $day = app(\App\Support\Kit\ComponentSamples::class)->dayAfter(7);
@endphp
<x-feature::sessions.session-panel id="sketchPanel" testid="sketchPanel" title="Sample class" :back="$home" mark="Sample category" jump-to="sketchRegisterMember">
    <p>Three hours with your hands on each machine in the room. Bring closed shoes.</p>
    <x-slot:facts>
        <x-facts>
            <x-facts.fact label="When" :value="[$day, '10:00 am to 1:00 pm']" />
            <x-facts.fact label="Location" value="Room one" />
            <x-facts.fact label="Seats" value="3 of 8 left" attention />
            <x-facts.fact label="You leave with" value="A sample certification" />
        </x-facts>
    </x-slot:facts>
    <x-slot:sides>
        <x-feature::sessions.register id="sketchRegister" label="Register for the sample class" testid="sketchRegister" :signed-in="false" :jump="false">
            <x-slot:nonmember>
                <x-feature::sessions.register.side id="sketchGuestTitle" title="Not a member? Register here" line="No account is created." :price="$nonmemberPrice" level="2">
                    <div role="group" aria-labelledby="sketchGuestTitle">
                        <x-field field="name" id="sketchGuestName" label="Your name" width="long" autocomplete="name" />
                        <x-field field="email" id="sketchGuestEmail" label="Email address" type="email" width="long" autocomplete="email" />
                        <x-feature::sessions.register.to-sign :href="$here" :sentence="\App\Http\Controllers\Public\Sessions\MemberSide::toSignWords('Membership agreement', false)" :after="\App\Http\Controllers\Public\Sessions\MemberSide::SIGN_LATER_WORDS" />
                        <x-button variant="primary" class="w-100" type="button">Continue to payment</x-button>
                        <p class="mh-register__after">Your seat is held while you pay. Your confirmation comes by email.</p>
                    </div>
                </x-feature::sessions.register.side>
            </x-slot:nonmember>
            <x-slot:member>
                <x-feature::sessions.register.side id="sketchMemberTitle" title="I am a member" line="Sign in to register at the member price." price="Free" price-note="for members" level="2" good>
                    <x-feature::sessions.register.sign-in id="sketchSignIn" :return-to="$here" level="3" />
                </x-feature::sessions.register.side>
            </x-slot:member>
        </x-feature::sessions.register>
    </x-slot:sides>
    <x-slot:foot>Cancel up to two days before for a full refund. Not a member yet? <a href="{{ $here }}">See membership</a></x-slot:foot>
</x-feature::sessions.session-panel>
