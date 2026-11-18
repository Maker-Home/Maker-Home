{{--
    The closures (App\Http\Controllers\Admin\Closures\ListClosures, EVT-27): $closures is a page of
    listClosures, newest first, a table of From, Until, Reason and Status that stacks on a phone, each row
    a link to its closure. Declare a closure is offered where $mayDeclare says the API lets the person
    declare one; it opens its own page, never the modal.
--}}
@use('App\Support\Admin\Closures\ClosureWords')
<x-layouts.admin title="Closures">
    <x-page-header title="Closures">
        @if ($mayDeclare)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.closures.new') }}" data-testid="declareClosure">Declare a closure</a>
            </x-slot:actions>
        @endif
    </x-page-header>

    @include('admin.shared.done')
    @if ($closures->items === [])
        <div class="card">
            <x-empty icon="calendar-event" testid="noClosures">No closures</x-empty>
        </div>
    @else
        <div class="card">
            <x-table label="Closures" :headings="['From', 'Until', 'Reason', 'Status']" data-testid="closures">
                @foreach ($closures->items as $closure)
                    <tr data-testid="closureRow">
                        <td><a href="{{ route('admin.closures.show', ['closureId' => $closure->id]) }}"><x-moment :at="$closure->startsAt" /></a></td>
                        <td><x-moment :at="$closure->endsAt" /></td>
                        <td>{{ $closure->reason }}</td>
                        <td><span class="badge {{ ClosureWords::stateBadge($closure->state) }}">{{ ClosureWords::state($closure->state) }}</span></td>
                    </tr>
                @endforeach
            </x-table>
        </div>
        @if ($closures->nextCursor !== null)
            <div class="mt-3">
                <a class="btn btn-outline-secondary" href="{{ route('admin.closures.index', ['cursor' => $closures->nextCursor]) }}">The next page</a>
            </div>
        @endif
    @endif
</x-layouts.admin>
