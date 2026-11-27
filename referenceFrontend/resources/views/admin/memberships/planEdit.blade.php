{{--
    The form that changes a plan (App\Http\Controllers\Admin\Memberships\ShowPlan::edit(), MEM-3): its own
    fields (admin.memberships.planFields), then the group Areas (admin.memberships.planAreasFields),
    $areaChoices the areas it offers, drawn disabled with the kit's sentence where $mayViewAreas is false,
    and the group Hours (admin.memberships.planHoursFields, ACC-16). It carries the plan's version tag as
    the page read it (App\Support\Admin\RecordTags), and each value it was drawn with, so that only what was
    typed otherwise is sent. A form's own page (<x-modal-page>), which Edit in the head of the plan's page
    opens in a modal; its save redraws the plan's head, its summary and its Areas and Hours cards
    (ShowPlan::PLAN), and a refusal draws it again here with what was typed. It is a full-width form, of
    several groups.
--}}
@use('App\Http\Controllers\Admin\Memberships\CreatePlan')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Kit\NoPermission')
<x-layouts.admin title="Edit the plan" width="full">
    <x-modal-page title="Edit the plan" id="plan" testid="planForm" save="Save" width="full"
                  :back="route('admin.plans.show', ['planId' => $plan->id])"
                  :action="route('admin.plans.change', ['planId' => $plan->id])"
                  :refusal="$faults->refusalFor(CreatePlan::FORM)" :etag="RecordTags::forForm(request(), CreatePlan::FORM, $plan->etag)">
        @include('admin.memberships.planFields', ['form' => CreatePlan::FORM, 'drawn' => true])
        @include('admin.memberships.planAreasFields', ['form' => CreatePlan::FORM, 'choices' => $areaChoices, 'whyOff' => $mayViewAreas ? null : NoPermission::WORDS])
        @include('admin.memberships.planHoursFields', ['form' => CreatePlan::FORM, 'whyOff' => null])
    </x-modal-page>
</x-layouts.admin>
