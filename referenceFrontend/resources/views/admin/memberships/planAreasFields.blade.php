{{--
    The group Areas of a plan's form (MEM-3, ACC-16), on the plan's page and the new plan's alike
    (admin.memberships.plan), in the section Areas, whose heading names it, inside the form named $form: $plan
    as read, or null for a new plan, and $choices, the areas offered
    (App\Http\Controllers\Admin\Memberships\PlanAreaChoices), among them every area the plan grants, a retired
    one marked "(retired)". The areas the plan grants are a line of pills (<x-pills-field>), "Every area"
    while there is none, since a plan that names none grants every area, each added through a search by
    name (admin.picks.areas), which offers no retired area. The group carries what it was drawn with
    (App\Http\Controllers\Admin\Memberships\PlanLimitsInput), or where the form is drawn again from what was
    sent with its tag, what it was sent with as drawn, so a save sends the areas, whole, only where they
    changed. A refusal that names the list or one area sent is drawn under the line in the server's words.
    Where $whyOff is the kit's sentence the line is drawn with no remove marks and its add control disabled
    with it; where it says the areas could not be read, the line is drawn closed with it under it and
    $refused, the refusal of the list of areas, above it in the API's words. Either way the group's fieldset
    is drawn disabled and sends nothing.
--}}
@use('App\Http\Controllers\Admin\Memberships\PlanLimitsInput')
@use('App\Support\Kit\NoPermission')
@php
    $field = PlanLimitsInput::AREAS;
    $granted = array_map(static fn (\App\ApiClient\Reference $area): string => $area->id, $plan?->areas ?? []);
    $chosen = [];
    foreach ($choices as $area) {
        if (in_array($area['id'], $granted, true)) {
            $chosen[] = ['id' => $area['id'], 'name' => $area['name'].($area['retired'] ? ' (retired)' : '')];
        }
    }
    $closed = $whyOff !== null && $whyOff !== NoPermission::WORDS;
@endphp
<fieldset class="mb-3" @disabled($whyOff !== null) data-testid="planAreasGroup">
    <legend class="visually-hidden">Areas</legend>
    <input type="hidden" name="{{ PlanLimitsInput::DRAWN_AREAS }}" value="{{ PlanLimitsInput::drawnAreas($plan, \App\Support\Admin\RecordTags::keptFromSending(request(), $form) && is_string(old(PlanLimitsInput::DRAWN_AREAS)) ? old(PlanLimitsInput::DRAWN_AREAS) : null) }}">
    @if (($refused ?? null) !== null)
        <div class="mb-2" data-testid="planAreasRefused"><x-refusal :refusal="$refused" /></div>
    @endif
    <x-pills-field :form="$form" :faults="$faults" :field="$field" :name="$field" label="Areas it grants" :chosen="$chosen" none="Every area"
                   :search="route('admin.picks.areas')" add-label="+ Add an area"
                   :hint="$closed ? $whyOff : 'An area includes everything inside it. With none, the plan grants every area.'"
                   :no-permission="$whyOff === NoPermission::WORDS" :disabled="$closed" testid="planAreas">
        @if (array_filter($choices, static fn (array $area): bool => $area['retired'] && in_array($area['id'], $granted, true)) !== [] && $whyOff === null)
            <div class="form-hint" data-testid="retiredAreaHint">A retired area that is removed and saved can't be added again.</div>
        @endif
    </x-pills-field>
</fieldset>
