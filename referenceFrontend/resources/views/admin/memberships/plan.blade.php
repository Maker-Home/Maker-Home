{{--
    One plan (App\Http\Controllers\Admin\Memberships\ShowPlan, MEM-3): its actions lead, in the page's
    header (the people on it, in the list of people); what it costs and how it renews, in a treasurer's
    words (App\Support\Admin\MembershipWords), stand in the summary; and its one Edit, the form that changes
    it, is the main column: its own fields, then the group Areas (admin.memberships.planAreasFields), $areaChoices
    the areas it offers, and the group Hours (admin.memberships.planHoursFields, ACC-16). People on this plan,
    and the form's fields inside a disabled fieldset with its submit, are drawn disabled, with the kit's
    sentence, for a person who lacks the permission; the group Areas for one who may not see areas.
    $othersSaved says a later call of the save was refused after an earlier one saved
    (App\Support\Admin\SeveralCallSave): the line it holds, that the other changes were saved or that
    some were and the rest is to be sent again, stands above the fields.
    Save the plan acts in place (public/assets/parts.js): it redraws the form's card, with a refusal and what
    was typed, the header, which names the plan and its price, the summary and the Areas and Hours cards
    (ShowPlan::PLAN), and says its sentence as the notice. The form carries the plan's version tag as the page
    read it (App\Support\Admin\RecordTags). Under the form the Areas card (admin.memberships.planAreasCard)
    and the Hours card (admin.memberships.planHoursCard) say what the plan grants as it stands.
--}}
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Kit\NoPermission')
<x-layouts.admin :title="$plan->name">
    <div id="planHead" data-mh-part>
        <x-page-header :title="$plan->name" :back="route('admin.plans.index')" back-label="Plans">
            {{ MembershipWords::price($plan->price, $plan->term) }}
            <x-slot:actions>
                <x-permitted-action :when="$mayListPeople" label="People on this plan" testid="planMemberships">
                    <a class="btn btn-outline-secondary" href="{{ route('admin.people.index', ['planId' => $plan->id]) }}" data-testid="planMemberships">People on this plan</a>
                </x-permitted-action>
            </x-slot:actions>
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <x-split>
        <x-slot:side>@include('admin.memberships.planSummary')</x-slot:side>
        <x-card title="Edit the plan" id="changeTitle" part="planEdit">
            @include('admin.shared.formRefusal', ['form' => 'plan'])
            @if ($othersSaved)
                <div class="alert alert-info" role="status" data-testid="othersSaved">{{ $othersSaved }}</div>
            @endif
            <form method="post" action="{{ route('admin.plans.change', ['planId' => $plan->id]) }}" data-testid="planForm" data-mh-target="{{ \App\Http\Controllers\Admin\Memberships\ShowPlan::PLAN }}">
                @csrf
                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), 'plan', $plan->etag)" />
                <fieldset {{ $mayManage ? '' : 'disabled' }}>
                    @include('admin.memberships.planFields', ['form' => 'plan', 'drawn' => true])
                    @include('admin.memberships.planAreasFields', ['form' => 'plan', 'choices' => $areaChoices, 'whyOff' => $mayManage && $mayViewAreas ? null : NoPermission::WORDS])
                    @include('admin.memberships.planHoursFields', ['form' => 'plan', 'whyOff' => $mayManage ? null : NoPermission::WORDS])
                    <x-permitted-action :when="$mayManage" label="Save the plan" testid="savePlan" class="mt-3">
                        <button type="submit" class="btn btn-primary mt-3" data-testid="savePlan">Save the plan</button>
                    </x-permitted-action>
                </fieldset>
            </form>
        </x-card>
        @include('admin.memberships.planAreasCard')
        @include('admin.memberships.planHoursCard')
    </x-split>
</x-layouts.admin>
