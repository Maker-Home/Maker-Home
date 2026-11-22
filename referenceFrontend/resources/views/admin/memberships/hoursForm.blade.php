{{--
    Edit hours, on the Hours card of a plan's page (App\Http\Controllers\Admin\Memberships\ShowPlanHours,
    MEM-3, ACC-16): $plan as read. Its rows are admin.shared.hoursRows', the same as an area's Edit hours.
    The form carries $etag, the plan's version tag it was drawn with (App\Support\Admin\RecordTags), so a
    save over a change someone else made meanwhile is refused in the server's words, with what was typed
    put back and the hours as they now stand said under the refusal. Save sends every row whole. It is a full-width form, its rows one group. It is a
    form's own page (<x-modal-page>): the plan's page opens it in a modal.
--}}
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Memberships\SetPlanHours')
@use('App\Support\Admin\HoursWords')
@php
    $form = SetPlanHours::FORM;
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.admin title="Edit hours" width="full">
    <x-modal-page :title="'Hours of '.$plan->name" id="planHoursForm" testid="planHoursForm" save="Save" method="put" width="full"
                  :back="route('admin.plans.show', ['planId' => $plan->id])" :action="route('admin.plans.hours.set', ['planId' => $plan->id])"
                  :refusal="$refusal" :etag="$etag">
        <div data-testid="hoursFields">
            @if ($refusal?->knownCode() === RefusalCode::ChangedSinceRead)
                <p data-testid="hoursNow">Current hours: {{ $plan->hours === [] ? 'every hour' : implode('; ', array_map(HoursWords::period(...), $plan->hours)) }}.</p>
            @endif
            @include('admin.shared.hoursRows', ['form' => $form, 'periods' => $plan->hours])
        </div>
    </x-modal-page>
</x-layouts.admin>
