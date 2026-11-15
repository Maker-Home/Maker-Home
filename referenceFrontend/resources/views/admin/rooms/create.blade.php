{{--
    A new room (App\Http\Controllers\Admin\Rooms\ShowCreateRoom, EVT-25): its name and nothing else.
    $idempotencyKey is the key the form sends, so a second press makes no second room. It is a form's own
    page (<x-modal-page>): the list opens it in a modal, and it is a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Rooms\CreateRoom')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin title="New room" width="reading">
    <x-modal-page title="New room" id="room" testid="roomForm" save="Add the room"
                  :back="route('admin.rooms.index')" :action="route('admin.rooms.store')"
                  :refusal="$faults->refusalFor(CreateRoom::FORM)">
        <x-slot:line>Name it the way people here call the place, so they know where to go.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.shared.field', ['form' => CreateRoom::FORM, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'hint' => 'A classroom, a workshop, or the color of a door: whatever people here call it.'])
    </x-modal-page>
</x-layouts.admin>
