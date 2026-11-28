{{--
    The group Hours of a plan's form (MEM-3, ACC-16), on the plan's page and the new plan's alike
    (admin.memberships.plan), in the section Hours, whose heading names it, inside the form named $form: $plan as read, or null for a new plan. Its rows are admin.shared.hoursRows, the same as
    an area's hours, one for each period and "+ Add hours" under them. The group carries what it was drawn
    with (App\Http\Controllers\Admin\Memberships\PlanLimitsInput), or where the form is drawn again from
    what was sent with its tag, what it was sent with as drawn, so a save sends every row, whole, only
    where the hours changed. Where $whyOff says so (the kit's sentence) the group is drawn disabled with it
    and sends nothing.
--}}
@use('App\Http\Controllers\Admin\Memberships\PlanLimitsInput')
<fieldset class="mb-3" @disabled($whyOff !== null) data-testid="planHoursGroup">
    <legend class="visually-hidden">Hours</legend>
    @if ($whyOff !== null)
        <div class="form-hint mb-2" data-testid="planHoursNoPermission">{{ $whyOff }}</div>
    @endif
    <input type="hidden" name="{{ PlanLimitsInput::DRAWN_HOURS }}" value="{{ PlanLimitsInput::drawnHours($plan, \App\Support\Admin\RecordTags::keptFromSending(request(), $form) && is_string(old(PlanLimitsInput::DRAWN_HOURS)) ? old(PlanLimitsInput::DRAWN_HOURS) : null) }}">
    @include('admin.shared.hoursRows', ['form' => $form, 'periods' => $plan?->hours ?? []])
</fieldset>
