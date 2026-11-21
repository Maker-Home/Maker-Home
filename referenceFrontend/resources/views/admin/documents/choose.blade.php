{{--
    Choose documents, the form that sets the documents a course or a certification carries (CNT-7;
    App\Http\Controllers\Admin\Courses\ShowCourseDocuments, App\Http\Controllers\Admin\Certifications\
    ShowCertificationDocuments): $name is the record's name, $back its page and $action where the form is
    sent. $rows are every document not deleted that the person may read, as
    App\Http\Controllers\Admin\Documents\CarriedDocuments gives them, each with a tick, the ticked ones first
    in the order they are carried and the rest by title, with "Must be signed" beside one that must be; or
    the list's refusal, drawn in the server's words in place of the ticks. The ticked ones are sent whole, in
    the order drawn. After a refusal the ticks sent are drawn first, in the order sent, the server's refusal
    above the form and its words for one document beside it. A form's own page (<x-modal-page>), which the
    record's page opens in a modal; its save redraws the record's card of documents.
--}}
@use('App\Http\Controllers\Admin\Documents\CarriedDocuments')
@use('App\Support\Api\ShownRefusal')
@php
    $form = CarriedDocuments::FORM;
    $chosenAt = 0;
@endphp
<x-layouts.admin title="Choose documents" width="reading">
    <x-modal-page title="Choose documents" id="chooseDocuments" testid="chooseDocumentsForm" save="Save" method="put"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <x-slot:line>Of {{ $name }}. They are shown in this order, up to {{ CarriedDocuments::MOST }}.</x-slot:line>
        <input type="hidden" name="{{ CarriedDocuments::DRAWN }}" value="1">
        @if ($rows instanceof ShownRefusal)
            <x-refusal :refusal="$rows" />
        @elseif ($rows === [])
            <p class="text-secondary mb-0" data-testid="noDocumentsToChoose">There is no document to choose.</p>
        @else
            <fieldset class="mb-0">
                <legend class="form-label">Documents</legend>
                @foreach ($rows as $row)
                    @php($fault = $row['chosen'] ? $faults->fieldFor($form, CarriedDocuments::FIELD.'.'.$chosenAt++) : null)
                    <label class="form-check" data-testid="documentChoice">
                        <input @class(['form-check-input', 'is-invalid' => $fault !== null]) type="checkbox" name="{{ CarriedDocuments::FIELD }}[]" value="{{ $row['id'] }}" @checked($row['chosen'])>
                        <span class="form-check-label">{{ $row['title'] }}@if ($row['signing']) <span class="badge bg-warning-lt ms-1">Must be signed</span>@endif</span>
                        @if ($fault !== null)
                            <span class="invalid-feedback d-block">{{ $fault }}</span>
                        @endif
                    </label>
                @endforeach
            </fieldset>
        @endif
    </x-modal-page>
</x-layouts.admin>
