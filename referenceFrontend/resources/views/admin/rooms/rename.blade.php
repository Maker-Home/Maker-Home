{{--
    Renaming a room (App\Http\Controllers\Admin\Rooms\ShowRenameRoom, EVT-25): $room is the room as the
    API's list answers it, whose name the field starts with. It is a form's own page (<x-modal-page>): the
    list opens it in a modal, and it is a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Rooms\RenameRoom')
<x-layouts.admin title="Rename the room" width="reading">
    <x-modal-page title="Rename the room" id="rename" testid="renameRoomForm" save="Save the name" method="patch"
                  :back="route('admin.rooms.index')" :action="route('admin.rooms.change', ['roomId' => $room->id])"
                  :refusal="$faults->refusalFor(RenameRoom::FORM)">
        <x-slot:line>Now called {{ $room->name }}. Events that name it show the new name.</x-slot:line>
        @include('admin.shared.field', ['form' => RenameRoom::FORM, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $room->name])
    </x-modal-page>
</x-layouts.admin>
