{{--
    The closures (App\Http\Controllers\Admin\Closures\ListClosures, EVT-27): $closures is a page of
    listClosures, newest first, a table of From, Until, Reason and Status that stacks on a phone, each row
    a link to its closure's page with the list's address ($from), so that page steps through the list.
    Declare a closure opens its own page, never the modal, and is drawn disabled with $declareRefused where
    the person may not declare one. The list is the part #closuresList, which its next page redraws in
    place.
--}}
@use('App\Support\Admin\Closures\ClosureWords')
<x-layouts.admin title="Closures">
    <x-page-header title="Closures">
        A closure declares the organization closed for a period. Declaring one takes three steps: the period and the reason; then, for each session in the period, whether to keep it as it is, cancel it and refund everyone registered, or ask its instructor, who may then ask to move it or cancel it, with the announcement that runs until the closure ends; then a check before it is declared. It does not change who can get in.
        <x-slot:actions>
            <x-permitted-action operation="declareClosure" :when="$declareRefused === null" label="Declare a closure" testid="declareClosure" :words="$declareRefused ?? ''"><x-button variant="primary" :href="route('admin.closures.new')" testid="declareClosure">Declare a closure</x-button></x-permitted-action>
        </x-slot:actions>
    </x-page-header>

    <div id="closuresList" data-mh-part>
        @if ($closures->items === [])
            <div class="card">
                <x-empty icon="calendar-event" testid="noClosures">No closures</x-empty>
            </div>
        @else
            <div class="card">
                <x-table label="Closures" :headings="['From', 'Until', 'Reason', 'Status']" data-testid="closures">
                    @foreach ($closures->items as $closure)
                        <tr data-testid="closureRow">
                            <td><a href="{{ route('admin.closures.show', ['closureId' => $closure->id, ...$from]) }}"><x-moment :at="$closure->startsAt" /></a></td>
                            <td><x-moment :at="$closure->endsAt" /></td>
                            <td>{{ $closure->reason }}</td>
                            <td><x-status :tone="ClosureWords::stateTone($closure->state)">{{ ClosureWords::state($closure->state) }}</x-status></td>
                        </tr>
                    @endforeach
                </x-table>
            </div>
            @if ($closures->nextCursor !== null)
                <div class="mt-3">
                    <x-button :href="route('admin.closures.index', ['cursor' => $closures->nextCursor])" target="closuresList">The next page</x-button>
                </div>
            @endif
        @endif
    </div>
</x-layouts.admin>
