{{--
    The group Areas of a plan's form (MEM-3, ACC-16), the new plan's and the plan's Edit alike, inside the
    form named $form: $plan as read, or null for a new plan, and $choices, the areas to tick drawn as their
    tree (App\Http\Controllers\Admin\Memberships\PlanAreaChoices), each stepped in under the area it is
    inside, a retired one the plan grants marked "(retired)". A tick for each, ticked where the plan grants
    it, or, after a sending of the form that kept what was typed in the group, where it was ticked when sent.
    The group carries what it was drawn with (App\Http\Controllers\Admin\Memberships\PlanLimitsInput), or
    where the form is drawn again from what was sent with its tag, what it was sent with as drawn, so a
    save sends the ticks, whole, only where they changed. A refusal that names one area sent is drawn beside
    its tick, and one of the whole list above the ticks, each in the server's words. Where $whyOff says so
    (the kit's sentence) the group is drawn disabled with it and sends nothing.
--}}
@use('App\Http\Controllers\Admin\Memberships\PlanLimitsInput')
@php
    $field = PlanLimitsInput::AREAS;
    $refusal = $faults->refusalFor($form);
    $again = $faults->form === $form && old(PlanLimitsInput::DRAWN_AREAS) !== null;
    $sent = $again ? old($field) : null;
    $sentIds = $again ? array_values(array_filter(is_array($sent) ? $sent : [], 'is_string')) : null;
    $ticked = $sentIds ?? array_map(static fn (\App\ApiClient\AreaSummary $area): string => $area->id, $plan?->areas ?? []);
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
<fieldset class="mb-3" @disabled($whyOff !== null) data-testid="planAreasGroup">
    <legend class="form-label">Areas</legend>
    @if ($whyOff !== null)
        <div class="form-hint mb-2" data-testid="planAreasNoPermission">{{ $whyOff }}</div>
    @endif
    <input type="hidden" name="{{ PlanLimitsInput::DRAWN_AREAS }}" value="{{ PlanLimitsInput::drawnAreas($plan, \App\Support\Admin\RecordTags::keptFromSending(request(), $form) && is_string(old(PlanLimitsInput::DRAWN_AREAS)) ? old(PlanLimitsInput::DRAWN_AREAS) : null) }}">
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
        <p class="text-secondary mb-0">{{ $whyOff !== null ? 'Every area' : 'No area is set up yet.' }}</p>
    @endforelse
</fieldset>
