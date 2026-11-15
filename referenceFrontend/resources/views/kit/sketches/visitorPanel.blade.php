{{--
    The event's panel as a visitor sees it, opened by its own address (kit/sketch.blade.php): the top with
    its mark, title, text and four facts, the seats amber, and the jump to the member's side; the guest's
    side and the member's with the line between them; and the closing line. The guest's button sends
    nothing. The member's side is the frontend's own sign-in, and comes back here.
--}}
@php
    $day = $today->modify('+7 days');
@endphp
<x-event-panel id="sketchPanel" testid="sketchPanel" title="Sample class" :back="$home" mark="Sample category" jump-to="sketchRegisterMember">
    <p>Three hours with your hands on each machine in the room. Bring closed shoes.</p>
    <x-slot:facts>
        <x-facts>
            <x-facts.fact label="When" :value="[$day->format('D j F'), '10:00 am to 1:00 pm']" />
            <x-facts.fact label="Where" value="Room one" />
            <x-facts.fact label="Seats" value="3 of 8 left" attention />
            <x-facts.fact label="You leave with" value="A sample certification" />
        </x-facts>
    </x-slot:facts>
    <x-slot:sides>
        <x-register id="sketchRegister" label="Register for the sample class" testid="sketchRegister" :signed-in="false" :jump="false">
            <x-slot:guest>
                <x-register.side id="sketchGuestTitle" title="Register as a guest" line="No account is made." :price="$guestPrice" level="2">
                    <div role="group" aria-labelledby="sketchGuestTitle">
                        <div class="mb-3">
                            <label class="form-label" for="sketchGuestName">Your name</label>
                            <input type="text" class="form-control" id="sketchGuestName" name="name" autocomplete="name">
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="sketchGuestEmail">Email address</label>
                            <input type="email" class="form-control" id="sketchGuestEmail" name="email" autocomplete="email">
                        </div>
                        <label class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="waiver" value="1">
                            <span class="form-check-label">I have read and I sign the <a href="{{ $here }}">liability waiver</a>.</span>
                        </label>
                        <button type="button" class="btn btn-primary w-100">Continue to payment</button>
                        <p class="mh-register__after">Your seat is held while you pay. Your confirmation comes by email.</p>
                    </div>
                </x-register.side>
            </x-slot:guest>
            <x-slot:member>
                <x-register.side id="sketchMemberTitle" title="I am a member" line="Sign in to register at the member price." price="Free" price-note="for members" level="2" good>
                    <x-register.sign-in id="sketchSignIn" :return-to="$here" level="3" />
                </x-register.side>
            </x-slot:member>
        </x-register>
    </x-slot:sides>
    <x-slot:foot>Cancel up to two days before for a full refund. Not a member yet? <a href="{{ $here }}">See membership</a></x-slot:foot>
</x-event-panel>
