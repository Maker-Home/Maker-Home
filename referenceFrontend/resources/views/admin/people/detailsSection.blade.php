{{--
    The Details section of a person's page (App\Http\Controllers\Admin\People\PersonDetailsReader, ADM-2,
    MEM-13), the page's first section and its one form (#personForm, PATCH to admin.people.change, sent as
    multipart for the photos, its address carrying the list the page was opened from), which the head's Save
    sends and Discard draws again. The part #personDetails holds it, so every press that moves the person's
    version tag redraws it and asks first where it holds changes not saved (public/assets/recordHead.js).
    It carries $etag, the person's version tag as the page read it (App\Support\Admin\RecordTags), and the
    values it was drawn with, so a save sends only what was typed otherwise. Above the section, the refusal
    of the form where it is not of a file alone, and $othersSaved, the line that the other changes were saved
    or that some were and the rest is to be sent again (App\Support\Admin\SeveralCallSave).

    The main column holds headed groups, one column, each field as wide as what goes in it
    (docs/codingStandards.md, Pages). Who they are: the legal name where the read gave it, drawn disabled
    with the kit's sentence without $mayCorrectName; the display name, drawn disabled so without
    $mayChangeName; the date of birth where $birthShown, drawn disabled so without $mayCorrectBirth or
    $mayChangeName, since the person's change saves it; then one
    input for each field the organization defines that the read gave the caller ($ownFields, or the refusal of
    their read in their place), by its type (admin.shared.profileFieldInput), drawn disabled so without
    $mayChangeContact; and when the record was made and last changed. A field the import source is in charge
    of is drawn disabled and marked Imported: the legal name, never the display name. Where an ID check
    accepted the legal name ($person->legalNameLocked) its hint says so, with the check's day where the read
    gave it ($acceptedOn), and Reason is asked under it, sent with a changed legal name; on the caller's own
    record ($ownRecord) the locked name, the date of birth and the private photo are drawn disabled, since the
    server lets another admin alone change them. Then, where the read gave the contact details, How to reach
    them, the email address with whether it is confirmed, the phone and the address, and Emergency contact
    (admin.people.detailsFields), drawn disabled without $mayChangeContact; then Notes, the note admins keep
    on the person (admin.people.noteCard). The side holds the Photo and
    Private photo cards (admin.people.photoFields). No other form stands inside this one: Resend confirmation
    email is in the head's More.

    With $person null it is the Details section of a new person's page (admin.people.create,
    App\Http\Controllers\Admin\People\ShowCreatePerson): the same form and section, empty, with the fields
    the new person's form sends (createPerson, MEM-1, MEM-13): the legal name, asked; the display name, which
    may be left empty when it is the legal name; the date of birth, its hint on the guardian; and the contact
    details, as on the person's page; the organization's own fields under Who they are ($ownFields, each empty,
    drawn disabled where $ownFieldsWhyOff says so); Notes (admin.people.noteCard), sent with the person and
    drawn disabled where $noteWhyOff says so; then Guardian (admin.people.newGuardianCard), for a person under
    18. Beside them the Photo and Private photo cards and What happens next (admin.people.newPersonSide). The
    photo, the private photo, the organization's fields and the guardian are sent after the person is made
    (App\Http\Controllers\Admin\People\CreatePerson). The form is sent as a page (POST to admin.people.store, data-mh-page) with its
    idempotency key ($idempotencyKey), so a second press makes no second person, and no version tag. Every
    field is drawn disabled with the kit's sentence where $saveWhyOff says the caller may not make a person.
--}}
@use('App\Http\Controllers\Admin\People\PersonInput')
@use('App\Http\Controllers\Admin\People\PersonPhotoInput')
@use('App\Http\Controllers\Admin\People\ShowPerson')
@use('App\Support\Admin\PersonSections')
@use('App\Support\PersonNames')
@use('App\Http\Controllers\Admin\People\CreatePerson')
@php
    $new = $person === null;
    $form = $new ? CreatePerson::FORM : 'details';
    $imported = $person?->inChargeElsewhere === true;
    $locked = $person?->legalNameLocked === true;
    $ownLocked = $locked && $ownRecord;
    $legalHint = match (true) {
        $imported => 'Imported',
        $ownLocked => "You can't change your own legal name after your ID check. Another admin can.",
        $locked => $acceptedOn !== null ? 'Accepted by an ID check on '.$acceptedOn.'.' : 'Accepted by an ID check.',
        default => PersonNames::LEGAL_HINT,
    };
    $refusal = $faults->refusalFor($form);
    $fileOnly = $refusal !== null && in_array($refusal->message, array_intersect_key($refusal->fields, [PersonPhotoInput::PHOTO_FIELD => true, PersonPhotoInput::PRIVATE_PHOTO_FIELD => true]), true);
