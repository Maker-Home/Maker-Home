{{--
    One plan (App\Http\Controllers\Admin\Memberships\ShowPlan, MEM-3): its actions lead, in the page's
    header (the people on it, in the list of people, and Edit); what it costs and how it renews, in a
    treasurer's words (App\Support\Admin\MembershipWords), stand in the summary, read-only, and beside it
    the Areas card (admin.memberships.planAreasCard) and the Hours card (admin.memberships.planHoursCard) say
    what the plan grants as it stands. Edit opens the plan's one form in a modal (admin.memberships.planEdit),
    whose save redraws the header, which names the plan and its price, the summary and the Areas and Hours
    cards (ShowPlan::PLAN), with its sentence as the notice. People on this plan and Edit are drawn disabled,
    with the kit's sentence, for a person who lacks the permission.
--}}
@use('App\Support\Admin\MembershipWords')
<x-layouts.admin :title="$plan->name">
    <div id="planHead" data-mh-part>
        <x-page-header :title="$plan->name" :back="route('admin.plans.index')" back-label="Plans">
            {{ MembershipWords::price($plan->price, $plan->term) }}
            <x-slot:actions>
                <x-permitted-action operation="listPeople" label="People on this plan" testid="planMemberships">
                    <a class="btn btn-outline-secondary" href="{{ route('admin.people.index', ['planId' => $plan->id]) }}" data-testid="planMemberships">People on this plan</a>
                </x-permitted-action>
                <x-button variant="primary" :href="route('admin.plans.edit', ['planId' => $plan->id])" modal :target="\App\Http\Controllers\Admin\Memberships\ShowPlan::PLAN" operation="changePlan" testid="editPlan">Edit</x-button>
            </x-slot:actions>
        </x-page-header>
    </div>
    <x-split>
        <x-slot:side>@include('admin.memberships.planSummary')</x-slot:side>
        @include('admin.memberships.planAreasCard')
        @include('admin.memberships.planHoursCard')
    </x-split>
</x-layouts.admin>
