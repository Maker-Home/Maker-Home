{{--
    The session's form's "Post to": a tick for each place, by its name, with the line that it is posted when the
    session is published (EVT-38, EVT-15). $listingChoices is what it draws: the places with their defaults, a
    line for a person who may not read the places, the line that leads to the first session of a run for a
    repeat, the refusal of the places, or the line that none is set up; $form the form's name, whose refusal
    brings back what was ticked; $drawn the ticks as drawn, so the edit form sends only a change;
    $rangeShownWhen and $rangeCurrent, on the edit form of a run's first session, the choice of which sessions
    its change takes, the ticks drawn disabled with "Set on the first session of the run" while another choice
    than This session is; $typedKept false where the refusal kept nothing typed, when the ticks are drawn as the
    session has them. Where the form may make a session of either type, its program not chosen yet, a tick is
    drawn for each place under each type, since the server reads the one of the program's type.
--}}
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Http\Controllers\Admin\Sessions\Listings\ListingChoices')
@use('App\Support\Admin\Sessions\ListingWords')
@use('App\Support\Api\ShownRefusal')
@php
    $rangeShownWhen ??= null;
    $rangeCurrent ??= null;
    $refused = $faults->form === $form && ($typedKept ?? true);
    $field = ListingChoices::FIELD;
    $types = $listingChoices->types;
    $several = count($types) > 1;
    $typeWords = [ListingChoices::EVENT_TYPE => 'For an event', ListingChoices::CLASS_TYPE => 'For a class'];
@endphp
<fieldset class="mb-3" data-testid="listingChoices">
    <legend class="form-label">{{ ListingWords::POST_TO }}</legend>
    @if (! $listingChoices->seen)
        <p class="form-hint mt-0" data-testid="listingsNotSeen">{{ ListingWords::CANNOT_SEE }}</p>
    @elseif ($listingChoices->firstOfRunId !== null)
        <p class="mb-0" data-testid="listingsWithFirst"><a href="{{ route('admin.sessions.show', ['sessionId' => $listingChoices->firstOfRunId]) }}">{{ ListingWords::WITH_THE_FIRST }}</a></p>
    @elseif ($listingChoices->refusal !== null)
        <x-refusal :refusal="$listingChoices->refusal" />
    @elseif ($listingChoices->places === [])
        <p class="form-hint mt-0" data-testid="noListingPlace">{{ ListingWords::NO_PLACE }}</p>
    @else
        <p class="form-hint mt-0 mb-2">{{ ListingWords::POSTED_WHEN_PUBLISHED }}</p>
        @if ($rangeShownWhen !== null)
            <x-fits :when="$rangeShownWhen['off']" :current="$rangeCurrent" :title="ListingWords::SET_ON_THE_FIRST" data-testid="listingTicksOff">
                @foreach ($listingChoices->places as $place)
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" disabled @checked($place->posted[$types[0]] ?? false)>
                        <span class="form-check-label">{{ $place->name }}<span class="visually-hidden">, {{ ListingWords::SET_ON_THE_FIRST }}</span></span>
                    </label>
                @endforeach
            </x-fits>
        @endif
        <x-fits :when="$rangeShownWhen['on'] ?? null" :current="$rangeCurrent">
        @foreach ($types as $type)
            <div data-testid="listingTicks-{{ $type }}">
                @if ($several)
                    <p class="form-hint mt-0 mb-1">{{ $typeWords[$type] }}</p>
                @endif
                @foreach ($listingChoices->places as $place)
                    <input type="hidden" name="{{ $field }}[{{ $place->id }}][shown][{{ $type }}]" value="1">
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" name="{{ $field }}[{{ $place->id }}][posted][{{ $type }}]" value="1" data-testid="listingTick" @checked($refused ? old($field.'.'.$place->id.'.posted.'.$type) === '1' : ($place->posted[$type] ?? false))>
                        <span class="form-check-label">{{ $place->name }}</span>
                    </label>
                @endforeach
            </div>
        @endforeach
        </x-fits>
        @foreach ($listingChoices->places as $place)
            @if ($place->defaults !== null)
                <input type="hidden" name="{{ $field }}[{{ $place->id }}][default][{{ ListingChoices::CLASS_TYPE }}]" value="{{ $place->defaults->class ? '1' : '0' }}">
                <input type="hidden" name="{{ $field }}[{{ $place->id }}][default][{{ ListingChoices::EVENT_TYPE }}]" value="{{ $place->defaults->event ? '1' : '0' }}">
            @endif
            @if ($drawn && ! $several)
                <input type="hidden" name="{{ $field }}[{{ $place->id }}][drawn]" value="{{ ($place->posted[$types[0]] ?? false) ? '1' : '0' }}">
            @endif
        @endforeach
    @endif
</fieldset>
