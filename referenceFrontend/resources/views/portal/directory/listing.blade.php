{{--
    The form that chooses whether the person is in the directory and what of them it shows
    (App\Http\Controllers\Portal\Directory\ShowListingForm): a form's own page (<x-modal-page>), which the
    directory opens in a modal over itself. A box to be listed, which shows the name; a box for the photo,
    the email address and the certifications; and a box for each value of the organization's own fields
    that may show ($offered), named and with the value. Each starts as the listing stands, or after a
    refusal as it was sent. A refusal comes back here in the API's words.
--}}
@use('App\Http\Controllers\Portal\Directory\ChangeListing')
@use('App\Http\Controllers\Portal\Directory\ShowListingForm')
@php
    $refusedHere = $faults->form === ChangeListing::FORM;
    $ticked = static fn (string $field, bool $now): bool => $refusedHere ? old($field) === '1' : $now;
    $shownFields = $refusedHere ? (array) old(ChangeListing::FIELDS_FIELD, []) : $listing->shownFields;
    $boxes = [
        ChangeListing::PHOTO_FIELD => ['Show my photo', $listing->showPhoto],
        ChangeListing::EMAIL_FIELD => ['Show my email address', $listing->showEmail],
        ChangeListing::CERTIFICATIONS_FIELD => ['Show my certifications', $listing->showCertifications],
    ];
@endphp
<x-layouts.portal :title="ShowListingForm::TITLE" width="reading">
    <x-modal-page :title="ShowListingForm::TITLE" id="listing" testid="listingForm" save="Save my listing" method="put"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor(ChangeListing::FORM)"
                  line="Only members in good standing see the directory. Nothing of you shows until you choose it here.">
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="listing-listed" name="{{ ChangeListing::LISTED_FIELD }}" value="1" aria-describedby="listing-listed-hint" @if ($ticked(ChangeListing::LISTED_FIELD, $listing->listed)) checked @endif>
            <label class="form-check-label" for="listing-listed">List me in the directory</label>
            <div class="form-hint" id="listing-listed-hint">Your name shows whenever you are listed.</div>
        </div>
        <fieldset class="mb-0">
            <legend class="form-label">Also show</legend>
            @foreach ($boxes as $field => [$label, $now])
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="listing-{{ $field }}" name="{{ $field }}" value="1" @if ($ticked($field, $now)) checked @endif>
                    <label class="form-check-label" for="listing-{{ $field }}">{{ $label }}</label>
                </div>
            @endforeach
            @foreach ($offered as $value)
                <div class="form-check" data-testid="listingField">
                    <input class="form-check-input" type="checkbox" id="listing-field-{{ $loop->index }}" name="{{ ChangeListing::FIELDS_FIELD }}[]" value="{{ $value->fieldKey }}" @if (in_array($value->fieldKey, $shownFields, true)) checked @endif>
                    <label class="form-check-label" for="listing-field-{{ $loop->index }}">{{ $value->name }}: {{ $value->value }}</label>
                </div>
            @endforeach
        </fieldset>
    </x-modal-page>
</x-layouts.portal>
