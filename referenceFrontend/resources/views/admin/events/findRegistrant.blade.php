{{--
    Finding the person an admin registers for an event (App\Http\Controllers\Admin\Events\FindRegistrant):
    each found by name, with the email address beside it where the API answers it, so two people of one
    name are told apart. A person found opens the form that registers them, in a modal, and it is a page
    of its own with script off.
--}}
<x-layouts.admin title="Add a person" width="reading">
    <x-page-header title="Add a person" :back="route('admin.events.show', ['eventId' => $eventId])" back-label="The event">
        Find the person first.
    </x-page-header>
    <x-card title="Find the person" id="findTitle" class="mb-3">
        <form method="get" action="{{ route('admin.events.registrations.people', ['eventId' => $eventId]) }}" role="search">
            <label class="form-label" for="search">Name or email address</label>
            <div class="input-group">
                <input type="search" class="form-control" id="search" name="search" value="{{ $search ?? '' }}" minlength="2" maxlength="100" aria-describedby="searchHint">
                <button type="submit" class="btn btn-primary">Find</button>
            </div>
            <div class="form-hint" id="searchHint">At least 2 letters.</div>
        </form>
    </x-card>
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @endif
    @if ($people !== null)
        <x-card title="Found" id="foundTitle" part="foundList" testid="peopleFound" flush>
            @if ($people->items === [])
                <x-empty icon="user">No results.</x-empty>
            @else
                <div class="list-group list-group-flush">
                    @foreach ($people->items as $person)
                        <a class="list-group-item list-group-item-action" href="{{ route('admin.events.registrations.new', ['eventId' => $eventId, 'personId' => $person->id]) }}" data-mh-modal data-mh-page data-testid="personFound">
                            {{ $person->displayName }}
                            @if ($person->email !== null)
                                <span class="text-secondary d-block">{{ $person->email }}</span>
                            @endif
                        </a>
                    @endforeach
                </div>
            @endif
            <x-admin.pager target="foundList" :cursor="$people->nextCursor" label="Pages of the people found" :footer="true" />
        </x-card>
    @endif
</x-layouts.admin>
