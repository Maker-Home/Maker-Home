{{--
    The group Documents of a program's page and of a certification's page: the documents the record carries,
    which go in the same save as its other fields (CNT-7). $rows are every document not deleted that the person
    may read, each with a tick and a field Position, the ticked ones first in the order they are carried and the
    rest by title with no position, with "Must be signed" beside one that must be; or the list's refusal, drawn
    in the server's words in place of the ticks, when nothing of the group is sent and the record keeps what it
    carries. $carried is what the record carries as it was read, or as the form was sent, which the form sends
    back so that the documents go only where they changed; $form names the form whose refusal names a document
    by its place among those sent; $signedInOrder says the record is a program, whose check-in asks the
    documents that must be signed to be signed in this order; $opens, true on a certification's page, draws Open
    after each tick, a link to the document's page. With script on the positions are hidden and each ticked row
    gets Move up and Move down.
--}}
@use('App\Http\Controllers\Admin\Documents\CarriedDocuments')
@use('App\Support\Api\ShownRefusal')
@php($chosenAt = 0)
<fieldset class="mb-3" data-testid="carriedDocumentsField" data-mh-order>
    <legend class="form-label">Documents</legend>
    <p class="form-hint mt-0" data-testid="carriedDocumentsHint">Documents people get with it, such as {{ $signedInOrder ? 'a handout or an agreement of its own' : 'a tool\'s procedure' }}. They are shown in this order, up to {{ CarriedDocuments::MOST }}.@if ($signedInOrder) One that must be signed is signed before the class, after what the building asks of everyone.@endif</p>
    @if ($rows instanceof ShownRefusal)
        <x-refusal :refusal="$rows" />
    @else
        <input type="hidden" name="{{ CarriedDocuments::DRAWN }}" value="1">
        <input type="hidden" name="{{ CarriedDocuments::CARRIED }}" value="{{ \App\Support\Admin\RecordTags::keptFromSending(request(), $form) && is_string(old(CarriedDocuments::CARRIED)) ? old(CarriedDocuments::CARRIED) : $carried }}">
        @if ($rows === [])
            <p class="text-secondary mb-0" data-testid="noDocumentsToChoose">There is no document to choose.</p>
        @else
            @foreach ($rows as $row)
                @php($fault = $row['chosen'] ? $faults->fieldFor($form, CarriedDocuments::FIELD.'.'.$chosenAt++) : null)
                <div class="mh-order-row" data-testid="documentChoice" data-mh-order-row data-mh-order-title="{{ $row['title'] }}">
                    <label class="form-check mh-order-row__choice">
                        <input @class(['form-check-input', 'is-invalid' => $fault !== null]) type="checkbox" name="{{ CarriedDocuments::FIELD }}[]" data-mh-order-tick value="{{ $row['id'] }}" @checked($row['chosen'])>
                        <span class="form-check-label">{{ $row['title'] }}@if ($row['mustBeSigned']) <x-status tone="warning" class="ms-1" data-testid="mustBeSigned">Must be signed</x-status>@endif</span>
                        @if ($fault !== null)
                            <span class="invalid-feedback d-block">{{ $fault }}</span>
                        @endif
                    </label>
                    @if ($opens ?? false)
                        <x-button variant="link" small :href="route('admin.documents.show', ['documentId' => $row['id']])" :aria-label="'Open '.$row['title']" testid="openCarriedDocument">Open</x-button>
                    @endif
                    <span class="mh-order-row__position" data-mh-order-position>
                        <label class="form-label mb-0" for="documentPosition-{{ $row['id'] }}">Position<span class="visually-hidden"> of {{ $row['title'] }}</span></label>
                        <input class="form-control form-control-sm" type="number" min="1" step="1" inputmode="numeric" id="documentPosition-{{ $row['id'] }}" name="{{ CarriedDocuments::POSITIONS }}[{{ $row['id'] }}]" value="{{ $row['position'] }}" data-testid="documentPosition">
                    </span>
                </div>
            @endforeach
        @endif
    @endif
</fieldset>
