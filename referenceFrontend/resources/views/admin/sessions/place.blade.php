{{--
    A session's place, as the session's page and a new session's ask it: in areas, online with its link, or a
    line of words for a place that is no area of the organization's, with only the one fact the type takes
    (EVT-25, EVT-29). $form is the form's name; $values the value of each field as drawn (`place.type`,
    `place.onlineLink`, `place.words`); $areas the areas the API gave, or their refusal, which is said here;
    $leftLabel, where not null, a first choice that sends no place, and with null a place must be chosen;
    $placeTyped false draws the place from $values even after a refusal, since what was typed was not kept or
    was saved, and true, as where not given, draws what was typed. A session in areas names them under its
    times.
--}}
@use('App\ApiClient\SessionPlaceType')
@use('App\Support\Api\ShownRefusal')
@php
    $placeFaults = ($placeTyped ?? true) ? $faults : new \App\Support\Admin\FormFaults();
    $refused = $placeFaults->form === $form;
    $type = $refused ? (is_string(old('place.type')) ? old('place.type') : '') : ($values['place.type'] ?? '');
    $types = [SessionPlaceType::Area->value => 'An area', SessionPlaceType::Online->value => 'Online', SessionPlaceType::Elsewhere->value => 'Somewhere else'];
    if ($leftLabel !== null) {
        $types = ['' => $leftLabel, ...$types];
    }
    // The choice the parts below are drawn by (<x-fits>): none where the one it stands at is not offered.
    $typeNow = isset($types[$type]) ? $type : null;
@endphp
<x-choices class="mb-3" name="place[type]" :id="$form.'-placeType'" label="Location" :value="$type" :choices="$types" :error="$placeFaults->fieldFor($form, 'place.type')"
           hint="A session in an area books the areas named under its times. Online and somewhere else book no area." />
<x-fits :when="'place[type]:'.SessionPlaceType::Area->value" :current="$typeNow">
    @if ($areas instanceof ShownRefusal)
        <div class="mb-3"><x-refusal :refusal="$areas" /></div>
    @elseif ($areas === [])
        <p class="form-hint mb-3" data-testid="noAreas">No area is set up yet. An admin who manages areas adds one first.</p>
    @endif
</x-fits>
<x-fits :when="'place[type]:'.SessionPlaceType::Online->value" :current="$typeNow">
    <x-field :form="$form" :faults="$placeFaults" field="place.onlineLink" label="The link people join by" type="url" width="long" :value="$values['place.onlineLink'] ?? ''" hint="Only admins see it here." />
</x-fits>
<x-fits :when="'place[type]:'.SessionPlaceType::Elsewhere->value" :current="$typeNow">
    <x-field :form="$form" :faults="$placeFaults" field="place.words" label="Location, in a few words" width="long" :value="$values['place.words'] ?? ''" hint="One line, for a place that is not one of the areas, such as the venue of a fair." />
</x-fits>
