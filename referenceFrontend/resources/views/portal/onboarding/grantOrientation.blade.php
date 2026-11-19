{{--
    Grant orientation, step 5 of onboarding (App\Http\Controllers\Portal\Onboarding\ShowGrantOrientation,
    MEM-22, CERT-15), the confirm that the person's page opens in the modal, made for a phone. It names
    $certifications, those required to enter that the person does not hold, in the list's order, and sends
    their ids; Note, a long field, is filled in with $note and open to change; under it, that a grant is not
    undone here. Grant sends it, behind "Confirm it is you", with $idempotencyKey; Cancel goes back. A
    refusal comes back here at the top, in the server's words, after what was granted before it, with the
    note as typed. With nothing left to grant it holds no form: it says so, with Close.
--}}
@use('App\Http\Controllers\Portal\Onboarding\GrantOrientation')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\OnboardingWords')
@php
    $refusal = $faults->pageRefusal();
    $typed = $refusal !== null ? old(GrantOrientation::NOTE) : null;
    $typed = is_string($typed) ? $typed : $note;
@endphp
<x-layouts.portal :title="$title" width="reading">
    @if ($certifications === [])
        <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="{{ $title }}" data-mh-modal-title-id="grantOrientationTitle" aria-labelledby="grantOrientationTitle" data-testid="grantOrientationNothing">
            <header class="mh-modal__header">
                <h1 class="mh-modal__title" id="grantOrientationTitle">{{ $title }}</h1>
                <p class="mh-modal__line">{{ \App\Http\Controllers\Portal\Onboarding\ShowGrantOrientation::NOTHING_LEFT }}</p>
            </header>
            <footer class="mh-modal__actions">
                <a class="btn btn-primary" href="{{ $back }}" data-mh-modal-close>Close</a>
            </footer>
        </section>
    @else
        <x-modal-page :title="$title" id="grantOrientation" testid="grantOrientationForm" save="Grant"
                      :back="$back" :action="$action" :refusal="$refusal">
            <x-slot:line>This grants {{ OnboardingWords::names(array_column($certifications, 'name')) }}.</x-slot:line>
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @foreach ($certifications as $certification)
                <input type="hidden" name="{{ GrantOrientation::CERTIFICATIONS }}[]" value="{{ $certification['id'] }}">
            @endforeach
            <div class="mb-3">
                <label class="form-label" for="grantOrientation-note">Note</label>
                <textarea class="form-control" id="grantOrientation-note" name="{{ GrantOrientation::NOTE }}" rows="3" aria-describedby="grantOrientation-note-hint" data-testid="grantOrientationNote">{{ $typed }}</textarea>
                <div class="form-hint" id="grantOrientation-note-hint">You can't undo this here. An admin can revoke it.</div>
            </div>
        </x-modal-page>
    @endif
</x-layouts.portal>
