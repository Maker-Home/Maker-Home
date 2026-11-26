{{--
    Finding the person here a record a run could not place is (App\Http\Controllers\Admin\Imports\FindPersonToLink):
    the record and its import plugin named under the title, and each person found by name, with the email
    address beside it where the API answers it, so two people of one name are told apart. Each leads to
    the confirm that names them; nothing is sent from this page. It is a step of several, so it is a page
    of its own and never a modal.
--}}
<x-layouts.admin title="Link a record" width="reading">
    <x-page-header title="Link a record to a person" :back="route('admin.plugins.runs.show', ['pluginId' => $run->pluginId, 'importRunId' => $run->id])" back-label="The import run">
        <span data-testid="linkRecord">The record <code>{{ $sourceReference }}</code> from {{ $sourceName ?? 'the system you are importing from' }}</span>
    </x-page-header>
    <x-card title="Find the person" id="findTitle" class="mb-3">
        <form method="get" action="{{ route('admin.plugins.runs.findPerson', ['pluginId' => $run->pluginId, 'importRunId' => $run->id]) }}" role="search" data-testid="findPersonForm">
            <input type="hidden" name="sourceReference" value="{{ $sourceReference }}">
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
        <x-card title="Found" id="foundTitle" part="foundList" flush data-testid="peopleFound">
            <div class="list-group list-group-flush">
                @forelse ($people->items as $person)
                    <a class="list-group-item list-group-item-action" href="{{ route('admin.plugins.runs.confirmLink', ['pluginId' => $run->pluginId, 'importRunId' => $run->id, 'personId' => $person->id, 'sourceReference' => $sourceReference]) }}" data-testid="personFound">
                        {{ $person->displayName }}
                        @if ($person->email !== null)
                            <span class="text-secondary d-block">{{ $person->email }}</span>
                        @endif
                    </a>
                @empty
                    <div class="list-group-item"><x-empty>No results.</x-empty></div>
                @endforelse
            </div>
            <x-admin.pager target="foundList" :list="$people" :cursor="$people->nextCursor" label="Pages of the people found" footer />
        </x-card>
    @endif
</x-layouts.admin>
