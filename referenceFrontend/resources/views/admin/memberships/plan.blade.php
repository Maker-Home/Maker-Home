{{--
    One plan (App\Http\Controllers\Admin\Memberships\ShowPlan, MEM-3): its actions lead, in the page's
    header (the people on it, in the list of people, for a person who may list them); what it costs and how it renews, in a
    treasurer's words (App\Support\Admin\MembershipWords), stand in the summary; and the form that changes
    it is the main column, for a person who may manage plans.
--}}
@use('App\Support\Admin\MembershipWords')
<x-layouts.admin :title="$plan->name">
    <x-page-header :title="$plan->name" :back="route('admin.plans.index')" back-label="Plans">
        {{ MembershipWords::price($plan->price, $plan->term) }}
        @if ($mayListPeople)
            <x-slot:actions>
                <a class="btn btn-outline-secondary" href="{{ route('admin.people.index', ['planId' => $plan->id]) }}" data-testid="planMemberships">People on this plan</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    @if ($mayManage)
        <x-split>
            <x-slot:side>@include('admin.memberships.planSummary')</x-slot:side>
            <x-card title="Change the plan" id="changeTitle">
                @include('admin.shared.formRefusal', ['form' => 'plan'])
                <form method="post" action="{{ route('admin.plans.change', ['planId' => $plan->id]) }}" data-testid="planForm">
                    @csrf
                    @include('admin.memberships.planFields', ['form' => 'plan', 'drawn' => true])
                    <button type="submit" class="btn btn-primary mt-3">Save the plan</button>
                </form>
            </x-card>
        </x-split>
    @else
        @include('admin.memberships.planSummary')
    @endif
</x-layouts.admin>
