{{--
    Choose documents, the form that sets the documents a course or a certification carries (CNT-7;
    App\Http\Controllers\Admin\Courses\ShowCourseDocuments, App\Http\Controllers\Admin\Certifications\
    ShowCertificationDocuments): $name is the record's name, $back its page and $action where the form is
    sent. $rows are every document not deleted that the person may read, as
    App\Http\Controllers\Admin\Documents\CarriedDocuments gives them, each with a tick and a field Position,
    the ticked ones first in the order they are carried, numbered 1, 2, …, and the rest by title with no
    position, with "Must be signed" beside one that must be; or the list's refusal, drawn in the server's
    words in place of the ticks. $signedInOrder says the record is a course, whose check-in asks those of
    its documents that must be signed to be signed in this order; the line above the form names what its
    documents are for, handouts or a waiver for a course and a tool's procedure for a certification. The ticked ones are sent whole, ordered by their positions
    (CarriedDocuments::sent()). With script on, public/assets/orderRows.js hides the positions and draws
    Move up and Move down on each ticked row, which move it among the ticked ones and set the positions to
    match. After a refusal the ticks and positions sent are drawn back, the ticked ones first in the order
    sent, the server's refusal above the form and its words for one document beside it. A form's own page
    (<x-modal-page>), which the record's page opens in a modal; its save redraws the record's card of
    documents. Where it is given $etag, the record's version tag as it was read, the form sends it back
    (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Admin\Documents\CarriedDocuments')
@use('App\Support\Api\ShownRefusal')
@php
    $form = CarriedDocuments::FORM;
    $chosenAt = 0;
@endphp
<x-layouts.admin title="Choose documents" width="reading">
    <x-slot:scripts>
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="Choose documents" id="chooseDocuments" testid="chooseDocumentsForm" save="Save" method="put"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)" :etag="$etag ?? null">
        <x-slot:line>Documents people get with {{ $name }}, such as {{ $signedInOrder ? 'handouts or a waiver' : 'a tool\'s procedure' }}. They are shown in this order, up to {{ CarriedDocuments::MOST }}.@if ($signedInOrder) Those marked Must be signed are signed at check-in, in this order.@endif</x-slot:line>
        <input type="hidden" name="{{ CarriedDocuments::DRAWN }}" value="1">
        @if ($rows instanceof ShownRefusal)
            <x-refusal :refusal="$rows" />
        @elseif ($rows === [])
            <p class="text-secondary mb-0" data-testid="noDocumentsToChoose">There is no document to choose.</p>
        @else
            <fieldset class="mb-0" data-mh-order>
                <legend class="form-label">Documents</legend>
                @foreach ($rows as $row)
                    @php($fault = $row['chosen'] ? $faults->fieldFor($form, CarriedDocuments::FIELD.'.'.$chosenAt++) : null)
                    <div class="mh-order-row" data-testid="documentChoice" data-mh-order-row data-mh-order-title="{{ $row['title'] }}">
                        <label class="form-check mh-order-row__choice">
                            <input @class(['form-check-input', 'is-invalid' => $fault !== null]) type="checkbox" name="{{ CarriedDocuments::FIELD }}[]" data-mh-order-tick value="{{ $row['id'] }}" @checked($row['chosen'])>
                            <span class="form-check-label">{{ $row['title'] }}@if ($row['mustBeSigned']) <span class="badge bg-warning-lt ms-1">Must be signed</span>@endif</span>
                            @if ($fault !== null)
                                <span class="invalid-feedback d-block">{{ $fault }}</span>
                            @endif
                        </label>
                        <span class="mh-order-row__position" data-mh-order-position>
                            <label class="form-label mb-0" for="documentPosition-{{ $row['id'] }}">Position<span class="visually-hidden"> of {{ $row['title'] }}</span></label>
                            <input class="form-control form-control-sm" type="number" min="1" step="1" inputmode="numeric" id="documentPosition-{{ $row['id'] }}" name="{{ CarriedDocuments::POSITIONS }}[{{ $row['id'] }}]" value="{{ $row['position'] }}" data-testid="documentPosition">
                        </span>
                    </div>
                @endforeach
            </fieldset>
        @endif
    </x-modal-page>
</x-layouts.admin>
