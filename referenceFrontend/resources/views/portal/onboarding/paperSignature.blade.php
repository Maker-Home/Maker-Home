{{--
    Record paper signature, step 1 of onboarding (App\Http\Controllers\Portal\Onboarding\ShowRecordPaperSignature,
    MEM-22, AGR-7), a form's own page (<x-modal-page>) that the person's page opens in the modal, made
    for a phone. Agreement is a choice among $agreements, those the person is not current in, each sent
    at its current version; Signed on is $today; and Name as signed is as written on the paper. For a
    person whose agreements take a parent or guardian's part ($minor, from their `signers`) the paper has
    two parts, the member's signature and a parent or guardian's (admin.shared.paperParts), among
    $guardians or one not on record, either of which may be left empty; otherwise the one name.
    $idempotencyKey is the key the form sends, so a second press records no second
    signature. A refusal comes back here in the server's words, at the field it names, with what was typed.
--}}
@use('App\Http\Controllers\Portal\Onboarding\RecordPaperSignature')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = RecordPaperSignature::FORM;
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="paperSignature" testid="paperSignatureForm" save="Record it"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <x-slot:line>For {{ $person->displayName }}. A signature is never changed or removed once it is recorded.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @foreach ($agreements as $agreement)
            <input type="hidden" name="{{ RecordPaperSignature::VERSIONS }}[{{ $agreement->documentId }}]" value="{{ $agreement->currentVersionNumber }}">
        @endforeach
        <x-field :form="$form" :faults="$faults" field="documentId" label="Agreement" type="select" :value="count($agreements) === 1 ? $agreements[0]->documentId : null" required testid="agreementChoice"
                 :options="(count($agreements) !== 1 ? ['' => 'Choose an agreement'] : []) + collect($agreements)->mapWithKeys(static fn ($agreement): array => [$agreement->documentId => $agreement->title])->all()" />
        <x-field :form="$form" :faults="$faults" field="signedOn" label="Signed on" type="date" width="short" :value="$today" required autocomplete="off" testid="signedOn" />
        @if ($minor)
            @include('admin.shared.paperParts', ['form' => $form, 'guardians' => $guardians])
        @else
            <x-field :form="$form" :faults="$faults" field="nameAsSigned" label="Name as signed" width="long" required hint="As it is written on the paper." autocomplete="off" testid="nameAsSigned" />
        @endif
    </x-modal-page>
</x-layouts.portal>
