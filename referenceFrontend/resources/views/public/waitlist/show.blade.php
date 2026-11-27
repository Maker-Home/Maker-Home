{{--
    The page a waiting list's link opens (App\Http\Controllers\Public\Waitlist\ShowWaitlistPlace): the
    event's title with a link to its page, how many seats the place is for, and where it stands in the
    server's words. Offered, "Take the seat" with the name the server asks and the date of birth where the
    event asks it, and where the place waits in the event's own list at an event with several pricing levels,
    a choice of level for each seat ($levelEvent, $levelPeople, public/events/levelChoice.blade.php): it goes on to the purchase's own pages and the checkout, so it is a page of its own
    (data-mh-page), with the ways to pay offered for the seat where there is more than one ($payChoice,
    <x-pay-with>); where public checkout asks a check of a seat with a price, its form draws the check
    (<x-challenge>) and the button is disabled until it answers. "No thanks", or "Leave the list", behind the kit's "are you sure" box, acts in place:
    it draws the place's part again (ShowWaitlistPlace::PART), with what was done as the notice. An ended
    place has nothing to press. Where the browser holds no token for the place, or the link has stopped,
    it says the link no longer works.
--}}
@use('App\Http\Controllers\Public\Events\WaitlistWords')
@use('App\Http\Controllers\Public\Waitlist\ShowWaitlistPlace')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.public :title="ShowWaitlistPlace::TITLE" width="reading" :site-name="$organizationName">
    <x-page-header :title="ShowWaitlistPlace::TITLE" />
    @if ($entry === null)
        <x-card title="Open the link again" id="waitlistOpenAgainTitle" testid="waitlistOpenAgain">
            @if ($readRefusal !== null)
                <x-refusal :refusal="$readRefusal" />
            @endif
            <p>{{ ShowWaitlistPlace::NOT_WORKING }}</p>
            <x-button variant="primary" :href="route('events')">See upcoming events</x-button>
        </x-card>
    @else
        @php($refused = $faults->refusalFor(ShowWaitlistPlace::FORM))
        <x-card :title="$entry->eventTitle" id="waitlistPlaceTitle" testid="waitlistPlace" part="waitlistPlace"
                :href="route('events.event', ['eventId' => $entry->eventId])" more="See the event">
            @if ($refused !== null)
                <div data-testid="waitlistRefused"><x-refusal :refusal="$refused" notice /></div>
            @endif
            <p data-testid="waitlistSeats">{{ $seats }}</p>
            <p data-testid="waitlistState">{{ $stateWords }}</p>
            @if ($offered)
                <form method="post" action="{{ route('waitlistLinks.take', ['eventWaitlistEntryId' => $entry->id]) }}" class="mb-3" data-mh-page data-testid="waitlistTake">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $takeKey }}">
                    @foreach (array_filter(['name' => ['Your name', 'text', 'name'], 'dateOfBirth' => $asksDateOfBirth ? ['Your date of birth', 'date', 'bday'] : null]) as $field => [$label, $type, $autocomplete])
                        @php($fault = $faults->fieldFor(ShowWaitlistPlace::FORM, $field))
                        @php($entered = old($field, ''))
                        <div class="mb-3">
                            <label class="form-label" for="waitlistTake-{{ $field }}">{{ $label }}</label>
                            <input type="{{ $type }}" @class(['form-control', 'is-invalid' => $fault !== null]) id="waitlistTake-{{ $field }}" name="{{ $field }}"
                                   value="{{ is_scalar($entered) ? $entered : '' }}" autocomplete="{{ $autocomplete }}"
                                   @if ($fault !== null) aria-invalid="true" aria-describedby="waitlistTake-{{ $field }}-error" @endif>
                            @if ($fault !== null)
                                <div class="invalid-feedback" id="waitlistTake-{{ $field }}-error">{{ $fault }}</div>
                            @endif
                        </div>
                    @endforeach
                    @if ($levelEvent !== null)
                        @include('public.events.levelChoice', ['event' => $levelEvent, 'people' => $levelPeople, 'idPrefix' => 'waitlistTakeLevel'])
                    @endif
                    <x-pay-with :choice="$payChoice" />
                    @if ($challenge !== null)
                        <x-challenge :challenge="$challenge" />
                    @endif
                    <x-button variant="primary" class="w-100" :disabled="$challenge !== null" :data-mh-challenge-pay="$challenge !== null">{{ WaitlistWords::TAKE }}</x-button>
                </form>
            @endif
            @if ($leave !== null)
                <x-confirm-action id="waitlistLeave" testid="waitlistLeave" :label="$leave" :title="ShowWaitlistPlace::LEAVE_TITLE"
                                  :confirm="$leave" :keep-label="ShowWaitlistPlace::KEEP" tone="secondary" method="delete" level="3" :target="\App\Http\Controllers\Public\Waitlist\ShowWaitlistPlace::PART"
                                  :action="route('waitlistLinks.leave', ['eventWaitlistEntryId' => $entry->id])"
                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowWaitlistPlace::FORM, $entry->etag)">
                    @if ($offered)
                        <p class="mb-0" data-testid="waitlistPassesOn">{{ ShowWaitlistPlace::PASSES_ON }}</p>
                    @endif
                </x-confirm-action>
            @endif
        </x-card>
    @endif
</x-layouts.public>
