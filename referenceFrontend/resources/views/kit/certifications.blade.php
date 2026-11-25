{{--
    A certification's card (App\Http\Controllers\Kit\ShowCertificationParts), in the member's layout, with
    sample words: one card in each state a person can stand in with a certification, current, current
    with no end, due for renewal, expired, lapsed, revoked and not held, as a member's list and an admin's
    page of a person will show them. $days holds each sample day as the API writes one, counted from
    today, $nextClass and $revokedAt are sample moments, $details is where each Details button leads (the
    kit's sample form, in the modal), and $components the component page in the member's layout.
--}}
<x-layouts.portal title="Certification parts" width="reading">
    <x-page-header title="Certification parts" :back="$components" back-label="Components">
        A certification's card, in each state a person can stand in with one.
    </x-page-header>

    <section class="mh-kit-part" aria-labelledby="certificationPartsTitle" data-testid="certificationParts">
        <h2 class="mh-kit-part__title" id="certificationPartsTitle">The certification card</h2>
        <p class="mh-kit-part__line">Each Details button opens the kit's sample form, as there is no class to open here.</p>
        <div class="mh-kit-samples">
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Current</h3>
                <x-certification name="Laser cutter" :state="\App\Enums\CertificationState::Current" :valid-until="$days['inAYear']" :grant-method="\App\Enums\CertificationGrantMethod::ClassCompleted" :granted-on="$days['grantedAgo']" course="Laser cutter refresher" testid="sampleCertificationCurrent" />
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Current, with no end</h3>
                <x-certification name="Orientation" :state="\App\Enums\CertificationState::Current" :grant-method="\App\Enums\CertificationGrantMethod::Import" :granted-on="$days['grantedLongAgo']" testid="sampleCertificationNoEnd" />
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Due for renewal, with a next class</h3>
                <x-certification name="Wood lathe" :state="\App\Enums\CertificationState::DueForRenewal" :valid-until="$days['soon']" :grant-method="\App\Enums\CertificationGrantMethod::ClassCompleted" :granted-on="$days['grantedLongAgo']" course="Wood lathe refresher" :next-class="$nextClass" :href="$details" testid="sampleCertificationDue" />
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Expired, granted by hand with a note, no class scheduled</h3>
                <x-certification name="Welding" :state="\App\Enums\CertificationState::Expired" :valid-until="$days['endedAgo']" :renewable-until="$days['renewBy']" :grant-method="\App\Enums\CertificationGrantMethod::Hand" :granted-on="$days['grantedLongAgo']" note="Signed off after a supervised weld test." course="Welding refresher" testid="sampleCertificationExpired" />
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Lapsed</h3>
                <x-certification name="Metal lathe" :state="\App\Enums\CertificationState::Lapsed" :valid-until="$days['lapsedAgo']" course="Metal lathe basics" :next-class="$nextClass" :href="$details" testid="sampleCertificationLapsed" />
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Revoked</h3>
                <x-certification name="CNC router" :state="\App\Enums\CertificationState::Revoked" :revoked-at="$revokedAt" reason="Ran the router without its dust collection." :grant-method="\App\Enums\CertificationGrantMethod::Hand" :granted-on="$days['grantedLongAgo']" testid="sampleCertificationRevoked" />
            </div>
            <div class="mh-kit-sample">
                <h3 class="mh-kit-sample__title">Not held</h3>
                <x-certification name="Vinyl cutter" :state="\App\Enums\CertificationState::NotHeld" course="Vinyl cutter basics" :next-class="$nextClass" :href="$details" testid="sampleCertificationNotHeld" />
            </div>
        </div>
    </section>
</x-layouts.portal>
