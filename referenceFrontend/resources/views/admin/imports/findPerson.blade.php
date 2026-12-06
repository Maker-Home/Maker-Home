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
        <form method="get" action="{{ route('admin.plugins.runs.findPerson', ['pluginId' => $run->pluginId, 'importRunId' => $run->id]) }}" role="search" data-testid="findPersonForm" data-mh-target="findResults">
            <input type="hidden" name="sourceReference" value="{{ $sourceReference }}">
            <x-field field="search" id="search" label="Name or email address" type="search" width="long" :value="$search ?? ''" hint="At least 2 letters." minlength="2" maxlength="100">
                <x-slot:suffix><x-button variant="primary">Find</x-button></x-slot:suffix>
            </x-field>
        </form>
    </x-card>
    <div id="findResults" data-mh-part>
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" />
        @endif
        @if ($people !== null)
            <x-card title="Found" id="foundTitle" part="foundList" flush data-testid="peopleFound">
                <div class="list-group list-group-flush">
                    @forelse ($people->items as $person)
                        <a class="list-group-item list-group-item-action" href="{{ route('admin.plugins.runs.confirmLink', ['pluginId' => $run->pluginId, 'importRunId' => $run->id, 'personId' => $person->id, 'sourceReference' => $sourceReference]) }}" data-testid="personFound">
                            <x-person-link :id="$person->id" :name="$person->displayName" :photo-url="$person->photoUrl" size="md" :href="false" />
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
    </div>
</x-layouts.admin>
