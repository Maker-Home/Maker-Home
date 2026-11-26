{{--
    The Suggestions tab of Class demand (App\Http\Controllers\Admin\ClassDemand\ShowClassRequests,
    EVT-17): each open suggestion of a class no course is ($listed, paged by the API's cursor), with its
    name and description as the person typed them, the person as the server names them or nothing, the
    days and the times that suit, since when, Set course, which opens its form in a modal, and
    Close (admin.classDemand.close). Each is drawn disabled for a person who may not make its call (changeClassRequest, withdrawClassRequest).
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
        @include('admin.shared.done')
        <x-card title="Suggestions" id="suggestionsTitle" part="classRequests" flush testid="suggestions">
            @include('admin.classDemand.rowRefusal')
            @if ($listed->items === [])
                <x-empty icon="inbox" testid="noSuggestions">No open suggestions.</x-empty>
            @else
                <x-table label="Open suggestions" :headings="['Name', 'Description', 'Person', 'Days', 'Times', 'Since', 'Actions']" actions>
                    @foreach ($listed->items as $asked)
                        <tr data-testid="suggestionRow">
                            <td>{{ $asked->suggestion?->name }}</td>
                            <td>{{ $asked->suggestion?->description }}</td>
                            <td>{{ $asked->person?->name }}</td>
                            <td>{{ ClassDemandWords::days($asked->weekdays) }}</td>
                            <td>{{ ClassDemandWords::times($asked->timesOfDay) }}</td>
                            <td><x-moment :at="$asked->createdAt" /></td>
                            <td>
                                <div class="btn-list flex-nowrap">
                                    <x-permitted-action operation="changeClassRequest" label="Set course" testid="setCourse" small>
                                        <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.classDemand.suggestions.course', ['classRequestId' => $asked->id]) }}" data-mh-modal data-mh-target="classRequests" data-testid="setCourse">Set course</a>
                                    </x-permitted-action>
                                    @include('admin.classDemand.close', ['asked' => $asked, 'from' => 'suggestions'])
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager target="classRequests" :list="$listed" :cursor="$listed->nextCursor" :filters="[]" label="Pages of the suggestions" footer />
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
