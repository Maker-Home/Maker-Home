{{--
    The dialog that deletes an area (App\Http\Controllers\Admin\Places\ShowRetireArea, ACC-29): $place as
    the API reads it, and $groups, what deleting it moves as the API's preview gave it, by part, each with
    its lines and how many more there are that the person can't see ("and {n} more you can't see"). Under
    them it lists $unlocks, the sessions and programs whose door kept unlocked the move turns off, likewise;
    $notified, how many people registered for the published sessions moved are told and may cancel for a
    full refund, where any is; and that past sessions keep the area. Where $moveToNeeded, it asks "Move what is inside to" from
    $areas, the areas the person may manage that may take them, drawn as their tree, with a hint that says
    hidden things move too where $unseen; where $hardware, it says each reader keeps working. It carries the
    area's version tag as it was read (App\Support\Admin\RecordTags). A double booking answered to Delete
    is drawn as a session's forms draw it (admin.events.doubleBooking), with Delete anyway beside Delete,
    which sends the same form with the double booking allowed; any other refusal is drawn at its top in
    the API's words. It is a form's own page (<x-modal-page>): the area's page and the Areas page open it in
    a modal, and it is a page of its own with script off.
--}}
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Places\PlaceAct')
@php
    $refused = $faults->refusalFor(PlaceAct::RETIRE_FORM);
    $doubleBooked = $refused?->knownCode() === RefusalCode::AreaClash;
    $chosen = (string) ($faults->form === PlaceAct::RETIRE_FORM ? old('moveTo', '') : '');
@endphp
<x-layouts.admin title="Delete an area" width="reading">
    <x-modal-page operation="retireArea" :title="'Delete '.$place->name" id="retireArea" testid="retireAreaForm" save="Delete" method="delete"
                  :back="route('admin.areas.show', ['placeId' => $place->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :action="route('admin.areas.retire', ['placeId' => $place->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :refusal="$doubleBooked ? null : $refused" :etag="\App\Support\Admin\RecordTags::forForm(request(), PlaceAct::RETIRE_FORM, $place->etag)">
        <x-slot:line>It is kept in the history and can no longer be used.</x-slot:line>
        @if ($doubleBooked)
            <x-slot:actions>
                <x-button :name="PlaceAct::DOUBLE_BOOKING" value="1" testid="retireAnyway">Delete anyway</x-button>
            </x-slot:actions>
        @endif
        <input type="hidden" name="{{ PlaceAct::DIALOG_FIELD }}" value="1">
        @include('admin.sessions.doubleBooking', ['refusal' => $refused])
        @if ($groups !== [])
            <div class="mb-3" data-testid="retireMoves">
                <p class="mb-1">These move to the area you choose:</p>
                <ul class="mb-0">
                    @foreach ($groups as $group)
                        @foreach ($group['lines'] as $line)
                            <li data-testid="{{ $group['testid'] }}">{{ $line }}</li>
                        @endforeach
                        @if ($group['more'] > 0)
                            <li data-testid="movesUnseen">and {{ $group['more'] }} more you can't see</li>
                        @endif
                    @endforeach
                </ul>
            </div>
        @else
            <p class="mb-3" data-testid="retireNothingInside">Nothing uses this area.</p>
        @endif
        @if ($unlocks !== [])
            <div class="mb-3" data-testid="retireUnlocksOff">
                <p class="mb-1">Keeping the door unlocked is turned off for:</p>
                <ul class="mb-1">
                    @foreach ($unlocks as $group)
                        @foreach ($group['lines'] as $line)
                            <li data-testid="{{ $group['testid'] }}">{{ $line }}</li>
                        @endforeach
                        @if ($group['more'] > 0)
                            <li data-testid="unlockOffUnseen">and {{ $group['more'] }} more you can't see</li>
                        @endif
                    @endforeach
                </ul>
                <p class="form-hint mb-0">Turn it on again on the session or program after the delete.</p>
            </div>
        @endif
        @if ($notified !== null)
            <p class="mb-3" data-testid="retireNotified">{{ $notified }}</p>
        @endif
        <p @class(['form-hint', 'mb-3' => $moveToNeeded, 'mb-0' => ! $moveToNeeded]) data-testid="retirePastEvents">Past sessions keep this area as where they were held.</p>
        @if ($moveToNeeded)
            <x-field id="retireMoveTo" field="moveTo" label="Move what is inside to" type="select" required :error="$refused?->fields['moveTo'] ?? null"
                     :hint="$unseen ? 'Everything listed moves there, what you can\'t see here included.' : 'Who may open a door or use a tool there then follows what that area requires.'">
                <option value="">Choose an area</option>
                @include('admin.places.areaOptions', ['rows' => $areas, 'chosen' => $chosen])
            </x-field>
            @if ($hardware)
                <p class="form-hint mb-3" data-testid="retireReadersKeepWorking">Each reader keeps working. From then on it lets people in by what the area you choose requires.</p>
            @endif
        @endif
    </x-modal-page>
</x-layouts.admin>
