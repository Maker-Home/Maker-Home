{{--
    More about you, a card of the Details section of one's own profile, which is its form (portal.profile.form,
    docs/design.md MEM-13), after Name and contact and Emergency contact, saved by the head's one Save
    (App\Http\Controllers\Portal\Profile\UpdateProfile). One input for each field the organization
    defines that the person may set for themselves ($moreFields), by the field's type
    (admin.shared.profileFieldInput), named as the organization names it, starting from the value on
    record ($moreValues) or after a refusal from what was sent, each marked where the refusal names it, with
    the value it was drawn with carried under DetailsInput::DRAWN, so a Save that changed none of them sends
    none. A refusal of the fields is said above them in the server's words. Where the list of fields was
    refused ($moreRefused) the card says so and holds no field; where the organization defines none the card
    is not drawn, and the form sends nothing of it.
--}}
@use('App\Http\Controllers\Portal\Profile\DetailsInput')
@use('App\Http\Controllers\Portal\Profile\UpdateProfile')
@use('App\Support\Admin\ProfileFieldInput')
@php
    $moreFault = $faults->fieldFor($form, UpdateProfile::VALUES_FIELD);
@endphp
@if ($moreFields !== [] || $moreRefused !== null)
    <x-card :title="UpdateProfile::MORE_ABOUT_YOU" id="moreTitle" testid="moreGroup" :level="3">
        @if ($moreRefused !== null)
            <x-refusal :refusal="$moreRefused" />
        @else
            <p class="form-hint">Leave a field empty to clear it.</p>
            @if ($moreFault !== null)
                <div class="invalid-feedback d-block mb-3" id="details-values-error" data-testid="moreNotSaved">{{ $moreFault }}</div>
            @endif
            @foreach ($moreFields as $field)
                @foreach (ProfileFieldInput::hidden(DetailsInput::DRAWN.'['.UpdateProfile::VALUES_FIELD.']['.$field->key.']', ProfileFieldInput::typeOf($field->type), $moreValues[$field->key] ?? null) as $drawnName => $drawnValue)
                    <input type="hidden" name="{{ $drawnName }}" value="{{ $drawnValue }}">
                @endforeach
                @include('admin.shared.profileFieldInput', [
                    'field' => UpdateProfile::VALUES_FIELD.'.'.$field->key,
                    'name' => UpdateProfile::VALUES_FIELD.'['.$field->key.']',
                    'definition' => $field,
                    'value' => $moreValues[$field->key] ?? null,
                ])
            @endforeach
        @endif
    </x-card>
@endif
