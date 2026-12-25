{{--
    One agreement the person signed, to read (App\Http\Controllers\Portal\Agreements\ShowSignedAgreement),
    at the reading width: the way back to the profile, the version they signed, the day and time and the
    name they signed it with, a guardian's signature said as such, a signature that does not count said as
    such, and the whole text of that version, drawn as that version is drawn ($text, <x-feature::documents.version-body>). No form.
--}}
<x-layouts.portal :title="$title" width="reading">
    <x-page-header :title="$title" :back="$back" back-label="Profile" title-id="signedAgreementTitle" />
    <dl class="row mb-3" data-testid="signedAgreementFacts">
        <dt class="col-12 col-sm-4">Version</dt>
        <dd class="col-12 col-sm-8" data-testid="signedVersion">{{ $versionNumber }}</dd>
        <dt class="col-12 col-sm-4">Signed</dt>
        <dd class="col-12 col-sm-8" data-testid="signedWhen">{{ $signedOn }} at {{ $signedTime }}</dd>
        @if ($nameAsSigned !== null)
            <dt class="col-12 col-sm-4">{{ $byGuardian ? 'Signed for you by your guardian as' : 'Signed as' }}</dt>
            <dd class="col-12 col-sm-8" data-testid="signedName">{{ $nameAsSigned }}</dd>
        @endif
    </dl>
    @if ($voided)
        <p class="text-secondary" data-testid="agreementVoided">Not counted: signed before the email address was confirmed.</p>
    @endif
    <section class="card" aria-labelledby="signedAgreementTitle" data-testid="signedAgreementText">
        <div class="card-body">
            <x-feature::documents.version-body :body="$text" :files="$files" :address="$address" :level="1" />
        </div>
    </section>
</x-layouts.portal>
