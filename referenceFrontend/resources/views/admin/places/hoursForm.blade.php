{{--
    Edit hours, on the Hours card of an area's page (App\Http\Controllers\Admin\Places\ShowAreaHours,
    ACC-16): $place is the area, as read. Its rows are admin.shared.hoursRows', the same as a plan's Edit
    hours. The form carries $etag, the area's version tag it was drawn with (App\Support\Admin\RecordTags);
    the tag also moves when an area above changes its hours, so a save over any such change is refused in
    the server's words, with what was typed put back and the hours as they now stand said under the
    refusal. Save sends every row whole. It is a full-width form, its rows one group. It is a form's own page (<x-modal-page>): the area's page opens it
    in a modal.
--}}
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Places\SetAreaHours')
@use('App\Support\Admin\HoursWords')
@php
    $form = SetAreaHours::FORM;
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.admin title="Edit hours" width="full">
    <x-modal-page :title="'Hours of '.$place->name" id="hoursForm" testid="hoursForm" save="Save" method="put" width="full"
                  :back="route('admin.areas.show', ['placeId' => $place->id])" :action="route('admin.areas.hours.set', ['placeId' => $place->id])"
                  :refusal="$refusal" :etag="$etag">
        <x-slot:line>These hours hold for every tool and area inside {{ $place->name }}.</x-slot:line>
        <div data-testid="hoursFields">
            @if ($refusal?->knownCode() === RefusalCode::ChangedSinceRead)
                <p data-testid="hoursNow">Current hours: {{ $place->hours === [] || $place->hours === null ? 'every hour' : implode('; ', array_map(HoursWords::period(...), $place->hours)) }}.</p>
            @endif
            @include('admin.shared.hoursRows', ['form' => $form, 'periods' => $place->hours ?? []])
        </div>
    </x-modal-page>
</x-layouts.admin>
