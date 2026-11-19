{{--
    One person's onboarding (App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson, MEM-22, POR-12),
    made for a phone. The head, a part of its own: $picture, the orientation photo or the person's own
    (a data: address, null for none), $person's display name, $legalName beside it where the two differ,
    and the standing. Then the steps, a part of their own (<x-onboarding>): "{n} of {m} done" ($done of
    the rows drawn), and each row of $steps as its record says it, its button opening its form in the
    modal and naming the parts a save redraws: the steps, and the head too where the form can change the
    legal name or the photo. A step the person lacks the permission for keeps its button, disabled. The
    page loads public/assets/camera.js for the photo's form, which the modal draws over it.
--}}
@use('App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson')
<x-layouts.portal :title="'Onboarding '.$person->displayName">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$person->displayName" :back="$back" back-label="Onboarding" />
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
    <div id="onboardingSteps" data-mh-part>
        <x-onboarding id="onboardingStepsTitle" :done="$done" :of="count($steps)">
            @isset($steps['agreements'])
                <x-onboarding.step id="stepAgreements" testid="stepAgreements" title="Agreements" :mark="$steps['agreements']['mark']" :line="$steps['agreements']['line']"
                                   :action="$steps['agreements']['action']" :href="$steps['agreements']['href']" :permitted="$steps['agreements']['permitted']"
                                   :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::STEPS" />
            @endisset
            @isset($steps['identity'])
                <x-onboarding.step id="stepIdentity" testid="stepIdentity" title="ID and legal name" :mark="$steps['identity']['mark']" :line="$steps['identity']['line']"
                                   :action="$steps['identity']['action']" :href="$steps['identity']['href']" :permitted="$steps['identity']['permitted']"
                                   :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::HEAD_AND_STEPS" />
            @endisset
            <x-onboarding.step id="stepPhoto" testid="stepPhoto" title="Orientation photo" :mark="$steps['photo']['mark']" :line="$steps['photo']['line']"
                               :action="$steps['photo']['action']" :href="$steps['photo']['href']" :permitted="$steps['photo']['permitted']"
                               :target="\App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson::HEAD_AND_STEPS" />
            @isset($steps['orientation'])
                <x-onboarding.step id="stepOrientation" testid="stepOrientation" title="Orientation" :mark="$steps['orientation']['mark']" :line="$steps['orientation']['line']"
                                   :refusal="$steps['orientation']['refusal']" />
            @endisset
        </x-onboarding>
    </div>
</x-layouts.portal>
