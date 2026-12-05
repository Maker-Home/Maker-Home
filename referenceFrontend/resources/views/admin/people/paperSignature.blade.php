{{--
    Recording an agreement signed on paper (App\Http\Controllers\Admin\People\ShowRecordPaperSignature,
    AGR-7, D317), an act's page that is its form, opened from the Agreements card of the person's page: the
    record head (<x-record-head>, the part #paperSignatureHead) with Back alone to the person's page ($steps,
    carrying the list that page was opened from, $fromList), Record where Save stands, and no More and no
    Discard. It is one section, so the head draws no links. The form (#paperSignatureForm) is sent as a page
    (data-mh-page) to the same address with the same list, its refusal drawn at the top of it and a field's
    beside the field with what was typed kept but the file, and Record can be pressed from the start. Where
    the person may not record a paper signature ($saveWhyOff, the kit's sentence) the fields and Record are
    drawn disabled with it.

    $person is whom it is for, $agreements the documents that must be signed the API gave, each named by its
    title, with $agreementsRefusal where it refused, and $idempotencyKey the key the form sends, so a second
    press records no second signature. The version is typed, since the paper may carry an earlier one; the
    hint names each agreement's current version. Where the person's agreements take a parent or guardian's
    part ($minor, from their `signers`) the paper has two parts, the member's signature and a parent or
    guardian's (admin.shared.paperParts), either of which may be left empty; otherwise the one name. A scan
    may be sent as a file, and is then put on each signature recorded; the record is the signature, so none is
    required (AGR-7).
--}}
@use('App\Http\Controllers\Admin\People\RecordPaperSignature')
@use('App\Http\Controllers\Admin\People\ShowRecordPaperSignature')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = RecordPaperSignature::FORM;
    $chosen = count($agreements) === 1 ? $agreements[0]->id : null;
    $versions = implode(', ', array_map(static fn ($agreement): string => $agreement->title.' '.$agreement->version, $agreements));
@endphp
<x-layouts.admin :title="ShowRecordPaperSignature::TITLE">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="ShowRecordPaperSignature::TITLE" :steps="$steps" :form="ShowRecordPaperSignature::FORM_ID" save="Record" :save-why-off="$saveWhyOff" part="paperSignatureHead" :changed="$faults->form === $form" />
    <div class="mh-record">
        <p class="text-secondary mh-record__line" data-testid="paperSignatureLine">For {{ $person->displayName }}. A signature is never changed or removed once it is recorded.</p>
        <form id="{{ ShowRecordPaperSignature::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.people.paperSignatures.store', ['personId' => $person->id, ...$fromList]) }}" enctype="multipart/form-data"
              data-mh-file-not-arrived="{{ app(\App\Support\Kit\FileUploads::class)->notArrived() }}" data-mh-page data-testid="paperSignatureForm">
            @csrf
            @foreach ($fromList as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @if ($faults->refusalFor($form) !== null)
                <div class="mh-record__refusal" data-testid="paperSignatureRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
            @endif
            @if ($saveWhyOff !== null)
                <div class="form-hint mb-3" data-testid="paperSignatureNoPermission">{{ $saveWhyOff }}</div>
            @endif
            <fieldset @disabled($saveWhyOff !== null) class="mh-record__fields">
                <x-record-section id="paperSignatureDetails" title="Paper signature" card testid="paperSignatureDetails">
                    @if ($agreementsRefusal !== null)
                        <x-refusal :refusal="$agreementsRefusal" />
                    @endif
                    <x-field :form="$form" :faults="$faults" field="documentId" label="Agreement" type="select" :value="$chosen" required
                             :options="(count($agreements) !== 1 ? ['' => 'Choose an agreement'] : []) + collect($agreements)->mapWithKeys(static fn ($agreement): array => [$agreement->id => $agreement->title])->all()" />
                    <x-field :form="$form" :faults="$faults" field="versionNumber" label="Version" type="number" width="short" :value="count($agreements) === 1 ? (string) $agreements[0]->version : ''" required :hint="$versions === '' ? 'The version printed on the paper.' : 'The version printed on the paper. Current versions: '.$versions.'.'" autocomplete="off" />
                    <x-field :form="$form" :faults="$faults" field="signedOn" label="Date signed" type="date" width="short" required hint="Today or earlier." autocomplete="off" />
                    @if ($minor)
                        @include('admin.shared.paperParts', ['form' => $form, 'guardians' => $person->guardians ?? []])
                    @else
                        <x-field :form="$form" :faults="$faults" field="nameAsSigned" label="Name as signed" width="long" required hint="As it is written on the paper." autocomplete="off" />
                    @endif
                    <x-field :form="$form" :faults="$faults" :field="RecordPaperSignature::FILE_FIELD" label="Scan" type="file" accept="application/pdf,image/jpeg,image/png"
                             hint="Optional. A PDF, JPEG or PNG of the signed paper. It cannot be replaced later." />
                </x-record-section>
            </fieldset>
        </form>
    </div>
</x-layouts.admin>
