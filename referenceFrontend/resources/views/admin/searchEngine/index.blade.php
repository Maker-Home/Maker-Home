{{--
    How search stands (App\Http\Controllers\Admin\SearchEngine\ShowSearchEngine): first, in one line,
    whether search is working, not working or not set up, and whether its copy is being brought up to
    date; then a table of each type of record, how many there are and how many the search index holds.
    Where search is set up, "Rebuild" is on each row and "Rebuild all" in the page's head, each behind an
    "are you sure", and each drawn disabled, with the kit's sentence, where the person may not start a
    rebuild (startSearchRebuild). The copy itself is never shown.

    Each rebuild acts in place (public/assets/parts.js) and redraws how search stands with its table
    (ShowSearchEngine::INDEX). What it started is said as the notice ($done); a refusal of a type's Rebuild
    is drawn in its row ($rowRefusal, for $refusedFor), and any other at the top of that part ($refusal).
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
    @if ($done !== null)
        <div class="alert alert-success" role="status" data-mh-notice data-testid="done">{{ $done }}</div>
    @endif

    <div id="{{ \App\Http\Controllers\Admin\SearchEngine\ShowSearchEngine::INDEX }}" data-mh-part>
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" />
        @endif
        @if (! $state->setUp)
            <div class="alert alert-secondary" role="status" data-testid="searchState">Not set up. This server has no search engine set up, so nothing can be searched.</div>
        @elseif ($state->working)
            <div class="alert alert-success" role="status" data-testid="searchState">Working. The search engine answers.</div>
        @else
            <div class="alert alert-danger" role="status" data-testid="searchState">Not working. The search engine does not answer right now.</div>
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
                        <td>{{ number_format($row->records) }}</td>
                        <td>{{ $row->documents === null ? 'Not known' : number_format($row->documents) }}</td>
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
