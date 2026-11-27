{{--
    Grant, the last step of onboarding (App\Http\Controllers\Portal\Onboarding\ShowGrant, MEM-22, CERT-15),
    the confirm that the person's page opens in the modal, made for a phone. It names $certifications,
    those the course grants, or with no course those required to enter, that the person does not hold, in the list's order, and sends
    their ids; Note, a long field, is filled in with $note and open to change; under it, that a grant is not
    undone here. Grant sends it, behind "Confirm it is you", with $idempotencyKey; Cancel goes back. A
    refusal comes back here at the top, in the server's words, after what was granted before it, with the
    note as typed. With nothing left to grant it holds no form: it says so, with Close.
--}}
@use('App\Http\Controllers\Portal\Onboarding\Grant')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\OnboardingWords')
@php
    $refusal = $faults->pageRefusal();
    $typed = $refusal !== null ? old(Grant::NOTE) : null;
    $typed = is_string($typed) ? $typed : $note;
@endphp
<x-layouts.portal :title="$title" width="reading">
    @if ($certifications === [])
        <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="{{ $title }}" data-mh-modal-title-id="grantTitle" aria-labelledby="grantTitle" data-testid="grantNothing">
            <header class="mh-modal__header">
                <h1 class="mh-modal__title" id="grantTitle">{{ $title }}</h1>
                <p class="mh-modal__line">{{ \App\Http\Controllers\Portal\Onboarding\ShowGrant::NOTHING_LEFT }}</p>
            </header>
            <footer class="mh-modal__actions">
                <x-button variant="primary" :href="$back" data-mh-modal-close>Close</x-button>
            </footer>
        </section>
    @else
        <x-modal-page :title="$title" id="grant" testid="grantForm" save="Grant"
                      :back="$back" :action="$action" :refusal="$refusal">
            <x-slot:line>This grants {{ OnboardingWords::names(array_column($certifications, 'name')) }}.</x-slot:line>
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @foreach ($certifications as $certification)
                <input type="hidden" name="{{ Grant::CERTIFICATIONS }}[]" value="{{ $certification['id'] }}">
            @endforeach
            <x-field id="grant-note" :field="Grant::NOTE" label="Note" type="textarea" :value="$typed" testid="grantNote" hint="You can't undo this here. An admin can revoke it." />
        </x-modal-page>
    @endif
</x-layouts.portal>