@endphp
<div id="personDetails" data-mh-part>
    <form id="{{ ShowPerson::FORM_ID }}" class="mh-record__form" method="post" action="{{ $new ? route('admin.people.store') : route('admin.people.change', ['personId' => $person->id, ...$fromList]) }}"
          enctype="multipart/form-data" data-mh-file-not-arrived="{{ app(\App\Support\Kit\FileUploads::class)->notArrived() }}" @if ($new) data-mh-page @else data-mh-target="{{ ShowPerson::DETAILS }}"@endif data-testid="personForm">
        @csrf
        @foreach ($new ? [] : ($fromList ?? []) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        @if ($new)
            <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @else
            <x-record-tag :etag="$etag" />
            @method('PATCH')
        @endif
        @if ($refusal !== null && ! $fileOnly)
            <div class="mh-record__refusal" data-testid="detailsRefused"><x-refusal :refusal="$refusal" /></div>
        @endif
        @if (! $new && $othersSaved)
            <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
        @endif
        <x-record-section :id="PersonSections::DETAILS" title="Details" testid="sectionDetails">
            <x-card title="Who they are" id="whoTheyAreTitle" testid="details" :level="3">
                @if ($new)
                    <x-field :form="$form" :faults="$faults" field="legalName" :label="PersonNames::LEGAL_LABEL" required width="long" :hint="PersonNames::LEGAL_HINT" testid="legalName" autocomplete="name" :maxlength="PersonNames::MAX_LENGTH" :no-permission="$saveWhyOff !== null" />
                    <x-field :form="$form" :faults="$faults" field="displayName" :label="PersonNames::DISPLAY_LABEL" width="long" :hint="PersonNames::DISPLAY_HINT_NEW" testid="displayName" autocomplete="off" :maxlength="PersonNames::MAX_LENGTH" :no-permission="$saveWhyOff !== null" />
                    <x-field :form="$form" :faults="$faults" field="dateOfBirth" label="Date of birth" type="date" width="short" :hint="CreatePerson::BIRTH_HINT" testid="dateOfBirth" autocomplete="off" :no-permission="$saveWhyOff !== null" data-mh-birth-date />
                    @if ($ownFields instanceof \App\Support\Api\ShownRefusal)
                        <x-refusal :refusal="$ownFields" />
                    @else
                        @foreach ($ownFields as $own)
                            @foreach (\App\Support\Admin\ProfileFieldInput::hidden(PersonInput::DRAWN.'['.PersonInput::PROFILE_FIELDS.']['.$own['field']->key.']', \App\Support\Admin\ProfileFieldInput::typeOf($own['field']->type), null) as $drawnName => $drawnValue)
                                <input type="hidden" name="{{ $drawnName }}" value="{{ $drawnValue }}">
                            @endforeach
                            @include('admin.shared.profileFieldInput', ['form' => $form, 'field' => PersonInput::PROFILE_FIELDS.'.'.$own['field']->key, 'name' => PersonInput::PROFILE_FIELDS.'['.$own['field']->key.']', 'definition' => $own['field'], 'value' => null, 'noPermission' => $ownFieldsWhyOff !== null, 'sized' => true])
                        @endforeach
                    @endif
                @else
                @if ($person->legalName !== null)
                    @if (! $imported)
                        <input type="hidden" name="{{ PersonInput::DRAWN }}[legalName]" value="{{ $person->legalName }}">
                    @endif
                    <x-field form="details" :faults="$faults" field="legalName" :label="PersonNames::LEGAL_LABEL" width="long" :value="$person->legalName" :required="$mayCorrectName && ! $imported && ! $ownLocked" :hint="$legalHint" testid="legalName" autocomplete="name" :maxlength="PersonNames::MAX_LENGTH" :disabled="$imported || $ownLocked" :no-permission="! $mayCorrectName" />
                    @if ($locked && ! $imported && ! $ownLocked)
                        <x-field form="details" :faults="$faults" field="reason" label="Reason" value="" hint="Say why the legal name changes." testid="reason" autocomplete="off" :maxlength="PersonNames::REASON_MAX_LENGTH" :no-permission="! $mayCorrectName" />
                    @endif
                @endif
                <input type="hidden" name="{{ PersonInput::DRAWN }}[displayName]" value="{{ $person->displayName }}">
                <x-field form="details" :faults="$faults" field="displayName" :label="PersonNames::DISPLAY_LABEL" width="long" :value="$person->displayName" :required="$mayChangeName" :hint="PersonNames::DISPLAY_HINT_CHANGE" testid="displayName" autocomplete="off" :maxlength="PersonNames::MAX_LENGTH" :no-permission="! $mayChangeName" />
                @if ($birthShown)
                    @if (! $imported)
                        <input type="hidden" name="{{ PersonInput::DRAWN }}[dateOfBirth]" value="{{ $person->dateOfBirth ?? '' }}">
                    @endif
                    <x-field form="details" :faults="$faults" field="dateOfBirth" label="Date of birth" type="date" width="short" :value="$person->dateOfBirth ?? ''" :hint="$imported ? 'Imported' : ($ownRecord ? 'You can\'t change your own date of birth. Another admin can.' : null)" autocomplete="off" :disabled="$imported || $ownRecord" :no-permission="! $mayCorrectBirth || ! $mayChangeName" />
                @endif
                @if ($ownFields instanceof \App\Support\Api\ShownRefusal)
                    <x-refusal :refusal="$ownFields" />
                @elseif ($ownFields !== [])
                    <p class="form-hint mb-3" data-testid="ownFieldsHint">Leave a field empty to clear it.</p>
                    @foreach ($ownFields as $own)
                        @foreach (\App\Support\Admin\ProfileFieldInput::hidden(PersonInput::DRAWN.'['.PersonInput::PROFILE_FIELDS.']['.$own['field']->key.']', \App\Support\Admin\ProfileFieldInput::typeOf($own['field']->type), $own['value']) as $drawnName => $drawnValue)
                            <input type="hidden" name="{{ $drawnName }}" value="{{ $drawnValue }}">
                        @endforeach
                        @include('admin.shared.profileFieldInput', ['form' => 'details', 'field' => PersonInput::PROFILE_FIELDS.'.'.$own['field']->key, 'name' => PersonInput::PROFILE_FIELDS.'['.$own['field']->key.']', 'definition' => $own['field'], 'value' => $own['value'], 'noPermission' => ! $mayChangeContact, 'sized' => true])
                    @endforeach
                @endif
                @if ($person->createdAt !== null)
                    <dl class="row mb-0 mt-3 text-secondary" data-testid="personDates">
                        <dt class="col-5">Created</dt><dd class="col-7"><x-moment :at="$person->createdAt" /></dd>
                        <dt class="col-5">Last updated</dt><dd class="col-7 mb-0"><x-moment :at="$person->updatedAt" /></dd>
                    </dl>
                @endif
                @endif
            </x-card>
            @if ($new)
                @include('admin.people.detailsFields', ['noPermission' => $saveWhyOff !== null])
                @include('admin.people.noteCard', ['noteForm' => $form, 'note' => null, 'noteDrawn' => '', 'noteTag' => '', 'mayReadNote' => true, 'mayEditNote' => $noteWhyOff === null])
                @include('admin.people.newGuardianCard')
                <x-slot:side>
                    @include('admin.people.newPersonSide')
                </x-slot:side>
            @else
                @if ($person->contactPoints !== null)
                    @include('admin.people.detailsFields', ['form' => 'details', 'imported' => $imported, 'drawn' => $mayChangeContact, 'noPermission' => ! $mayChangeContact, 'confirmation' => true])
                @endif
                @include('admin.people.noteCard')
                <x-slot:side>
                    @include('admin.people.photoFields')
                </x-slot:side>
            @endif
        </x-record-section>
    </form>
</div>
