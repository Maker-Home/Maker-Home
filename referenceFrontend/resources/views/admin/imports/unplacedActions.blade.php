{{--
    How one record a run could not place is settled (App\Http\Controllers\Admin\Imports\LinkImportedRecord,
    docs/design.md MIG-25): one an admin has linked by hand says so, with its person where the API names
    them; one not yet settled is offered, where $mayLink, the form that links it to a person here by their
    id, put in from the line where the API names a person. The id typed is put back on this row alone after
    a refusal ($refusal, the page's), and its field marked where the API named it.
--}}
@php
    $field = \App\Http\Controllers\Admin\Imports\LinkImportedRecord::PERSON_FIELD;
    $thisRow = old('sourceReference') === $record->sourceReference;
    $atFault = $thisRow && $refusal?->concerns($field) === true;
    $fieldId = 'link-'.substr(hash('sha256', $record->sourceReference), 0, 16);
@endphp
@if ($record->settled)
    <span class="badge bg-success-lt" data-testid="unplacedSettled">Linked by hand</span>
    @if ($record->personId !== null)
        <a href="{{ route('admin.people.show', ['personId' => $record->personId]) }}">The person</a>
    @endif
@elseif ($mayLink)
    <form method="post" action="{{ route('admin.imports.link', ['importRunId' => $run->id]) }}" class="row g-2 align-items-start" data-testid="linkRecordForm" novalidate>
        @csrf
        <input type="hidden" name="providerId" value="{{ $run->providerId }}">
        <input type="hidden" name="sourceReference" value="{{ $record->sourceReference }}">
        <div class="col">
            <label class="visually-hidden" for="{{ $fieldId }}">The id of the person here it is</label>
            <input type="text" @class(['form-control', 'is-invalid' => $atFault]) id="{{ $fieldId }}" name="{{ $field }}" value="{{ $thisRow ? old($field, '') : ($record->personId ?? '') }}" placeholder="Person's id" autocomplete="off" required maxlength="22" @if ($atFault) aria-invalid="true" aria-describedby="{{ $fieldId }}Error" @endif>
            @if ($atFault)
                <div class="invalid-feedback" id="{{ $fieldId }}Error">{{ $refusal->fields[$field] }}</div>
            @endif
        </div>
        <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Link to this person</button></div>
    </form>
@else
    <span class="text-secondary">Not settled</span>
@endif
