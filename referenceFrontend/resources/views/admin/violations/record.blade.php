{{--
    Record violation (App\Http\Controllers\Admin\Violations\ShowRecordViolation, VIO-2, D317), a page that is its
    form, which the Violations tab of a person's page leads to: under the record head (<x-record-head>, the part
    #recordViolationHead) with Back to the person ($steps) and Record where Save stands, and no More and no
    Discard. It is one section, so the head draws no links. The form (#recordViolationForm) is sent as a page
    (data-mh-page), as multipart form data since it may carry a file, to admin.people.violations.store with the
    idempotency key $idempotencyKey and the list the person's page was opened from ($fromList); its refusal is
    drawn at the top of it and a field's beside the field, with what was typed kept and the head marked as
    holding changes, and Record can be pressed from the start. Where the person may not record violations
    ($saveWhyOff) every field and Record are drawn disabled with the kit's sentence.

    Its fields: Type, of $types, the types not retired, each with its points; When, a date and a time in the
    organization's time zone, $now to start with; then the fields every violation form shares
    (admin.violations.fields), What follows starting as the usual consequence of $type, the type the address
    named, where there is one, and otherwise saying that the type's usual one follows; and File, a picture or a
    PDF, which is sent once the violation is recorded. $places are Where's options and $person the person.
--}}
@use('App\Http\Controllers\Admin\Violations\RecordViolation')
@use('App\Http\Controllers\Admin\Violations\ShowRecordViolation')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\ViolationWords')
@php
    $form = ShowRecordViolation::FORM;
    $refused = $faults->form === $form;
    $off = $saveWhyOff !== null;
    $typed = $refused && is_array(old(\App\Http\Controllers\Admin\Violations\ViolationInput::LINKS)) ? old(\App\Http\Controllers\Admin\Violations\ViolationInput::LINKS) : [];
@endphp
<x-layouts.admin :title="ShowRecordViolation::TITLE">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="ShowRecordViolation::TITLE" :steps="$steps" :form="ShowRecordViolation::FORM_ID" save="Record" :save-why-off="$saveWhyOff" part="recordViolationHead" :changed="$refused" />
    <div class="mh-record">
        <p class="text-secondary mh-record__line" data-testid="recordViolationLine">For {{ $person->displayName }}. A violation is never deleted: a wrong one is withdrawn with a reason.</p>
        <form id="{{ ShowRecordViolation::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.people.violations.store', ['personId' => $person->id, ...$fromList]) }}" enctype="multipart/form-data"
              data-mh-file-not-arrived="{{ app(\App\Support\Kit\FileUploads::class)->notArrived() }}" data-mh-page data-testid="recordViolationForm">
            @csrf
            @foreach ($fromList as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @if ($faults->refusalFor($form) !== null)
                <div class="mh-record__refusal" data-testid="recordViolationRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
            @endif
            <x-record-section id="recordViolationDetails" title="Violation" card testid="recordViolationDetails">
                <x-field :form="$form" :faults="$faults" field="violationTypeId" label="Type" type="select" width="long" :value="$type?->id ?? ''" :required="! $off" :no-permission="$off" testid="violationType"
                         :options="['' => 'Choose a type'] + collect($types)->mapWithKeys(static fn ($offered): array => [$offered->id => $offered->name.', '.ViolationWords::points($offered->points)])->all()"
                         :hint="$types === [] ? 'No violation type is offered yet. Add one under Violation types.' : null" />
                <x-field :form="$form" :faults="$faults" field="occurredAt" label="When" type="datetime-local" width="medium" :value="$now" :required="! $off" hint="When it happened, not later than now." :no-permission="$off" testid="violationOccurredAt" />
                @include('admin.violations.fields', [
                    'values' => ['happened' => '', 'wordsForPerson' => '', 'consequence' => $type?->usualConsequence ?? '', 'place' => ''],
                    'links' => $typed,
                    'consequenceHint' => 'Left empty, the type\'s usual consequence follows.',
                ])
                <x-field :form="$form" :faults="$faults" :field="RecordViolation::FILE_FIELD" label="File" type="file" accept="image/jpeg,image/png,image/webp,application/pdf"
                         hint="Optional. A picture or a PDF, sent once the violation is recorded. More can be added on its page." :no-permission="$off" testid="violationFile" />
            </x-record-section>
        </form>
    </div>
</x-layouts.admin>
