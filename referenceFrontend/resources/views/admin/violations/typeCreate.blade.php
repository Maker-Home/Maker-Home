{{--
    A new violation type's page (App\Http\Controllers\Admin\Violations\ShowCreateViolationType, VIO-1, D317),
    which the Violation types page's New violation type leads to: a page that is its form, under the record
    head (<x-record-head>, the part #newViolationTypeHead) with Back alone to the types ($steps), Create where
    Save stands, and no More and no Discard. It is one section, so the head draws no links. The form
    (#newViolationTypeForm) is sent as a page (data-mh-page) to admin.violationTypes.store with the idempotency
    key $idempotencyKey, its refusal drawn at the top of it and a field's beside the field with what was typed
    kept and the head marked as holding changes, and Create can be pressed from the start. Where the person
    may not make types ($saveWhyOff) the fields and Create are drawn disabled with the kit's sentence. Create
    leads to the new type's page.
--}}
@use('App\Http\Controllers\Admin\Violations\ShowCreateViolationType')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = ShowCreateViolationType::FORM;
    $refused = $faults->form === $form;
@endphp
<x-layouts.admin title="New violation type">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head title="New violation type" :steps="$steps" :form="ShowCreateViolationType::FORM_ID" save="Create" :save-why-off="$saveWhyOff" part="newViolationTypeHead" :changed="$refused" />
    <div id="newViolationTypeBody" class="mh-record">
        <p class="text-secondary mh-record__line" data-testid="newViolationTypeLine">Changing a type later changes nothing already recorded: a violation keeps the points, the days and whether the person is told as its type had them.</p>
        <form id="{{ ShowCreateViolationType::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.violationTypes.store') }}" data-mh-page data-testid="createViolationTypeForm">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @if ($faults->refusalFor($form) !== null)
                <div class="mh-record__refusal" data-testid="createViolationTypeRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
            @endif
            <x-record-section id="newViolationTypeDetails" title="Details" card testid="sectionDetails">
                @include('admin.violations.typeFields', ['type' => null, 'off' => $saveWhyOff !== null])
            </x-record-section>
        </form>
    </div>
</x-layouts.admin>
