{{--
    A new plan (App\Http\Controllers\Admin\Memberships\ShowCreatePlan, MEM-3). It is a form's own page
    (<x-modal-page>): the memberships and the plans open it in a modal with New plan, and it is a page of
    its own with script off. A refusal comes back to this page, so it is drawn again in the modal with
    the API's words. $idempotencyKey is the key the form sends, so a second press makes no second plan.
    After the plan's fields stand the group Areas (admin.memberships.planAreasFields), $areaChoices the
    areas it offers, drawn disabled with the kit's sentence where $mayViewAreas is false, and the group
    Hours (admin.memberships.planHoursFields, ACC-16), each sent in the same save only where something was
    ticked or filled. It is a full-width form, of several groups.
--}}
@use('App\Http\Controllers\Admin\Memberships\CreatePlan')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Kit\NoPermission')
<x-layouts.admin title="New plan" width="full">
    @include('admin.shared.done')
    <x-modal-page title="New plan" id="plan" testid="planForm" save="Create the plan" width="full"
                  :back="route('admin.plans.index')"
                  :action="route('admin.plans.store')"
                  :refusal="$faults->refusalFor(CreatePlan::FORM)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.memberships.planFields', ['form' => CreatePlan::FORM, 'plan' => null])
        @include('admin.memberships.planAreasFields', ['form' => CreatePlan::FORM, 'plan' => null, 'choices' => $areaChoices, 'whyOff' => $mayViewAreas ? null : NoPermission::WORDS])
        @include('admin.memberships.planHoursFields', ['form' => CreatePlan::FORM, 'plan' => null, 'whyOff' => null])
    </x-modal-page>
</x-layouts.admin>
