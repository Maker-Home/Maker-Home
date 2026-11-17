{{--
    A new plan (App\Http\Controllers\Admin\Memberships\ShowCreatePlan, MEM-3). It is a form's own page
    (<x-modal-page>): the memberships and the plans open it in a modal with New plan, and it is a page of
    its own with script off. A refusal comes back to this page, so it is drawn again in the modal with
    the API's words. $idempotencyKey is the key the form sends, so a second press makes no second plan.
--}}
@use('App\Http\Controllers\Admin\Memberships\CreatePlan')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin title="New plan">
    @include('admin.shared.done')
    <x-modal-page title="New plan" id="plan" testid="planForm" save="Create the plan"
                  :back="route('admin.plans.index')"
                  :action="route('admin.plans.store')"
                  :refusal="$faults->refusalFor(CreatePlan::FORM)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.memberships.planFields', ['form' => CreatePlan::FORM, 'plan' => null])
    </x-modal-page>
</x-layouts.admin>
