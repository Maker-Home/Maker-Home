{{--
    The list of onboarding's steps (App\Http\Controllers\Kit\ShowOnboardingParts), in the member's layout,
    with sample words: one card, two of five steps done, whose rows show between them every state of a
    step; and a second with a step whose other acts are under More, one of them drawn disabled. $form is where each working button leads (the kit's sample form), and $components the component
    page in the member's layout.
--}}
<x-layouts.portal title="Onboarding parts" width="reading">
    <x-page-header title="Onboarding parts" :back="$components" back-label="Frontend components">
        The list of onboarding's steps, with a step in each state.
    </x-page-header>

    <section class="mh-kit-part" aria-labelledby="onboardingPartsTitle" data-testid="onboardingParts">
        <h2 class="mh-kit-part__title" id="onboardingPartsTitle">The steps of onboarding</h2>
        <p class="mh-kit-part__line">Each working button opens the kit's sample form, as there is no step's form to open here.</p>
        <x-feature::onboarding.onboarding id="sampleOnboarding" :done="2" :of="5" :level="3" testid="sampleOnboarding">
            <x-feature::onboarding.onboarding.step id="sampleStepAgreements" :mark="\App\Enums\OnboardingMark::Done" title="Agreements" line="Signed at 9:58, on their phone" testid="sampleStepAgreements" />
            <x-feature::onboarding.onboarding.step id="sampleStepIdentity" :mark="\App\Enums\OnboardingMark::ToDo" title="ID and legal name" line="Not checked yet." action="Check ID" :href="$form" testid="sampleStepIdentity" />
            <x-feature::onboarding.onboarding.step id="sampleStepPhoto" :mark="\App\Enums\OnboardingMark::Done" title="Private photo" line="Photo taken at 10:03 by Sample Staff" action="Replace" :href="$form" :permitted="false" testid="sampleStepPhoto" />
            <x-feature::onboarding.onboarding.step id="sampleStepCard" :mark="\App\Enums\OnboardingMark::ToDo" title="Access card" action="Assign card" :href="$form" refusal="This person is a child on a plan who has never signed in, so they get no card." testid="sampleStepCard" />
            <x-feature::onboarding.onboarding.step id="sampleStepOrientation" :mark="\App\Enums\OnboardingMark::ToDo" title="Orientation" action="Grant" :href="$form" waits-on="Check the ID first." testid="sampleStepOrientation" />
        </x-feature::onboarding.onboarding>
    </section>

    <section class="mh-kit-part" aria-labelledby="onboardingMoreTitle" data-testid="onboardingMoreParts">
        <h2 class="mh-kit-part__title" id="onboardingMoreTitle">A step with More</h2>
        <p class="mh-kit-part__line">The step's other acts are under the three dots, each a link to its form.</p>
        <x-feature::onboarding.onboarding id="sampleOnboardingMore" title="Onboarding, a step with More" :done="0" :of="1" :level="3" testid="sampleOnboardingMore">
            <x-feature::onboarding.onboarding.step id="sampleStepSigning" :mark="\App\Enums\OnboardingMark::ToDo" title="Agreements" line="Not signed: Membership agreement." action="Show code to sign" :href="$form" testid="sampleStepSigning"
                               :more="[['words' => 'Email the link', 'href' => $form, 'permitted' => true], ['words' => 'Record paper signature', 'href' => $form, 'permitted' => false]]" />
        </x-feature::onboarding.onboarding>
    </section>
</x-layouts.portal>
