{{--
    The form that gives consent to texts (App\Http\Controllers\Portal\Notifications\ShowTextConsentForm):
    a form's own page (<x-modal-page>), which the Notifications page opens in a modal over itself. It shows
    the words the server gives for the consent, a line at a time ($wording), as plain text, and the number
    texts would go to ($phone), and one button that agrees to them; the number and the version of the words
    go with it as hidden fields. With no phone number on record it says to add one on the profile and
    draws no form. A refusal comes back here in the API's words.
--}}
@use('App\Http\Controllers\Portal\Notifications\GiveTextConsent')
@use('App\Http\Controllers\Portal\Notifications\ShowTextConsentForm')
<x-layouts.portal :title="ShowTextConsentForm::TITLE" width="reading">
    @if ($phone === null)
        <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="{{ ShowTextConsentForm::TITLE }}" data-mh-modal-title-id="textConsentTitle" aria-labelledby="textConsentTitle">
            <header class="mh-modal__header">
                <h1 class="mh-modal__title" id="textConsentTitle">{{ ShowTextConsentForm::TITLE }}</h1>
            </header>
            <p data-testid="textConsentNoPhone">Texts go to your own phone number, and there is none on your profile. Add one there, and confirm it, then come back here.</p>
            <footer class="mh-modal__actions">
                <a class="btn btn-link" href="{{ $back }}" data-mh-modal-close>Cancel</a>
                <a class="btn btn-primary" href="{{ route('portal.profile') }}">Go to your profile</a>
            </footer>
        </section>
    @else
        <x-modal-page :title="ShowTextConsentForm::TITLE" id="textConsent" testid="textConsentForm" save="I agree to texts" method="put"
                      :back="$back" :action="$action" :refusal="$faults->refusalFor(GiveTextConsent::FORM)">
            <div data-testid="textConsentWording">
                @foreach ($wording as $line)
                    <p>{{ $line }}</p>
                @endforeach
            </div>
            <p class="fw-bold mb-0" data-testid="textConsentPhone">Texts go to {{ $phone }}.</p>
            <input type="hidden" name="{{ GiveTextConsent::PHONE_FIELD }}" value="{{ $phone }}">
            <input type="hidden" name="{{ GiveTextConsent::VERSION_FIELD }}" value="{{ $consent->wordingVersion }}">
        </x-modal-page>
    @endif
</x-layouts.portal>
