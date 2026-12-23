{{--
    A new violation type's page, a page that is its form, which the Violation types page's New violation type
    leads to, with Create where Save stands (VIO-1). $steps is the way back alone to the types;
    $saveWhyOff why Create is drawn disabled, when the fields are too; $idempotencyKey the key the form sends,
    as a page. Create can be pressed from the start and leads to the new type's page; a refusal is drawn at the
    top of the form and a field's beside the field, with what was typed kept and the head marked as holding
    changes.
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
