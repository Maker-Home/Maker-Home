{{--
    The Suggestions tab of Class demand (App\Http\Controllers\Admin\ClassDemand\ShowClassRequests,
    EVT-17): each open suggestion of a class no course is ($listed, paged by the API's cursor), with its
    name and description as the person typed them, the person as the server names them or nothing, the
    days and the times that suit, when it was asked, Set course, which opens its form in a modal, and
    Close (admin.classDemand.close). Both are drawn disabled for a person who may not manage the requests.
--}}
@use('App\Http\Controllers\Admin\ClassDemand\ClassDemandWords')
<x-layouts.admin title="Class demand">
    @include('admin.classDemand.head')
    <x-card title="Suggestions" id="suggestionsTitle" flush testid="suggestions">
        @if ($listed->items === [])
            <x-empty icon="inbox" testid="noSuggestions">No open suggestions.</x-empty>
        @else
            <x-table label="Open suggestions" :headings="['Name', 'Description', 'Person', 'Days', 'Times', 'Asked', 'Actions']" actions>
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
                                @if ($mayManage)
                                    <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.classDemand.suggestions.course', ['classRequestId' => $asked->id]) }}" data-mh-modal data-testid="setCourse">Set course</a>
                                @else
                                    @include('admin.classDemand.disabled', ['label' => 'Set course', 'testid' => 'setCourse'])
                                @endif
                                @include('admin.classDemand.close', ['asked' => $asked, 'from' => 'suggestions'])
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :cursor="$listed->nextCursor" :filters="[]" label="Pages of the suggestions" footer />
    </x-card>
</x-layouts.admin>
