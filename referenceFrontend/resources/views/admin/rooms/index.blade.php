{{--
    The rooms events are held in (App\Http\Controllers\Admin\Rooms\ListRooms, EVT-25): $rooms is a page of
    the API's list, by name, $cursor the page's cursor, and $mayManage whether the API says the person may
    make, rename and retire a room, which alone draws those buttons. New and Rename open their form's own
    page in a modal; Delete is an "are you sure" box that opens in place with script off. On a phone the
    table is a stack of blocks.
--}}
<x-layouts.admin title="Rooms">
    <x-page-header title="Rooms">
        A room is any place an event is held, named the way people here call it: a classroom, a workshop, or the color of a door.
        @if ($mayManage)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.rooms.create') }}" data-mh-modal data-testid="newRoom">New room</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <section class="card" aria-labelledby="roomsTitle" data-testid="rooms">
        <div class="card-header"><h2 class="card-title" id="roomsTitle">Rooms in use</h2></div>
        @if ($rooms->items === [])
            <div class="card-body">
                @if ($mayManage)
                    <x-empty testid="noRooms">
                        No room yet. Add the first place events are held in, and it can be chosen for an event.
                        <x-slot:action><a class="btn btn-primary" href="{{ route('admin.rooms.create') }}" data-mh-modal>New room</a></x-slot:action>
                    </x-empty>
                @else
                    <x-empty testid="noRooms">No room yet. An admin who keeps the rooms adds them here.</x-empty>
                @endif
            </div>
        @else
            <x-table label="Rooms in use" :headings="$mayManage ? ['Name', 'What can be done'] : ['Name']" :actions="$mayManage">
                @foreach ($rooms->items as $room)
                    <tr data-testid="room">
                        <td>{{ $room->name }}</td>
                        @if ($mayManage)
                            <td>
                                <div class="btn-list">
                                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.rooms.rename', ['roomId' => $room->id]) }}" data-mh-modal>Rename</a>
                                    <x-confirm-action :id="'retire-'.$room->id" testid="retireRoom" label="Delete" :title="'Delete '.$room->name.'?'" confirm="Delete the room"
                                                      :action="route('admin.rooms.retire', ['roomId' => $room->id])" method="delete" small>
                                        <p>It is kept in the history and can no longer be used. Events that name it keep its name.</p>
                                    </x-confirm-action>
                                </div>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager footer :first="$cursor !== null ? route('admin.rooms.index') : null" :next="$rooms->nextCursor !== null ? route('admin.rooms.index', ['cursor' => $rooms->nextCursor]) : null" label="Pages of the rooms" />
    </section>
</x-layouts.admin>
