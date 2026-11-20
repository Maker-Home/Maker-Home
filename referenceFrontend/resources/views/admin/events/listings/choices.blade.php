{{--
    The event's form's "Post to" (App\Http\Controllers\Admin\Events\Listings\ListingChoices, EVT-38): a
    tick for each place, by its name, with the line that it is posted when the event is published.
    $listingChoices is what it draws (ListingFieldset): for a person who may not read the places a line that
    says so; for a repeat the line that leads to the first event of its run; the refusal of the places; or
    the line that none is set up. $form is the form's name, whose refusal brings back what was ticked.

    Where the form may make either type of event, a tick is drawn for each place for each type, the
    general event's shown while no course is chosen and the class's while one is (data-mh-shown-when, which
    assets/formFits.js reads; $courses are the courses offered, and $leftGeneral says the choice left as
    in the event it starts from is a general event). With script off both are drawn, each under the type
    it is for, and the server reads the one of the type sent. Beside each place stand its defaults as
    drawn, and, where $drawn, the tick as drawn, so the edit form sends only a change.
--}}
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Http\Controllers\Admin\Events\Listings\ListingChoices')
@use('App\Support\Admin\Events\ListingWords')
@use('App\Support\Api\ShownRefusal')
@php
    $refused = $faults->form === $form;
    $field = ListingChoices::FIELD;
    $courseIds = $courses instanceof ShownRefusal ? [] : array_map(static fn ($course): string => (string) $course->id, $courses);
    $types = $listingChoices->types;
    if (count($types) > 1 && $courseIds === []) {
        $types = [ListingChoices::GENERAL_TYPE];
    }
    $several = count($types) > 1;
    $when = [
        ListingChoices::GENERAL_TYPE => 'courseId:'.($leftGeneral ? ' ' : '').EventInput::NO_COURSE,
        ListingChoices::CLASS_TYPE => 'courseId:'.implode(' ', $courseIds),
    ];
    $typeWords = [ListingChoices::GENERAL_TYPE => 'For a general event', ListingChoices::CLASS_TYPE => 'For a class'];
@endphp
<fieldset class="mb-3" data-testid="listingChoices">
    <legend class="form-label">{{ ListingWords::POST_TO }}</legend>
    @if (! $listingChoices->seen)
        <p class="form-hint mt-0" data-testid="listingsNotSeen">{{ ListingWords::CANNOT_SEE }}</p>
    @elseif ($listingChoices->firstOfRunId !== null)
        <p class="mb-0" data-testid="listingsWithFirst"><a href="{{ route('admin.events.show', ['eventId' => $listingChoices->firstOfRunId]) }}">{{ ListingWords::WITH_THE_FIRST }}</a></p>
    @elseif ($listingChoices->refusal !== null)
        <x-refusal :refusal="$listingChoices->refusal" />
    @elseif ($listingChoices->places === [])
        <p class="form-hint mt-0" data-testid="noListingPlace">{{ ListingWords::NO_PLACE }}</p>
    @else
        @foreach ($types as $type)
            <div data-testid="listingTicks-{{ $type }}"@if ($several) data-mh-shown-when="{{ $when[$type] }}"@endif>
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
        @foreach ($listingChoices->places as $place)
            @if ($place->defaults !== null)
                <input type="hidden" name="{{ $field }}[{{ $place->id }}][default][{{ ListingChoices::CLASS_TYPE }}]" value="{{ $place->defaults->class ? '1' : '0' }}">
                <input type="hidden" name="{{ $field }}[{{ $place->id }}][default][{{ ListingChoices::GENERAL_TYPE }}]" value="{{ $place->defaults->generalEvent ? '1' : '0' }}">
            @endif
            @if ($drawn && ! $several)
                <input type="hidden" name="{{ $field }}[{{ $place->id }}][drawn]" value="{{ ($place->posted[$types[0]] ?? false) ? '1' : '0' }}">
            @endif
        @endforeach
        <p class="form-hint mb-0">{{ ListingWords::POSTED_WHEN_PUBLISHED }}</p>
    @endif
</fieldset>
