{{--
    One row of the certification form's Requirements (admin.certifications.form, drawn by <x-repeater>,
    CERT-15): Type (Agreement signed, ID check, Card or badge), then the one field its type takes: for an
    agreement signed, Agreement, a choice of $agreements by title; for a card or badge, Accepts (Access card,
    QR badge, Either); for an ID check, nothing. formFits.js shows only the field the row's Type takes
    (data-mh-shown-when); with script off both show, and the frontend sends only the one its Type names
    (App\Http\Controllers\Admin\Certifications\RequirementRows). A fault the server's refusal names on the
    row's type, agreement or credential is drawn on that field in its words. $place is the row's place, or
    App\Support\Kit\Repeater::PLACE in the template of an empty row; $row its values (`type`, `documentId`,
    `accepts`); $agreements the agreements that may be chosen, each title by its document's id; $types,
    where given, the types the row offers, as an area's Requirements offer two (ACC-30): Accepts is drawn
    only where Card or badge is among them.
--}}
@use('App\ApiClient\CredentialAccepts')
@use('App\ApiClient\RequirementType')
@use('App\Http\Controllers\Admin\Certifications\RequirementRows')
@use('App\Support\Admin\RequirementWords')
@php
    $rowId = $form.'-requirements-'.$place;
    $name = RequirementRows::FIELD.'['.$place.']';
    $fault = static fn (string $field): ?string => $faults->fieldFor($form, RequirementRows::FIELD.'.'.$place.'.'.$field);
    $typeFault = $fault(RequirementRows::TYPE);
    $documentFault = $fault(RequirementRows::DOCUMENT);
    $acceptsFault = $fault(RequirementRows::ACCEPTS);
    $offered = $types ?? RequirementType::cases();
@endphp
<div class="row g-2 align-items-end">
    <div class="col-sm-5 mb-3">
        <label class="form-label" for="{{ $rowId }}-type">Type</label>
        <select @class(['form-select', 'is-invalid' => $typeFault !== null]) id="{{ $rowId }}-type" name="{{ $name }}[{{ RequirementRows::TYPE }}]" data-testid="requirementType"
                @if ($typeFault !== null) aria-invalid="true" aria-describedby="{{ $rowId }}-type-error" @endif>
            @foreach ($offered as $type)
                <option value="{{ $type->value }}" @selected($row['type'] === $type->value)>{{ RequirementWords::type($type) }}</option>
            @endforeach
        </select>
        @if ($typeFault !== null)
            <div class="invalid-feedback" id="{{ $rowId }}-type-error">{{ $typeFault }}</div>
        @endif
    </div>
    <div class="col-sm-7 mb-3" data-mh-shown-when="{{ $name }}[{{ RequirementRows::TYPE }}]:{{ RequirementType::Agreement->value }}">
        <label class="form-label" for="{{ $rowId }}-documentId">Agreement</label>
        <select @class(['form-select', 'is-invalid' => $documentFault !== null]) id="{{ $rowId }}-documentId" name="{{ $name }}[{{ RequirementRows::DOCUMENT }}]" data-testid="requirementAgreement"
                @if ($documentFault !== null) aria-invalid="true" aria-describedby="{{ $rowId }}-documentId-error" @endif>
            <option value="" @selected($row['documentId'] === '')>Choose an agreement</option>
            @foreach ($agreements as $id => $title)
                <option value="{{ $id }}" @selected($row['documentId'] === (string) $id)>{{ $title }}</option>
            @endforeach
        </select>
        @if ($documentFault !== null)
            <div class="invalid-feedback" id="{{ $rowId }}-documentId-error">{{ $documentFault }}</div>
        @endif
    </div>
    @if (in_array(RequirementType::Credential, $offered, true))
        <div class="col-sm-7 mb-3" data-mh-shown-when="{{ $name }}[{{ RequirementRows::TYPE }}]:{{ RequirementType::Credential->value }}">
            <label class="form-label" for="{{ $rowId }}-accepts">Accepts</label>
            <select @class(['form-select', 'is-invalid' => $acceptsFault !== null]) id="{{ $rowId }}-accepts" name="{{ $name }}[{{ RequirementRows::ACCEPTS }}]" data-testid="requirementAccepts"
                    @if ($acceptsFault !== null) aria-invalid="true" aria-describedby="{{ $rowId }}-accepts-error" @endif>
                @foreach (CredentialAccepts::cases() as $accepts)
                    <option value="{{ $accepts->value }}" @selected($row['accepts'] === $accepts->value)>{{ RequirementWords::accepts($accepts) }}</option>
                @endforeach
            </select>
            @if ($acceptsFault !== null)
                <div class="invalid-feedback" id="{{ $rowId }}-accepts-error">{{ $acceptsFault }}</div>
            @endif
        </div>
    @endif
</div>
