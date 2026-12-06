{{--
    Add an instructor to an event with no course (App\Http\Controllers\Admin\Events\FindEventInstructor):
    the search, then each person found by name, with the email address under it where the API answers
    it, so two people of one name are told apart, and Add, a form that names them as an instructor and
    goes back to the event's page, carrying the event's version tag ($etag) as the page read it. The event's page opens it in a modal that stays open while a search, or
    a page of the people found, is drawn in it (data-mh-modal-stays); Add closes it and redraws the
    instructors on the page under it. With script off each search is a page of its own, Cancel leads back
    to the event, and every part works. For an event of a run ($ranges, as the read answered it), the people
    found are one form that first asks which events take the person (admin/events/rangeChoice.blade.php,
    EVT-15); each person's button alone carries the count, "Add" or "Save 4 events", following the choice.
    The button sends the person, and the choice, which always has one chosen, sends the range: This event is
    offered and chosen on an event that is over too, since a change of instructors acts on it.
--}}
@use('App\ApiClient\EventRange')
@use('App\Http\Controllers\Admin\Events\AddEventInstructor')
@use('App\Http\Controllers\Admin\Events\FindEventInstructor')
<x-layouts.admin :title="FindEventInstructor::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ FindEventInstructor::TITLE }}" data-mh-modal-title-id="findEventInstructorTitle" aria-labelledby="findEventInstructorTitle" data-testid="findInstructorBody">
        <x-notices />
        <x-modal-header :title="FindEventInstructor::TITLE" id="findEventInstructorTitle" />
        <x-card title="Find a person" id="findTitle" class="mb-3">
            <form method="get" action="{{ route('admin.events.instructors.find', ['eventId' => $eventId]) }}" role="search" aria-label="Find a person" data-mh-target="findResults">
                @foreach (\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request()) as $keptField => $keptValue)
                    <input type="hidden" name="{{ $keptField }}" value="{{ $keptValue }}">
                @endforeach
                <x-field field="find" :name="FindEventInstructor::FIND" id="find" label="Name or email address" type="search" width="long" :value="$find ?? ''" autocomplete="off">
                    <x-slot:suffix><x-button variant="primary">Search</x-button></x-slot:suffix>
                </x-field>
            </form>
        </x-card>
        <div id="findResults" data-mh-part>
            @if ($refusal !== null)
                <x-refusal :refusal="$refusal" />
            @endif
            @if ($found !== null)
                <x-card title="Results" id="foundTitle" part="foundList" testid="found" flush>
                    @if ($found->items === [])
                        <x-empty icon="user">No results.</x-empty>
                    @elseif ($ranges !== null)
                        @php
                            $rangeCounts = array_filter([EventRange::ThisAndFollowing->value => $ranges->thisAndFollowing, EventRange::AllEvents->value => $ranges->allEvents], static fn ($count): bool => $count !== null && $count->events > 0);
                        @endphp
                        <form method="post" action="{{ route('admin.events.instructors.add', ['eventId' => $eventId, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())]) }}" class="m-0" data-mh-page data-testid="foundForm">
                            @csrf
                            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Events\EventInstructorCard::FORM, $etag)" />
                            <div class="card-body pb-0">
                                @include('admin.events.rangeChoice', ['form' => \App\Http\Controllers\Admin\Events\EventInstructorCard::FORM.'Find', 'ranges' => $ranges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => true])
                            </div>
                            <ul class="list-group list-group-flush">
                                @foreach ($found->items as $person)
                                    <li class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="foundPerson">
                                        <span class="me-auto">
                                            <x-person-link :id="$person->id" :name="$person->displayName" :photo-url="$person->photoUrl" size="md" :href="false" />
                                            @if (is_string($person->email))
                                                <span class="text-secondary d-block">{{ $person->email }}</span>
                                            @endif
                                        </span>
                                        <x-button small :name="AddEventInstructor::PERSON" :value="$person->id" :of="$person->displayName" testid="addThisInstructor" data-mh-shown-when="range:{{ EventRange::ThisEvent->value }}">Add</x-button>
                                        @foreach ($rangeCounts as $range => $rangeCount)
                                            <x-button small :name="AddEventInstructor::PERSON" :value="$person->id" :of="$person->displayName" :testid="'addThisInstructor-'.$range" data-mh-shown-when="range:{{ $range }}">Add to {{ $rangeCount->events === 1 ? '1 event' : $rangeCount->events.' events' }}</x-button>
                                        @endforeach
                                    </li>
                                @endforeach
                            </ul>
                        </form>
                    @else
                        <ul class="list-group list-group-flush">
                            @foreach ($found->items as $person)
                                <li class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="foundPerson">
                                    <span class="me-auto">
                                        <x-person-link :id="$person->id" :name="$person->displayName" :photo-url="$person->photoUrl" size="md" :href="false" />
                                        @if (is_string($person->email))
                                            <span class="text-secondary d-block">{{ $person->email }}</span>
                                        @endif
                                    </span>
                                    <form method="post" action="{{ route('admin.events.instructors.add', ['eventId' => $eventId, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())]) }}" class="m-0" data-mh-page>
                                        @csrf
                                        <input type="hidden" name="{{ AddEventInstructor::PERSON }}" value="{{ $person->id }}">
                                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Events\EventInstructorCard::FORM, $etag)" />
                                        <x-button small :of="$person->displayName" testid="addThisInstructor">Add</x-button>
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <x-admin.pager target="foundList" :list="$found" :cursor="$found->nextCursor" :name="FindEventInstructor::CURSOR" :filters="[FindEventInstructor::FIND]" label="Pages of the people found" :footer="true" />
                </x-card>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="route('admin.events.show', ['eventId' => $eventId, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())])" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
