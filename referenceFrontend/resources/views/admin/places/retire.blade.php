{{--
    The dialog that deletes an area (App\Http\Controllers\Admin\Places\ShowRetireArea, ACC-29): $place as
    the API reads it. Where anything is inside it ($inside, the areas directly inside that are not deleted;
    $areaTools, its tools that are not deleted; $hardware, the pieces located at it), it names each, and
    asks "Move what is inside to" from $areas, the areas the person may manage that may take them, drawn as
    their tree. Where hardware moves it says that each reader keeps working and guards its new place. It asks the same where $unseen says the person may not see the tools or the hardware there.
    It carries the area's version tag as it was read (App\Support\Admin\RecordTags). A refusal is drawn at its top in the API's words. It is a form's own page (<x-modal-page>): the area's
    page and the Areas page open it in a modal, and it is a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Places\PlaceAct')
@php
    $refused = $faults->refusalFor(PlaceAct::RETIRE_FORM);
    $chosen = (string) ($faults->form === PlaceAct::RETIRE_FORM ? old('moveTo', '') : '');
    $something = $inside !== [] || $areaTools !== [] || $hardware !== [];
@endphp
<x-layouts.admin title="Delete an area" width="reading">
    <x-modal-page :title="'Delete '.$place->name" id="retireArea" testid="retireAreaForm" save="Delete it" method="delete"
                  :back="route('admin.areas.show', ['placeId' => $place->id])" :action="route('admin.areas.retire', ['placeId' => $place->id])"
                  :refusal="$refused" :etag="\App\Support\Admin\RecordTags::forForm(request(), PlaceAct::RETIRE_FORM, $place->etag)">
        <x-slot:line>It is kept in the history and can no longer be used.</x-slot:line>
        <input type="hidden" name="{{ PlaceAct::DIALOG_FIELD }}" value="1">
        @if ($something || $unseen)
            @if ($something)
                <div class="mb-3" data-testid="retireMoves">
                    <p class="mb-1">These move to the area you choose:</p>
                    <ul class="mb-0">
                        @foreach ($inside as $one)
                            <li data-testid="movesArea">Area: {{ $one->name }}, with everything inside it</li>
                        @endforeach
                        @foreach ($areaTools as $tool)
                            <li data-testid="movesTool">Tool: {{ $tool->name }}</li>
                        @endforeach
                        @foreach ($hardware as $piece)
                            <li data-testid="movesHardware">Hardware: {{ $piece->name }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <div class="mb-3">
                <label class="form-label" for="retireMoveTo">Move what is inside to</label>
                <select @class(['form-select', 'is-invalid' => $refused?->concerns('moveTo')]) id="retireMoveTo" name="moveTo" required aria-describedby="retireMoveToHint">
                    <option value="">Choose an area</option>
                    @include('admin.places.areaOptions', ['rows' => $areas, 'chosen' => $chosen])
                </select>
                <div class="form-hint" id="retireMoveToHint">{{ $unseen ? 'Anything inside this area moves there, the tools and hardware you can\'t see here included.' : 'Who may open a door or use a tool there then follows what that area requires.' }}</div>
                @if ($hardware !== [])
                    <p class="form-hint mb-0" data-testid="retireReadersKeepWorking">Each reader keeps working. From then on it lets people in by what the area you choose requires.</p>
                @endif
                <x-admin.field-error field="moveTo" id="retireMoveToError" />
            </div>
        @else
            <p class="mb-0" data-testid="retireNothingInside">Nothing is inside this area.</p>
        @endif
    </x-modal-page>
</x-layouts.admin>
