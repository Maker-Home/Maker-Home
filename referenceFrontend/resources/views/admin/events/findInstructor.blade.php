{{--
    Add an instructor to an event with no course (App\Http\Controllers\Admin\Events\FindEventInstructor):
    the search, then each person found by name, with the email address under it where the API answers
    it, so two people of one name are told apart, and Add, a form that names them as an instructor and
    goes back to the event's page, so Add is a page of its own. Each search is a page of its own, and every
    part works with script off.
--}}
@use('App\Http\Controllers\Admin\Events\AddEventInstructor')
@use('App\Http\Controllers\Admin\Events\FindEventInstructor')
<x-layouts.admin :title="FindEventInstructor::TITLE" width="reading">
    <x-page-header :title="FindEventInstructor::TITLE" :back="route('admin.events.show', ['eventId' => $eventId])" back-label="The event" />
    <x-card title="Find a person" id="findTitle" class="mb-3">
        <form method="get" action="{{ route('admin.events.instructors.find', ['eventId' => $eventId]) }}" role="search" aria-label="Find a person">
            <label class="form-label" for="find">Name or email address</label>
            <div class="input-group">
                <input type="search" class="form-control" id="find" name="{{ FindEventInstructor::FIND }}" value="{{ $find ?? '' }}" autocomplete="off">
                <button type="submit" class="btn btn-primary">Search</button>
            </div>
        </form>
    </x-card>
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @endif
    @if ($found !== null)
        <x-card title="Results" id="foundTitle" part="foundList" testid="found" flush>
            @if ($found->items === [])
                <x-empty icon="user">No results.</x-empty>
            @else
                <ul class="list-group list-group-flush">
                    @foreach ($found->items as $person)
                        <li class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="foundPerson">
                            <span class="me-auto">
                                {{ $person->displayName }}
                                @if (is_string($person->email))
                                    <span class="text-secondary d-block">{{ $person->email }}</span>
                                @endif
                            </span>
                            <form method="post" action="{{ route('admin.events.instructors.add', ['eventId' => $eventId]) }}" class="m-0" data-mh-page>
                                @csrf
                                <input type="hidden" name="{{ AddEventInstructor::PERSON }}" value="{{ $person->id }}">
                                <button type="submit" class="btn btn-outline-primary btn-sm" data-testid="addThisInstructor">Add<span class="visually-hidden"> {{ $person->displayName }}</span></button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
            <x-admin.pager target="foundList" :cursor="$found->nextCursor" :name="FindEventInstructor::CURSOR" :filters="[FindEventInstructor::FIND]" label="Pages of the people found" :footer="true" />
        </x-card>
    @endif
</x-layouts.admin>
