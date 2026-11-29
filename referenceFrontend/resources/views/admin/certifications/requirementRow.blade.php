{{--
    One row of a certification's Requirements (admin.certifications.requirementsFields, drawn by <x-repeater>,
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
    $field = static fn (string $part): string => RequirementRows::FIELD.'.'.$place.'.'.$part;
    $offered = $types ?? RequirementType::cases();
@endphp
<div class="row g-2 align-items-end">
    <div class="col-sm-5">
        <x-field :form="$form" :faults="$faults" :field="$field(RequirementRows::TYPE)" :name="$name.'['.RequirementRows::TYPE.']'" :id="$rowId.'-type'" label="Type" type="select" testid="requirementType">
            @foreach ($offered as $type)
                <option value="{{ $type->value }}" @selected($row['type'] === $type->value)>{{ RequirementWords::type($type) }}</option>
            @endforeach
        </x-field>
    </div>
    <div class="col-sm-7" data-mh-shown-when="{{ $name }}[{{ RequirementRows::TYPE }}]:{{ RequirementType::Agreement->value }}">
        <x-field :form="$form" :faults="$faults" :field="$field(RequirementRows::DOCUMENT)" :name="$name.'['.RequirementRows::DOCUMENT.']'" :id="$rowId.'-documentId'" label="Agreement" type="select" testid="requirementAgreement">
            <option value="" @selected($row['documentId'] === '')>Choose an agreement</option>
            @foreach ($agreements as $id => $title)
                <option value="{{ $id }}" @selected($row['documentId'] === (string) $id)>{{ $title }}</option>
            @endforeach
        </x-field>
    </div>
    @if (in_array(RequirementType::Credential, $offered, true))
        <div class="col-sm-7" data-mh-shown-when="{{ $name }}[{{ RequirementRows::TYPE }}]:{{ RequirementType::Credential->value }}">
            <x-field :form="$form" :faults="$faults" :field="$field(RequirementRows::ACCEPTS)" :name="$name.'['.RequirementRows::ACCEPTS.']'" :id="$rowId.'-accepts'" label="Accepts" type="select" testid="requirementAccepts">
                @foreach (CredentialAccepts::cases() as $accepts)
                    <option value="{{ $accepts->value }}" @selected($row['accepts'] === $accepts->value)>{{ RequirementWords::accepts($accepts) }}</option>
                @endforeach
            </x-field>
        </div>
    @endif
</div>
