{{--
    The parts the approved sketches need, on the component page (kit/parts.blade.php), each in each of its
    states, with placeholder words: the headline block, the plain card with and without its row of small
    buttons, the soft button, the facts, the choices as rows, and the event's panel with two sides, with
    one, and with a sentence in place of the sides; and the badge's parts: the QR icon, the badge button
    and the badge tile, which a phone alone shows, under 62rem. Then the five pages that draw the sketches
    whole, and two buttons that open the panel's pages in the modal. No sample button sends anything.
--}}
@php
    $here = request()->url();
    $sketches = [
        'visitorHome' => 'The visitor\'s home',
        'visitorPanel' => 'The panel for a visitor',
        'memberPanel' => 'The panel for a member',
        'memberHome' => 'The member\'s home',
        'badge' => 'The badge page',
    ];
    $badgePage = route('kit.sketch', ['sketch' => 'badge']);
@endphp
<section class="mh-kit-part" aria-labelledby="sketchPartsTitle" data-testid="sketchParts">
    <h2 class="mh-kit-part__title" id="sketchPartsTitle">The parts of the approved sketches</h2>
    <p class="mh-kit-part__line">The headline block, plain cards, the soft button, an event's facts, choices as rows, the event's panel and the badge's parts. Each sketch is drawn whole on a page of its own.</p>

    <nav aria-label="The sketches drawn whole" data-testid="sketchPages">
        <ul class="nav nav-pills mb-3">
            @foreach ($sketches as $sketch => $label)
                <li class="nav-item"><a class="nav-link" href="{{ route('kit.sketch', ['sketch' => $sketch]) }}">{{ $label }}</a></li>
            @endforeach
        </ul>
    </nav>
    <div class="btn-list mb-4">
        <x-button variant="primary" :href="route('kit.sketch', ['sketch' => 'visitorPanel'])" modal testid="openVisitorPanel" data-mh-page>Open the panel for a visitor</x-button>
        <x-button variant="soft" :href="route('kit.sketch', ['sketch' => 'memberPanel'])" modal testid="openMemberPanel" data-mh-page>Open the panel for a member</x-button>
    </div>

    <x-hero eyebrow="Classes and events" title="A sample headline" id="sampleHeroTitle" level="3" testid="sampleHero">A sample line under it.</x-hero>

    <div class="mh-kit-samples mt-4">
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">A plain card with small buttons</h3>
            <x-card plain title="Members pay less for classes" id="samplePlainCard" level="4" testid="samplePlainCard">
                <p>Members take classes at the member price.</p>
                <x-slot:actions>
                    <x-button variant="soft" small :href="$here">A soft button</x-button>
                    <x-button small :href="$here">Sign in</x-button>
                </x-slot:actions>
            </x-card>
            <h3 class="mh-kit-sample__title">A plain card with a link to more and no buttons</h3>
            <x-card plain title="Yours" id="samplePlainBare" :href="$here" more="All of them" level="4" testid="samplePlainBare">
                <p>A sample class, on a sample day.</p>
            </x-card>
        </div>
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">Four facts, the seats amber</h3>
            <x-facts testid="sampleFacts">
                <x-facts.fact label="When" :value="['A sample day', '10:00 am to 1:00 pm']" />
                <x-facts.fact label="Location" value="Room one" />
                <x-facts.fact label="Seats" value="3 of 8 left" attention />
                <x-facts.fact label="You leave with" value="A sample certification" />
            </x-facts>
            <h3 class="mh-kit-sample__title">Choices as rows</h3>
            <x-choices name="sampleStacked" id="sampleStacked" label="Pay with" stacked :choices="['saved' => 'Card ending 4242', 'another' => 'Another card']" value="saved" />
        </div>
    </div>

    <h3 class="mh-kit-sample__title mt-4">The panel with two sides</h3>
    <x-event-panel id="samplePanelTwo" testid="samplePanelTwo" title="Sample class" :back="$here" mark="Sample category" jump-to="samplePanelRegisterMember" level="4">
        <p>A sample description of the class.</p>
        <x-slot:facts>
            <x-facts testid="samplePanelTwoFacts">
                <x-facts.fact label="When" :value="['A sample day', '10:00 am to 1:00 pm']" />
                <x-facts.fact label="Location" value="Room one" />
                <x-facts.fact label="Seats" value="3 of 8 left" attention />
                <x-facts.fact label="You leave with" value="A sample certification" />
            </x-facts>
        </x-slot:facts>
        <x-slot:sides>
            <x-register id="samplePanelRegister" label="Register for the sample class" testid="samplePanelRegister" :signed-in="false" :jump="false">
                <x-slot:nonmember>
                    <x-register.side id="samplePanelGuestTitle" title="Not a member? Register for the sample class" line="No account is created." price="$40.00" level="5">
                        <p class="mb-0">You cannot register on this site yet.</p>
                    </x-register.side>
                </x-slot:nonmember>
                <x-slot:member>
                    <x-register.side id="samplePanelMemberTitle" title="I am a member of the space" line="Members pay the member price." price="Free" price-note="for members" level="5" good>
                        <x-button variant="soft" :href="route('signIn.start')" class="w-100">Sign in</x-button>
                    </x-register.side>
                </x-slot:member>
            </x-register>
        </x-slot:sides>
        <x-slot:foot>A sample closing line.</x-slot:foot>
    </x-event-panel>

    <div class="mh-kit-samples mt-4">
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">The panel with one side and no closing line</h3>
            <x-event-panel id="samplePanelOne" testid="samplePanelOne" title="Another sample class" :back="$here" mark="Class · 4 Wednesdays" level="4">
                <x-slot:marks><x-status tone="success">You are registered</x-status></x-slot:marks>
                <x-slot:facts>
                    <x-facts testid="samplePanelOneFacts">
                        <x-facts.fact label="When" value="A sample day" />
                        <x-facts.fact label="Location" value="Room two" />
                    </x-facts>
                </x-slot:facts>
                <x-slot:sides>
                    <x-register id="samplePanelOneRegister" label="Register for another sample class" testid="samplePanelOneRegister" :signed-in="true">
                        <x-slot:member>
                            <x-register.side id="samplePanelOneSideTitle" title="Register at the member price" line="As Sample Person" price="$160.00" price-note="member price" level="5">
                                <p class="mb-0">You cannot register on this site yet.</p>
                            </x-register.side>
                        </x-slot:member>
                    </x-register>
                </x-slot:sides>
            </x-event-panel>
        </div>
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">The panel with a sentence in place of the sides</h3>
            <x-event-panel id="samplePanelNone" testid="samplePanelNone" title="Sample open evening" :back="$here" mark="Drop-in" :tone="\App\Enums\CalendarTone::Open" level="4">
                A sample description, given as plain words.
                <x-slot:notice>This event was moved to a sample day.</x-slot:notice>
                <x-slot:sides><p>No sign-up needed. Just come.</p></x-slot:sides>
            </x-event-panel>
        </div>
    </div>

    <div class="mh-kit-samples mt-4" data-testid="sampleBadgeParts">
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">The QR icon</h3>
            <x-icon name="qrcode" />
            <h3 class="mh-kit-sample__title">The badge button, in a header on a phone alone</h3>
            <x-badge-button :href="$badgePage" testid="sampleBadgeButton" />
            <p class="mh-kit-part__line mh-wide-only">Shown under 62rem alone.</p>
        </div>
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">The badge tile, first on the member's home on a phone alone</h3>
            <x-badge-tile :href="$badgePage" testid="sampleBadgeTile" />
            <p class="mh-kit-part__line mh-wide-only">Shown under 62rem alone.</p>
        </div>
    </div>
</section>
