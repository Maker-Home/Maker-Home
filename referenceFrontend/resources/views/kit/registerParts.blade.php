{{--
    The registration panel on the component page (kit/parts.blade.php), with sample words, since no event
    exists yet: across the top what an event's page shows of it, then the two sides with the line between
    them (<x-register>). The member's side is real: it is the frontend's own sign-in, which comes back to
    this page, here, and draws a refusal above an empty form. Signed in, the panel shows the member's side
    alone. Under it, that side alone as a member sees it, drawn whatever the session holds. The guest's
    fields and the member's Register wait for the operations of events, so their buttons send nothing.
--}}
@php
    $panelReturn = request()->getPathInfo().'#registerSample';
@endphp
<section class="mh-kit-part" aria-labelledby="registerTitle" data-testid="registerPanel">
    <h2 class="mh-kit-part__title" id="registerTitle">Registering for a class</h2>
    <p class="mh-kit-part__line">A guest registers on the left; a member signs in on the right and comes back here.</p>
    <div class="card">
        <div class="card-body">
            <span class="badge bg-blue-lt mb-2">Class</span>
            <h3 class="h2 mb-1">Safety class</h3>
            <p class="text-secondary">Three hours on the table saw, the band saw and the planer, with your hands on each.</p>
            <div class="datagrid" data-testid="registerFacts">
                <div class="datagrid-item">
                    <div class="datagrid-title">When</div>
                    <div class="datagrid-content">Saturday, 10:00 am to 1:00 pm</div>
                </div>
                <div class="datagrid-item">
                    <div class="datagrid-title">Where</div>
                    <div class="datagrid-content">Room two</div>
                </div>
                <div class="datagrid-item">
                    <div class="datagrid-title">Seats</div>
                    <div class="datagrid-content">3 of 8 left</div>
                </div>
                <div class="datagrid-item">
                    <div class="datagrid-title">You leave with</div>
                    <div class="datagrid-content">A sample certification</div>
                </div>
            </div>
        </div>
        <div class="card-body p-0 border-top">
            <x-register id="registerSample" label="Register for the safety class" testid="registerSample">
                <x-slot:guest>
                    <x-register.side id="registerSampleGuestTitle" title="Register as a guest" line="No account is made." price="$40" level="4">
                        <div role="group" aria-labelledby="registerSampleGuestTitle">
                            <div class="mb-3">
                                <label class="form-label" for="registerSampleGuestName">Your name</label>
                                <input type="text" class="form-control" id="registerSampleGuestName" name="name" autocomplete="name">
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="registerSampleGuestEmail">Email address</label>
                                <input type="email" class="form-control" id="registerSampleGuestEmail" name="email" autocomplete="email">
                            </div>
                            <label class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" name="waiver" value="1">
                                <span class="form-check-label">I have read and I sign the liability waiver</span>
                            </label>
                            <button type="button" class="btn btn-primary w-100">Continue to payment</button>
                            <p class="text-secondary small mt-3 mb-0">Your seat is kept for you while you pay. Your confirmation and your pass for the day come by email.</p>
                        </div>
                    </x-register.side>
                </x-slot:guest>
                <x-slot:member>
                    @if (app(\App\Services\SignIn\SignedInSession::class)->isSignedIn())
                        @include('kit.registerMember', ['panel' => 'registerSampleSignedIn'])
                    @else
                        <x-register.side id="registerSampleMemberTitle" title="I am a member" line="Sign in to register at the member price." price="Free" price-note="for members" level="4">
                            <x-register.sign-in id="registerSampleSignIn" :return-to="$panelReturn" level="5" />
                        </x-register.side>
                    @endif
                </x-slot:member>
            </x-register>
        </div>
        <div class="card-footer text-secondary">Cancel up to two days before for a full refund.</div>
    </div>
    <div class="mh-kit-samples mt-4">
        <div class="mh-kit-sample">
            <h3 class="mh-kit-sample__title">Signed in: the member's side alone</h3>
            <div class="card">
                <x-register id="registerAlone" label="Register for the welding course" testid="registerAlone" :signed-in="true">
                    <x-slot:member>
                        @include('kit.registerMember', ['panel' => 'registerSampleMemberAlone'])
                    </x-slot:member>
                </x-register>
            </div>
        </div>
    </div>
</section>
