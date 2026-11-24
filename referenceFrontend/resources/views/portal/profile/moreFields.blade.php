{{--
    More about you on the form of one's own details (portal.profile.edit, docs/design.md MEM-13), under a
    heading of its own after the details' groups and before the photo, saved by the form's one Save
    (App\Http\Controllers\Portal\Profile\UpdateProfile). One input for each field the organization
    defines that the person may set for themselves ($moreFields), by the field's type
    (admin.shared.profileFieldInput), named as the organization names it, starting from the value on
    record ($moreValues) or after a refusal from what was sent, each marked where the refusal names it. A refusal of the fields saved after the details is said above them in the server's
    words. Where the list of fields was refused ($moreRefused) the group says so and holds no field; where
    the organization defines none the group is not drawn, and the form sends nothing of it.
--}}
@use('App\Http\Controllers\Portal\Profile\UpdateProfile')
@php
    $moreFault = $faults->fieldFor($form, UpdateProfile::VALUES_FIELD);
@endphp
@if ($moreFields !== [] || $moreRefused !== null)
    <fieldset class="mt-3 mb-0" data-testid="moreGroup">
        <legend class="form-label">{{ UpdateProfile::MORE_ABOUT_YOU }}</legend>
        @if ($moreRefused !== null)
            <x-refusal :refusal="$moreRefused" />
        @else
            <p class="form-hint">Leave a field empty to clear it.</p>
            @if ($moreFault !== null)
                <div class="invalid-feedback d-block mb-3" id="details-values-error" data-testid="moreNotSaved">{{ $moreFault }}</div>
            @endif
            @foreach ($moreFields as $field)
                @include('admin.shared.profileFieldInput', [
                    'field' => UpdateProfile::VALUES_FIELD.'.'.$field->key,
                    'name' => UpdateProfile::VALUES_FIELD.'['.$field->key.']',
                    'definition' => $field,
                    'value' => $moreValues[$field->key] ?? null,
                ])
            @endforeach
        @endif
    </fieldset>
@endif
