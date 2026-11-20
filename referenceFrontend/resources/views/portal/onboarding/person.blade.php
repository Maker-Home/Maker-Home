{{--
    One person's onboarding (App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson, MEM-22, POR-12),
    made for a phone. The head, a part of its own: $picture, the orientation photo or the person's own
    (a data: address, null for none), $person's display name, $legalName beside it where the two differ,
    and the standing. Then the steps, a part of their own (<x-onboarding>): "{n} of {m} done" ($done of
    the rows drawn), and each row of $steps as its record says it, its button opening its form in the
    modal and naming the parts a save redraws: the steps, and the head too where the form can change the
    legal name or the photo. A step the person lacks the permission for keeps its button, disabled. The
    page loads public/assets/camera.js for the photo's form, which the modal draws over it.

    Step 1, while not done, has Show code to sign, a press with its key and the agreement it asks
    ($steps['agreements']['code']) that redraws the code's part and the steps, its refusal drawn in the row
    in the server's words, and More, with Email the link and Record paper signature. Where no age is on
    record ($steps['agreements']['age']), the step first asks "Is {name} 18 or older?" with 18 or older
    and Under 18, each a press that saves the answer and redraws the steps, drawn disabled without the
    permission, its refusal drawn in the row; until it is answered only Record paper signature is under
    More. The code's part
    (#onboardingCode), between the head and the steps, holds the code to sign (portal.teaching.signingPanel,
    given onboarding's target and words, $signing), empty with no code kept; public/assets/portal/walkIn.js
    draws its QR code. While a code is shown ($signing['live']), the steps read themselves again every few seconds with the
    code's part. Step 4, the access card, is drawn only where the organization's hardware reads cards
    ($steps['card']); its button opens Assign card in the modal and its save redraws the steps. Step 5,
    while not done, has Grant, which opens the confirm in the modal, drawn disabled
    until the ID is checked.

    Opened from a class ($fromClass), "Back to {class}" stands under the header, above the steps, a link
    to the class's page; it is no part, so a save that redraws the parts keeps it.
--}}
@use('App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson')
@use('App\Services\Portal\OnboardingSignatureRequests')
@use('App\Services\Portal\TeachingSignatureRequests')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.portal :title="'Onboarding '.$person->displayName">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
        <script src="/assets/portal/walkIn.js?v={{ (int) filemtime(public_path('assets/portal/walkIn.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$person->displayName" :back="$back" back-label="Onboarding" />
    @if ($fromClass !== null)
        <a class="btn mh-btn--soft w-100 mb-3" href="{{ $fromClass['href'] }}" data-testid="onboardingBackToClass"><x-icon name="arrow-left" /> {{ $fromClass['words'] }}</a>
    @endif
    @include('admin.shared.done')
    <div id="onboardingHead" class="d-flex flex-wrap align-items-center gap-3 mb-3" data-mh-part data-testid="onboardingHead">
        @if ($picture !== null)
            <img class="mh-orientation-photo" src="{{ $picture }}" alt="Photo of {{ $person->displayName }}" data-testid="onboardingPicture">
        @endif
        <div>
            <p class="h3 mb-1" data-testid="onboardingDisplayName">{{ $person->displayName }}</p>
            @if ($legalName !== null)
                <p class="text-secondary mb-1" data-testid="onboardingLegalName">Legal name: {{ $legalName }}</p>
            @endif
            @if ($person->standing !== null)
                @include('admin.people.standing', ['standing' => $person->standing])
            @else
                <span class="badge bg-secondary-lt" data-testid="standingBadge">No membership</span>
            @endif
        </div>
    </div>
    <div id="onboardingCode" data-mh-part data-testid="onboardingCode">
        @include('portal.teaching.signingPanel', ['signing' => $signing, 'target' => ShowOnboardingPerson::CODE_AND_STEPS, 'words' => $signing['words'], 'class' => 'mb-3'])
    </div>
    <div id="onboardingSteps" data-mh-part @if ($signing['live']) data-mh-read-again="{{ ShowOnboardingPerson::READ_AGAIN_SECONDS }}" data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::CODE }}"@endif>
        <x-onboarding id="onboardingStepsTitle" :done="$done" :of="count($steps)">
            @isset($steps['agreements'])
                @php
                    $code = $steps['agreements']['code'];
                    $age = $steps['agreements']['age'];
                    $codeRefusal = $faults->refusalFor(OnboardingSignatureRequests::CODE_FORM) ?? $faults->refusalFor(ShowOnboardingPerson::AGE_FORM);
                @endphp
                <x-onboarding.step id="stepAgreements" testid="stepAgreements" title="Agreements" :mark="$steps['agreements']['mark']" :line="$age === null ? $steps['agreements']['line'] : $age['question']"
                                   :refusal="$codeRefusal?->message" :more="$steps['agreements']['more']"
                                   :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS">
                    @if ($age !== null)
                        <div class="d-flex flex-wrap gap-2" data-testid="stepAgreementsAge">
                            @foreach (['adult' => '18 or older', 'under18' => 'Under 18'] as $value => $words)
                                <x-permitted-action :when="$age['permitted']" :label="$words" :testid="'stepAgreementsAge'.ucfirst($value)">
                                    <form method="post" action="{{ $age['action'] }}" data-testid="stepAgreementsAge{{ ucfirst($value) }}" data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS }}">
                                        @csrf
                                        @method('PUT')
                                        <input type="hidden" name="{{ \App\Http\Controllers\Portal\Onboarding\SaveStatedAge::FIELD }}" value="{{ $value }}">
                                        <button type="submit" class="btn btn-primary">{{ $words }}</button>
                                    </form>
                                </x-permitted-action>
                            @endforeach
                        </div>
                    @elseif ($code !== null)
                        <x-permitted-action :when="$steps['agreements']['permitted']" :label="$steps['agreements']['action']" testid="stepAgreementsAction">
                            <form method="post" action="{{ $code['action'] }}" data-testid="stepAgreementsAction" data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::CODE_AND_STEPS }}">
                                @csrf
                                <input type="hidden" name="{{ TeachingSignatureRequests::DELIVERY }}" value="code">
                                <input type="hidden" name="{{ OnboardingSignatureRequests::AGREEMENT }}" value="{{ $code['documentId'] }}">
                                @if ($code['key'] !== '')
                                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $code['key'] }}">
                                @endif
                                <button type="submit" class="btn btn-primary">{{ $steps['agreements']['action'] }}</button>
                            </form>
                        </x-permitted-action>
                    @endif
                </x-onboarding.step>
            @endisset
            @isset($steps['identity'])
                <x-onboarding.step id="stepIdentity" testid="stepIdentity" title="ID and legal name" :mark="$steps['identity']['mark']" :line="$steps['identity']['line']"
                                   :action="$steps['identity']['action']" :href="$steps['identity']['href']" :permitted="$steps['identity']['permitted']"
                                   :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::HEAD_AND_STEPS" />
            @endisset
            <x-onboarding.step id="stepPhoto" testid="stepPhoto" title="Orientation photo" :mark="$steps['photo']['mark']" :line="$steps['photo']['line']"
                               :action="$steps['photo']['action']" :href="$steps['photo']['href']" :permitted="$steps['photo']['permitted']"
                               :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::HEAD_AND_STEPS" />
            @isset($steps['card'])
                <x-onboarding.step id="stepCard" testid="stepCard" title="Access card" :mark="$steps['card']['mark']" :line="$steps['card']['line']"
                                   :action="$steps['card']['action']" :href="$steps['card']['href']" :permitted="$steps['card']['permitted']"
                                   :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS" />
            @endisset
            @isset($steps['orientation'])
                <x-onboarding.step id="stepOrientation" testid="stepOrientation" title="Orientation" :mark="$steps['orientation']['mark']" :line="$steps['orientation']['line']"
                                   :refusal="$steps['orientation']['refusal']" :action="$steps['orientation']['action']" :href="$steps['orientation']['href']"
                                   :permitted="$steps['orientation']['permitted']" :waits-on="$steps['orientation']['waitsOn']"
                                   :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS" />
            @endisset
        </x-onboarding>
    </div>
</x-layouts.portal>
