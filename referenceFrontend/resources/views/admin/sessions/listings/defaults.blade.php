{{--
    The posting defaults (App\Http\Controllers\Admin\Sessions\Listings\ShowListingDefaults, EVT-38), a form's
    own page (<x-modal-page>) opened in the modal over the list of sessions: $places, as listSessionPublishers
    answered them, each by its name with two ticks, Classes and Events, ticked as its defaults
    stand, or as they were sent where the form comes back refused, and beside them the ticks as drawn, so
    only a place changed is saved, and the place's version tag as its row gave it, one for each place
    (App\Support\Admin\RecordTags). The line under the title says what they are for. With no place set up,
    it says so in place of the ticks.
--}}
@use('App\Http\Controllers\Admin\Sessions\Listings\ListingChoices')
@use('App\Http\Controllers\Admin\Sessions\Listings\SetListingDefaults')
@use('App\Support\Admin\Sessions\ListingWords')
@php
    $form = SetListingDefaults::FORM;
    $refused = $faults->form === $form;
    $types = [ListingChoices::CLASS_TYPE => ListingWords::CLASSES, ListingChoices::EVENT_TYPE => ListingWords::GENERAL_EVENTS];
@endphp
<x-layouts.admin :title="ListingWords::DEFAULTS" width="reading">
    <x-modal-page operation="setSessionPublisherDefaults" :title="ListingWords::DEFAULTS" id="listingDefaults" testid="listingDefaultsForm" save="Save" method="put"
                  :back="route('admin.sessions.index')" :action="route('admin.sessions.setPostingDefaults')"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ ListingWords::DEFAULTS_LINE }}</x-slot:line>
        @if ($places === [])
            <p class="text-secondary mb-0" data-testid="noListingPlace">{{ ListingWords::NO_PLACE }}</p>
        @else
            @foreach ($places as $place)
                <fieldset class="mb-3" data-testid="listingDefaults">
                    <legend class="form-label">{{ $place->name }}</legend>
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $place->etag, $place->id)" :of="$place->id" />
                    @foreach ($types as $type => $label)
                        @php
                            $now = $type === ListingChoices::CLASS_TYPE ? $place->defaults->class : $place->defaults->event;
                            $ticked = $refused ? old(SetListingDefaults::FIELD.'.'.$place->id.'.'.$type) === '1' : $now;
                        @endphp
                        <input type="hidden" name="{{ SetListingDefaults::DRAWN }}[{{ $place->id }}][{{ $type }}]" value="{{ $now ? '1' : '0' }}">
                        <label class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" name="{{ SetListingDefaults::FIELD }}[{{ $place->id }}][{{ $type }}]" value="1" data-testid="defaultTick-{{ $type }}" @checked($ticked)>
                            <span class="form-check-label">{{ $label }}</span>
                        </label>
                    @endforeach
                </fieldset>
            @endforeach
        @endif
    </x-modal-page>
</x-layouts.admin>
