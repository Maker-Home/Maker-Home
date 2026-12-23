{{--
    The Search page for an admin (ADM-13, ADM-15): how search stands ($state) and a table of each type of
    record with how many there are and how many the search index holds, with Rebuild on each row and
    Rebuild all in the head, each behind a confirm and drawn disabled with the kit's sentence where the
    person may not start a rebuild. A refusal of a type's Rebuild is drawn in its row ($rowRefusal, for
    $refusedFor), and any other at the top of the part ($refusal). The copy itself is never shown.
--}}
@use('App\ApiClient\SearchGroup')
@use('App\Http\Controllers\Admin\SearchEngine\ShowSearchEngine')
@use('App\Support\Search\SearchGroupWords')
<x-layouts.admin title="Search">
    <x-page-header title="Search">
        How the search engine is doing, and how much of each type of record its index holds.
        <x-slot:actions>
            @if ($state->setUp)
                <x-permitted-action operation="startSearchRebuild" label="Rebuild all" testid="rebuildAll">
                    <x-confirm-action id="rebuildAll" label="Rebuild all" title="Rebuild the whole search index?" confirm="Rebuild all" tone="primary" testid="rebuildAll"
                                      :action="route('admin.searchEngine.rebuild')" :target="\App\Http\Controllers\Admin\SearchEngine\ShowSearchEngine::INDEX">
                        <p class="mb-0">Every type of record is written to the search index again. Search keeps working while it runs, and it may take a few minutes.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
        </x-slot:actions>
    </x-page-header>

    <div id="{{ \App\Http\Controllers\Admin\SearchEngine\ShowSearchEngine::INDEX }}" data-mh-part>
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" />
        @endif
        @if (! $state->setUp)
            <x-alert tone="neutral" data-testid="searchState">Not set up. This server has no search engine set up, so nothing can be searched.</x-alert>
        @elseif ($state->working)
            <x-alert tone="success" data-testid="searchState">Working. The search engine answers.</x-alert>
        @else
            <x-alert tone="danger" role="status" data-testid="searchState">Not working. The search engine does not answer right now.</x-alert>
        @endif
        @if ($state->rebuilding)
            <p data-testid="rebuilding">The search index is being brought up to date now.</p>
        @endif

        @if ($state->groups === [])
            <x-empty testid="noSearchGroups">Nothing can be searched yet.</x-empty>
        @else
            <x-table label="Search index by type" :headings="['Type', 'Records', 'In the search index', 'Actions']" actions>
                @foreach ($state->groups as $row)
                    @php
                        $group = $row->group instanceof SearchGroup ? $row->group : SearchGroup::tryFrom($row->group);
                        $name = $group === null ? (string) $row->group : SearchGroupWords::heading($group);
                    @endphp
                    <tr data-testid="searchGroup">
                        <td>{{ $name }}</td>
                        <td>{{ \App\Support\Admin\SystemWords::number($row->records) }}</td>
                        <td>{{ $row->documents === null ? 'Not known' : \App\Support\Admin\SystemWords::number($row->documents) }}</td>
                        <td>
                            @if ($state->setUp && $group !== null)
                                <x-permitted-action operation="startSearchRebuild" label="Rebuild" :testid="'rebuild-'.$group->value" small>
                                    <x-confirm-action :testid="'rebuild-'.$group->value" :id="'rebuild-'.$group->value" label="Rebuild" :title="'Rebuild the search index of '.mb_strtolower($name).'?'" confirm="Rebuild" tone="primary" small level="3"
                                                      :action="route('admin.searchEngine.rebuild')" :target="\App\Http\Controllers\Admin\SearchEngine\ShowSearchEngine::INDEX">
                                        <x-slot:fields><input type="hidden" name="{{ ShowSearchEngine::GROUP }}" value="{{ $group->value }}"></x-slot:fields>
                                        <p class="mb-0">Every one of these records is written to the search index again. It may take a few minutes.</p>
                                    </x-confirm-action>
                                </x-permitted-action>
                            @endif
                        </td>
                    </tr>
                    @if ($group !== null && $refusedFor === $group->value && $rowRefusal !== null)
                        <tr data-testid="rebuildRefused">
                            <td colspan="4" data-label="Rebuild"><x-refusal :refusal="$rowRefusal" /></td>
                        </tr>
                    @endif
                @endforeach
            </x-table>
        @endif
    </div>
</x-layouts.admin>
