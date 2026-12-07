{{--
    Finding the person here a record a run could not place is (App\Http\Controllers\Admin\Imports\FindPersonToLink):
    the record and its import plugin named under the title, then the kit's combobox, Name or email address,
    whose source is this page with the record's reference: as a person types it asks the page by POST and
    shows the rows it draws under the box. Each person found ($people, a page of listPeople, null before a
    search) is a row with their name, a link to the confirm that names them, and their email address where
    the API answers it, so two people of one name are told apart; nothing is sent from this page. A refused
    search is drawn in place of the rows, in the server's words. With script off Search draws the rows under
    the box with their pages. It is a step of several, so it is a page of its own and never a modal.
--}}
<x-layouts.admin title="Link a record" width="reading">
    <x-page-header title="Link a record to a person" :back="route('admin.plugins.runs.show', ['pluginId' => $run->pluginId, 'importRunId' => $run->id])" back-label="The import run">
        <span data-testid="linkRecord">The record <code>{{ $sourceReference }}</code> from {{ $sourceName ?? 'the system you are importing from' }}</span>
    </x-page-header>
    <x-card title="Find the person" id="findTitle" class="mb-3">
        <x-combobox :source="route('admin.plugins.runs.findPerson', ['pluginId' => $run->pluginId, 'importRunId' => $run->id, 'sourceReference' => $sourceReference])" label="Name or email address" :words="$words" operation="listPeople" id="search" testid="findPerson" data-testid="findPersonForm" data-mh-target="findResults">
            <input type="hidden" name="sourceReference" value="{{ $sourceReference }}">
        </x-combobox>
        <div id="findResults" data-mh-part>
            @if ($people !== null || $refusal !== null)
                <x-combobox.rows :words="$words" :refusal="$refusal" :more="$people?->nextCursor !== null" testid="peopleFound">
                    @foreach ($people->items ?? [] as $person)
                        <x-combobox.row :id="$person->id" :name="$person->displayName" :detail="$person->email" person :photo-url="$person->photoUrl" :href="route('admin.plugins.runs.confirmLink', ['pluginId' => $run->pluginId, 'importRunId' => $run->id, 'personId' => $person->id, 'sourceReference' => $sourceReference])" testid="personFound" />
                    @endforeach
                    @if ($people !== null)
                        <x-slot:pager><x-admin.pager target="findResults" :list="$people" :cursor="$people->nextCursor" label="Pages of the people found" /></x-slot:pager>
                    @endif
                </x-combobox.rows>
            @endif
        </div>
    </x-card>
</x-layouts.admin>
