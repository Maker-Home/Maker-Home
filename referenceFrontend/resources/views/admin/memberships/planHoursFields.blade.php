{{--
    The group Hours of a plan's form, on the plan's page and the new plan's alike: one row for each period, the
    same rows as an area's hours, and "+ Add hours" under them (MEM-3, ACC-16). $form is the form's name, $plan
    the plan as read, or null for a new plan, and $whyOff the kit's sentence where the group is drawn disabled
    and sends nothing. The group carries what it was drawn with, or what it was sent with where the form is
    drawn again refused, so a save sends every row, whole, only where the hours changed.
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
