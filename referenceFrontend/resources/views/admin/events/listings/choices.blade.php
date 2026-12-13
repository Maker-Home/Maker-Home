{{--
    The event's form's "Post to" (App\Http\Controllers\Admin\Events\Listings\ListingChoices, EVT-38): a
    tick for each place, by its name, with the line that it is posted when the event is published.
    $listingChoices is what it draws (ListingFieldset): for a person who may not read the places a line that
    says so; for a repeat the line that leads to the first event of its run; the refusal of the places; or
    the line that none is set up. $form is the form's name, whose refusal brings back what was ticked.

    Where the form may make either type of event, a tick is drawn for each place for each type, the
    general event's shown while no course is chosen and the class's while one is (<x-fits>, by $courseNow,
    the course the form is drawn with; $courses are the courses offered, and $leftGeneral says the choice
    left as in the event it starts from is a general event). Each is drawn under the type it is for, and
    the server reads the one of the type sent. Beside each place stand its defaults as
    drawn, and, where $drawn, the tick as drawn, so the edit form sends only a change.

    Where $rangeShownWhen is given, with $rangeCurrent the choice the form is drawn with, the edit form of a run's first event asks which events its change
    takes (admin/events/rangeChoice.blade.php, EVT-15): the ticks are drawn as they are while This event is
    chosen, and drawn again disabled, with "Set on the first event of the run" as their title and as words
    a screen reader reads, while another choice is, since where a run is posted is set for that event alone.
    After a refusal of the form the ticks are drawn as sent, unless $typedKept is false, where the refusal
    kept nothing typed and they are drawn as the event has them.
--}}
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Http\Controllers\Admin\Events\Listings\ListingChoices')
@use('App\Support\Admin\Events\ListingWords')
@use('App\Support\Api\ShownRefusal')
@php
    $rangeShownWhen ??= null;
    $rangeCurrent ??= null;
    $courseNow ??= null;
    $refused = $faults->form === $form && ($typedKept ?? true);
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
            <x-fits :data-testid="'listingTicks-'.$type" :when="$several ? $when[$type] : null" :current="$courseNow">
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
            </x-fits>
        @endforeach
        </x-fits>
        @foreach ($listingChoices->places as $place)
            @if ($place->defaults !== null)
                <input type="hidden" name="{{ $field }}[{{ $place->id }}][default][{{ ListingChoices::CLASS_TYPE }}]" value="{{ $place->defaults->class ? '1' : '0' }}">
                <input type="hidden" name="{{ $field }}[{{ $place->id }}][default][{{ ListingChoices::GENERAL_TYPE }}]" value="{{ $place->defaults->generalEvent ? '1' : '0' }}">
            @endif
            @if ($drawn && ! $several)
                <input type="hidden" name="{{ $field }}[{{ $place->id }}][drawn]" value="{{ ($place->posted[$types[0]] ?? false) ? '1' : '0' }}">
            @endif
        @endforeach
    @endif
</fieldset>
