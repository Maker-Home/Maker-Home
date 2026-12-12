{{--
    Add an instructor to an event with no course (App\Http\Controllers\Admin\Events\FindEventInstructor).
    The box is the kit's combobox, Name or email address, whose source is this page: as a person types it
    asks the page by POST and shows the rows it draws under the box. Each person found ($found, a page of
    listPeople, null before a search) is a row with their name, their email address where the API answers
    it, so two people of one name are told apart, and Add, a button of the one form above the box that
    names them as an instructor and goes back to the event's page, carrying the event's version tag ($etag)
    as the search that drew the rows read it, drawn with the rows and naming the form by its id, as a row's
    button does, so both work wherever the rows stand. A
    refused search is drawn in place of the rows, in the server's words. The event's page opens it in a
    modal that stays open while a search, or a page of the people found, is drawn in it
    (data-mh-modal-stays); Add closes it and redraws the instructors on the page under it. With script off
    each search is a page of its own, Search draws the rows under the box with their pages, Cancel leads
    back to the event, and every part works. For an event of a run ($ranges, as the read answered it), the
    form first asks which events take the person (admin/events/rangeChoice.blade.php, EVT-15); each
    person's button alone carries the count, "Add" or "Add to 4 events", following the choice (<x-fits>):
    rows drawn by a search are drawn for This event, and the script reads them against the choice made. The button
    sends the person, and the choice, which always has one chosen, sends the range: This event is offered
    and chosen on an event that is over too, since a change of instructors acts on it.
--}}
@use('App\ApiClient\EventRange')
@use('App\Http\Controllers\Admin\Courses\ChangeCourse')
@use('App\Http\Controllers\Admin\Events\AddEventInstructor')
@use('App\Http\Controllers\Admin\Events\EventInstructorCard')
@use('App\Http\Controllers\Admin\Events\FindEventInstructor')
@use('App\Support\Search\TypedWords')
@php
    $kept = ChangeCourse::listOf(request());
    $rangeCounts = $ranges === null ? [] : array_filter([EventRange::ThisAndFollowing->value => $ranges->thisAndFollowing, EventRange::AllEvents->value => $ranges->allEvents], static fn ($count): bool => $count !== null && $count->events > 0);
    $rangeNow = $ranges === null ? null : \App\Support\Admin\Events\EventDetailsDrawn::rangeChosen(request(), $ranges, $faults ?? new \App\Support\Admin\FormFaults(), EventInstructorCard::FORM.'Find', true);
@endphp
<x-layouts.admin :title="FindEventInstructor::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ FindEventInstructor::TITLE }}" data-mh-modal-title-id="findEventInstructorTitle" aria-labelledby="findEventInstructorTitle" data-testid="findInstructorBody">
        <x-notices />
        <x-modal-header :title="FindEventInstructor::TITLE" id="findEventInstructorTitle" />
        <form method="post" action="{{ route('admin.events.instructors.add', ['eventId' => $eventId, ...$kept]) }}" id="instructorAdd" class="m-0" data-mh-page data-testid="foundForm">
            @csrf
            @if ($ranges !== null)
                @include('admin.events.rangeChoice', ['form' => EventInstructorCard::FORM.'Find', 'ranges' => $ranges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => true])
            @endif
        </form>
        <x-combobox :source="route('admin.events.instructors.find', ['eventId' => $eventId, ...$kept])" label="Name or email address" :words="$words" operation="listPeople" id="find" testid="findPerson">
            @foreach ($kept as $keptField => $keptValue)
                <input type="hidden" name="{{ $keptField }}" value="{{ $keptValue }}">
            @endforeach
        </x-combobox>
        <div id="findResults" data-mh-part>
            @if ($found !== null || $refusal !== null)
                <x-combobox.rows :words="$words" :refusal="$refusal" :more="$found?->nextCursor !== null" testid="found">
                    @if (($found->items ?? []) !== [])
                        <x-record-tag form="instructorAdd" :etag="\App\Support\Admin\RecordTags::forForm(request(), EventInstructorCard::FORM, $etag)" />
                    @endif
                    @foreach ($found->items ?? [] as $person)
                        <x-combobox.row :id="$person->id" :name="$person->displayName" :detail="$person->email" person :photo-url="$person->photoUrl" :href="false" testid="foundPerson">
                            <x-button small form="instructorAdd" :name="AddEventInstructor::PERSON" :value="$person->id" :of="$person->displayName" testid="addThisInstructor" :shown-when="$ranges === null ? null : 'range:'.EventRange::ThisEvent->value" :current="$rangeNow">Add</x-button>
                            @foreach ($rangeCounts as $range => $rangeCount)
                                <x-button small form="instructorAdd" :name="AddEventInstructor::PERSON" :value="$person->id" :of="$person->displayName" :testid="'addThisInstructor-'.$range" :shown-when="'range:'.$range" :current="$rangeNow">Add to {{ $rangeCount->events === 1 ? '1 event' : $rangeCount->events.' events' }}</x-button>
                            @endforeach
                        </x-combobox.row>
                    @endforeach
                    @if ($found !== null)
                        <x-slot:pager><x-pager target="findResults" :list="$found" :cursor="$found->nextCursor" :name="FindEventInstructor::CURSOR" :filters="[TypedWords::FIELD]" label="Pages of the people found" /></x-slot:pager>
                    @endif
                </x-combobox.rows>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="route('admin.events.show', ['eventId' => $eventId, ...$kept])" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
