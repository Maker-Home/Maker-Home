{{--
    Edit areas, on the Areas card of a plan's page (App\Http\Controllers\Admin\Memberships\ShowPlanAreas,
    MEM-3, ACC-16): $plan as read and $choices, the areas to tick drawn as their tree, each stepped in under
    the area it is inside, a retired one the plan grants marked "(retired)". A tick for each, ticked where
    the plan grants it, or, after a refused sending, where it was ticked when sent. The form carries $etag,
    the plan's version tag it was drawn with (App\Support\Admin\RecordTags), so a save over a change
    someone else made meanwhile is refused in the server's words, with what was ticked put back and the
    areas as they now stand said under the refusal. A refusal that names one area sent is drawn beside its
    tick, and one of the whole list above the ticks, each in the server's words. Save sends the list
    whole. It is a form's own page (<x-modal-page>): the plan's page opens it in a modal.
--}}
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Memberships\SetPlanAreas')
@php
    $form = SetPlanAreas::FORM;
    $field = SetPlanAreas::FIELD;
    $refusal = $faults->refusalFor($form);
    $sent = $faults->form === $form ? old($field) : null;
    $sentIds = $faults->form === $form ? array_values(array_filter(is_array($sent) ? $sent : [], 'is_string')) : null;
    $ticked = $sentIds ?? array_map(static fn (\App\ApiClient\AreaSummary $area): string => $area->id, $plan->areas);
    $areaFaults = [];
    $listFaults = [];
    foreach ($refusal?->fields ?? [] as $named => $words) {
        $named = (string) $named;
        $index = str_starts_with($named, $field.'.') ? explode('.', substr($named, strlen($field) + 1))[0] : null;
        if ($index !== null && ctype_digit($index) && isset($sentIds[(int) $index])) {
            $areaFaults[$sentIds[(int) $index]] = $words;
        } elseif ($named === $field || $index !== null) {
            $listFaults[$words] = $words;
        }
    }
@endphp
<x-layouts.admin title="Edit areas" width="reading">
    <x-modal-page :title="'Areas of '.$plan->name" id="planAreasForm" testid="planAreasForm" save="Save" method="put"
                  :back="route('admin.plans.show', ['planId' => $plan->id])" :action="route('admin.plans.areas.set', ['planId' => $plan->id])"
                  :refusal="$refusal" :etag="$etag">
        @if ($refusal?->knownCode() === RefusalCode::ChangedSinceRead)
            <p data-testid="areasNow">Current areas: {{ $plan->areas === [] ? 'every area' : implode(', ', array_map(static fn (\App\ApiClient\AreaSummary $area): string => $area->name, $plan->areas)) }}.</p>
        @endif
        <fieldset class="mb-3">
            <legend class="form-label">Areas</legend>
            <p class="form-hint mt-0">An area includes everything inside it. Leave every box empty to grant every area.</p>
            @if (array_filter($choices, static fn (array $area): bool => (bool) $area['retired']) !== [])
                <p class="form-hint mt-0" data-testid="retiredAreaHint">A retired area that is unticked and saved can't be granted again.</p>
            @endif
            @foreach ($listFaults as $words)
                <div class="invalid-feedback d-block mb-2" data-testid="planAreasFault">{{ $words }}</div>
            @endforeach
            @forelse ($choices as $area)
                <label @class(['form-check', 'mh-inside-'.min($area['depth'], 3) => $area['depth'] > 0])>
                    <input @class(['form-check-input', 'is-invalid' => isset($areaFaults[$area['id']])]) type="checkbox" name="{{ $field }}[]" value="{{ $area['id'] }}" @checked(in_array($area['id'], $ticked, true)) data-testid="planArea">
                    <span class="form-check-label">{{ $area['name'] }}@if ($area['retired']) (retired)@endif</span>
                </label>
                @if (isset($areaFaults[$area['id']]))
                    <div class="invalid-feedback d-block" data-testid="planAreaFault">{{ $areaFaults[$area['id']] }}</div>
                @endif
            @empty
                <p class="text-secondary mb-0">No area is set up yet.</p>
            @endforelse
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
