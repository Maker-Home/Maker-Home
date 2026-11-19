{{--
    The Interested tab of Class demand (App\Http\Controllers\Admin\ClassDemand\ShowClassRequests, EVT-17):
    each open request for a course ($listed, paged by the API's cursor), narrowed to one course where
    $courseId names it, with the course, leading to its page where $courseLinks has its address
    (ClassDemandLinks) and plain words where not, the person as the server names them or nothing where it names
    nobody, the days and the times that suit, since when, and Close (admin.classDemand.close). The list is
    the part #classRequests, which Close redraws in place, with a refusal at its top.
--}}
@use('App\Http\Controllers\Admin\ClassDemand\ClassDemandWords')
<x-layouts.admin title="Class demand">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.classDemand.head')

    <x-tab-panel>
        @include('admin.shared.done')
        <x-card title="People interested" id="requestsTitle" part="classRequests" flush testid="requests">
            @include('admin.classDemand.rowRefusal')
            @if ($courseId !== null)
                <div class="card-body pb-0"><a href="{{ route('admin.classDemand.requests') }}" data-mh-target="classRequests" data-testid="everyCourse">Show every course</a></div>
            @endif
            @if ($listed->items === [])
                <x-empty icon="inbox" testid="noRequests">Nobody is interested yet.</x-empty>
            @else
                <x-table label="People interested" :headings="['Course', 'Person', 'Days', 'Times', 'Since', 'Close']" actions>
                    @foreach ($listed->items as $asked)
                        <tr data-testid="requestRow">
                            <td>
                                @if ($asked->course === null)
                                    —
                                @elseif (isset($courseLinks[$asked->course->id]))
                                    <a href="{{ $courseLinks[$asked->course->id] }}">{{ $asked->course->name }}</a>
                                @else
                                    {{ $asked->course->name }}
                                @endif
                            </td>
                            <td>{{ $asked->person?->name }}</td>
                            <td>{{ ClassDemandWords::days($asked->weekdays) }}</td>
                            <td>{{ ClassDemandWords::times($asked->timesOfDay) }}</td>
                            <td><x-moment :at="$asked->createdAt" /></td>
                            <td>@include('admin.classDemand.close', ['asked' => $asked, 'from' => 'requests'])</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager target="classRequests" :cursor="$listed->nextCursor" :filters="['courseId']" label="Pages of the requests" footer />
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
