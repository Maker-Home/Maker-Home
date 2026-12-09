{{--
    The Suggestions tab of Class demand (App\Http\Controllers\Admin\ClassDemand\ShowClassRequests,
    EVT-17): each open suggestion of a class no course is ($listed, paged by the API's cursor), with its
    name and description as the person typed them, the person as the server names them or nothing, its area
    or nothing, the days and the times that suit, since when, Set course, which opens its form in a modal,
    Close (admin.classDemand.close), and, for one that names an area, Message the steward, with the number of
    messages where there are some, which opens the thread in a modal; a suggestion no longer open says its
    status, with Message the steward where its thread holds messages, to read. Each is drawn disabled for a person who
    may not make its call (changeClassRequest, withdrawClassRequest, listClassRequestMessages).
    The list is the part #classRequests, which Set course's save and Close redraw in place, with a refusal
    at its top.
--}}
@use('App\Http\Controllers\Admin\ClassDemand\ClassDemandWords')
<x-layouts.admin title="Class demand">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.classDemand.head')

    <x-tab-panel>
        <x-list-bar :bar="$bar" label="Suggestions" class="mb-3" />
        <x-list-bar.results>
            <x-card title="Suggestions" id="suggestionsTitle" part="classRequests" flush testid="suggestions">
                @include('admin.classDemand.rowRefusal')
                @if ($listed->items === [])
                    <x-empty icon="inbox" testid="noSuggestions">{{ $filtered ? 'No suggestion is in this list.' : 'No suggestions yet.' }}</x-empty>
                @else
                    <x-table label="Suggestions" :headings="['Name', 'Description', 'Suggested by', 'Area', 'Days', 'Times', 'Since', 'Actions']" actions>
                        @foreach ($listed->items as $asked)
                            <tr data-testid="suggestionRow">
                                <td>{{ $asked->suggestion?->name }}</td>
                                <td>{{ $asked->suggestion?->description }}</td>
                                <td>@if ($asked->person !== null)<x-person-link :person="$asked->person" />@endif</td>
                                <td data-testid="suggestionArea">{{ $asked->suggestion?->area?->name }}</td>
                                <td>{{ ClassDemandWords::days($asked->weekdays) }}</td>
                                <td>{{ ClassDemandWords::times($asked->timesOfDay) }}</td>
                                <td><x-moment :at="$asked->createdAt" /></td>
                                <td>
                                    @if ($asked->status->value === 'open')
                                        <div class="btn-list flex-nowrap">
                                            <x-button small :href="route('admin.classDemand.suggestions.course', ['classRequestId' => $asked->id])" modal target="classRequests" testid="setCourse" operation="changeClassRequest">Set course</x-button>
                                            @include('admin.classDemand.close', ['asked' => $asked, 'from' => 'suggestions'])
                                            @if ($asked->suggestion?->area !== null)
                                                <x-button small :href="route('admin.classDemand.suggestions.messages', ['classRequestId' => $asked->id])" modal target="classRequests" testid="messageSteward" operation="listClassRequestMessages">{{ \App\Support\Portal\MessageThread::stewardButton($asked->messageCount) }}</x-button>
                                            @endif
                                        </div>
                                    @else
                                        <span class="text-secondary" data-testid="rowStatus">{{ \App\Support\Admin\Words::of($asked->status) }}</span>
                                        @if ($asked->suggestion?->area !== null && $asked->messageCount > 0)
                                            <x-button small :href="route('admin.classDemand.suggestions.messages', ['classRequestId' => $asked->id])" modal target="classRequests" testid="messageSteward" operation="listClassRequestMessages">{{ \App\Support\Portal\MessageThread::stewardButton($asked->messageCount) }}</x-button>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" :list="$listed" :cursor="$listed->nextCursor" :filters="array_keys($kept)" label="Pages of the suggestions" footer />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
