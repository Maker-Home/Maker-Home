{{--
    Change plan for a member (App\Http\Controllers\Admin\Memberships\ShowChangeMembershipPlan, MEM-7): one card
    for each plan the membership may move to, the plan it is on left out, with its price and how often, how many
    it covers, and whether the public can buy it. Its button leads to the review: "Upgrade" for a dearer plan of
    the same term length or a yearly one where it is paid monthly, "Choose" for any other. With none to show,
    one sentence says so.
--}}
@use('App\Http\Controllers\Admin\Memberships\ShowChangeMembershipPlan')
@use('App\Support\Admin\MembershipWords')
<x-layouts.admin :title="ShowChangeMembershipPlan::TITLE">
    <x-page-header :title="ShowChangeMembershipPlan::TITLE" :back="route('admin.memberships.show', ['membershipId' => $membership->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :back-label="$membership->plan->name">{{ $membership->person->name }} is on {{ $membership->plan->name }}.</x-page-header>
    @if ($refused !== null)
        <x-refusal :refusal="$refused" />
    @elseif ($plans === [])
        <x-empty icon="user" testid="changePlanNone">No other plan is on file.</x-empty>
    @else
        <x-grid data-testid="changePlans">
            @foreach ($plans as $plan)
                <x-card plain :title="$plan->name" id="plan-{{ $plan->id }}" level="2" testid="changePlan">
                    <p class="h3 mb-1">{{ MembershipWords::price($plan->price, $plan->term) }}</p>
                    <p class="mb-1">{{ MembershipWords::covers($plan->peopleCovered) }}</p>
                    <p class="text-secondary mb-0">{{ MembershipWords::soldTo($plan->publicCanBuy) }}</p>
                    <x-slot:actions>
                        <x-button variant="primary" :href="route('admin.memberships.review', ['membershipId' => $membership->id, 'planId' => $plan->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" testid="planReview" aria-label="{{ $upgrades[$plan->id] ? 'Upgrade' : 'Choose' }} {{ $plan->name }}">{{ $upgrades[$plan->id] ? 'Upgrade' : 'Choose' }}</x-button>
                    </x-slot:actions>
                </x-card>
            @endforeach
        </x-grid>
    @endif
</x-layouts.admin>
