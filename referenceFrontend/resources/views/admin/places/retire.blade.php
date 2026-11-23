{{--
    The dialog that deletes an area (App\Http\Controllers\Admin\Places\ShowRetireArea, ACC-29): $place as
    the API reads it, and $groups, what deleting it moves as the API's preview gave it, by part, each with
    its lines and how many more there are that the person can't see ("and {n} more you can't see"). Under
    them it lists $unlocks, the events and courses whose door kept unlocked the move turns off, likewise;
    $notified, how many people registered for the published events moved are told and may cancel for a
    full refund, where any is; and that past events keep the area. Where $moveToNeeded, it asks "Move what is inside to" from
    $areas, the areas the person may manage that may take them, drawn as their tree, with a hint that says
    hidden things move too where $unseen; where $hardware, it says each reader keeps working. It carries the
    area's version tag as it was read (App\Support\Admin\RecordTags). A double booking answered to Delete it
    is drawn as an event's forms draw it (admin.events.doubleBooking), with Delete it anyway beside Delete
    it, which sends the same form with the double booking allowed; any other refusal is drawn at its top in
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
    <x-modal-page :title="'Delete '.$place->name" id="retireArea" testid="retireAreaForm" save="Delete it" method="delete"
                  :back="route('admin.areas.show', ['placeId' => $place->id])" :action="route('admin.areas.retire', ['placeId' => $place->id])"
                  :refusal="$doubleBooked ? null : $refused" :etag="\App\Support\Admin\RecordTags::forForm(request(), PlaceAct::RETIRE_FORM, $place->etag)">
        <x-slot:line>It is kept in the history and can no longer be used.</x-slot:line>
        @if ($doubleBooked)
            <x-slot:actions>
                <button type="submit" class="btn btn-warning" name="{{ PlaceAct::DOUBLE_BOOKING }}" value="1" data-testid="retireAnyway">Delete it anyway</button>
            </x-slot:actions>
        @endif
        <input type="hidden" name="{{ PlaceAct::DIALOG_FIELD }}" value="1">
        @include('admin.events.doubleBooking', ['refusal' => $refused])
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
                <p class="form-hint mb-0">Turn it on again on the event or course after the delete.</p>
            </div>
        @endif
        @if ($notified !== null)
            <p class="mb-3" data-testid="retireNotified">{{ $notified }}</p>
        @endif
        <p @class(['form-hint', 'mb-3' => $moveToNeeded, 'mb-0' => ! $moveToNeeded]) data-testid="retirePastEvents">Past events keep this area as where they were held.</p>
        @if ($moveToNeeded)
            <div class="mb-3">
                <label class="form-label" for="retireMoveTo">Move what is inside to</label>
                <select @class(['form-select', 'is-invalid' => $refused?->concerns('moveTo')]) id="retireMoveTo" name="moveTo" required aria-describedby="retireMoveToHint">
                    <option value="">Choose an area</option>
                    @include('admin.places.areaOptions', ['rows' => $areas, 'chosen' => $chosen])
                </select>
                <div class="form-hint" id="retireMoveToHint">{{ $unseen ? 'Everything listed moves there, what you can\'t see here included.' : 'Who may open a door or use a tool there then follows what that area requires.' }}</div>
                @if ($hardware)
                    <p class="form-hint mb-0" data-testid="retireReadersKeepWorking">Each reader keeps working. From then on it lets people in by what the area you choose requires.</p>
                @endif
                <x-admin.field-error field="moveTo" id="retireMoveToError" />
            </div>
        @endif
    </x-modal-page>
</x-layouts.admin>
