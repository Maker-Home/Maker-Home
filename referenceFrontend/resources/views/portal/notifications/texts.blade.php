{{--
    The form that confirms the phone number and gives consent to texts
    (App\Http\Controllers\Portal\Notifications\ShowTextConsentForm): a form's own page, which the
    Notifications page opens in a modal over itself, drawn at the step $step names
    (App\Http\Controllers\Portal\Notifications\TextConsentSteps).

    - With no phone number on record it says to add one on the profile and draws no form.
    - The first step names the number texts would go to ($phone) and says a code is texted to it, with
      Continue, which asks for one; the form carries its idempotency key ($key).
    - The second step names the number the code went to ($textedTo), with the field Code and Confirm, and
      under it "Send a new code". The code is never put back in its field.
    - The last step shows the words the server gives for the consent, a line at a time ($wording), as plain
      text, and the number, and one button that agrees to them; the number and the version of the words
      go with it as hidden fields.

    The first two steps draw the answers of their forms in a modal opened here (data-mh-modal-stays), so
    the next step follows in the same modal. A refusal comes back to its step in the API's own words.
    The consent's form carries $etag, the version tag of the consent it was drawn with (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Portal\Notifications\AnswerPhoneConfirmation')
@use('App\Http\Controllers\Portal\Notifications\BeginPhoneConfirmation')
@use('App\Http\Controllers\Portal\Notifications\GiveTextConsent')
@use('App\Http\Controllers\Portal\Notifications\ShowTextConsentForm')
@use('App\Http\Controllers\Portal\Notifications\TextConsentSteps')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.portal :title="ShowTextConsentForm::TITLE" width="reading">
    @if ($phone === null)
        <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="{{ ShowTextConsentForm::TITLE }}" data-mh-modal-title-id="textConsentTitle" aria-labelledby="textConsentTitle">
            <header class="mh-modal__header">
                <h1 class="mh-modal__title" id="textConsentTitle">{{ ShowTextConsentForm::TITLE }}</h1>
            </header>
            <p data-testid="textConsentNoPhone">Texts go to your own phone number, and there is none on your profile. Add one there, then come back here.</p>
            <footer class="mh-modal__actions">
                <a class="btn btn-link" href="{{ $back }}" data-mh-modal-close>Cancel</a>
                <a class="btn btn-primary" href="{{ route('portal.profile') }}">Go to your profile</a>
            </footer>
        </section>
    @elseif ($step === TextConsentSteps::START)
        @php
            $refusal = $faults->refusalFor(BeginPhoneConfirmation::FORM) ?? $faults->refusalFor(GiveTextConsent::FORM);
        @endphp
        <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ ShowTextConsentForm::TITLE }}" data-mh-modal-title-id="textConsentTitle" aria-labelledby="textConsentTitle" data-testid="textConsentStart">
            <header class="mh-modal__header">
                <h1 class="mh-modal__title" id="textConsentTitle">{{ ShowTextConsentForm::TITLE }}</h1>
            </header>
            @if ($refusal !== null)
                <div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1">
                    <x-refusal :refusal="$refusal" />
                </div>
            @endif
            <form class="mh-modal__form" method="post" action="{{ $begin }}" data-testid="beginPhoneConfirmationForm">
                @csrf
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
                <div class="mh-modal__fields">
                    <p class="fw-bold" data-testid="textConsentPhone">Texts go to {{ $phone }}.</p>
                    <p class="mb-0">We text a code to this number to confirm it is yours.</p>
                </div>
                <footer class="mh-modal__actions">
                    <a class="btn btn-link" href="{{ $back }}" data-mh-modal-close>Cancel</a>
                    <button type="submit" class="btn btn-primary">Continue</button>
                </footer>
            </form>
        </section>
    @elseif ($step === TextConsentSteps::CODE)
        @php
            $refusal = $faults->refusalFor(AnswerPhoneConfirmation::FORM) ?? $faults->refusalFor(BeginPhoneConfirmation::FORM);
        @endphp
        <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="Confirm your phone number" data-mh-modal-title-id="phoneCodeTitle" aria-labelledby="phoneCodeTitle" data-testid="textConsentCode">
            <header class="mh-modal__header">
                <h1 class="mh-modal__title" id="phoneCodeTitle">Confirm your phone number</h1>
                <p class="mh-modal__line" data-testid="phoneCodeSentTo">We texted a code to {{ $textedTo }}.</p>
            </header>
            @if ($refusal !== null)
                <div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1">
                    <x-refusal :refusal="$refusal" />
                </div>
            @elseif ($faults->done !== null)
                <div class="alert alert-success" role="status" data-testid="phoneCodeNotice">{{ $faults->done }}</div>
            @endif
            <form class="mh-modal__form" method="post" action="{{ $answer }}" data-testid="answerPhoneConfirmationForm">
                @csrf
                <div class="mh-modal__fields">
                    <label class="form-label" for="phoneCode">Code</label>
                    <input type="text" class="form-control" id="phoneCode" name="{{ AnswerPhoneConfirmation::CODE_FIELD }}" value=""
                           inputmode="numeric" autocomplete="one-time-code" required maxlength="64">
                </div>
                <footer class="mh-modal__actions">
                    <a class="btn btn-link" href="{{ $back }}" data-mh-modal-close>Cancel</a>
                    <button type="submit" class="btn btn-primary">Confirm</button>
                </footer>
            </form>
            <form method="post" action="{{ $begin }}" class="mt-3" data-testid="phoneCodeAgainForm">
                @csrf
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
                <input type="hidden" name="{{ BeginPhoneConfirmation::AGAIN_FIELD }}" value="1">
                <p class="mb-0">No text? <button type="submit" class="btn btn-link p-0 align-baseline">Send a new code</button></p>
            </form>
        </section>
    @else
        <x-modal-page :title="ShowTextConsentForm::TITLE" id="textConsent" testid="textConsentForm" save="I agree to texts" method="put"
                      :back="$back" :action="$action" :refusal="$faults->refusalFor(GiveTextConsent::FORM)" :etag="$etag">
            @if ($faults->done !== null)
                <div class="alert alert-success" role="status" data-testid="textConsentNotice">{{ $faults->done }}</div>
            @endif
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
