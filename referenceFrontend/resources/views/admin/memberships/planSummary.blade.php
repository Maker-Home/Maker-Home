{{--
    A plan's summary card on its page (admin.memberships.plan): what it costs and how often, how it renews,
    how many it covers, how long its grace lasts, who can join on it, whether an admin approves each new
    membership and whether a member may pause one, in a treasurer's words
    (App\Support\Admin\MembershipWords). $plan is the plan as the API gives it.
--}}
@use('App\Support\Admin\MembershipWords')
<x-card title="The plan" id="aboutTitle" data-testid="plan">
    <dl class="mb-0">
        <dt>Price</dt><dd data-testid="price">{{ MembershipWords::price($plan->price, $plan->term) }}</dd>
        <dt>Renews</dt><dd>{{ MembershipWords::renews($plan->term) }}</dd>
        <dt>Covers</dt><dd>{{ MembershipWords::covers($plan->peopleCovered) }}</dd>
        <dt>Grace after a missed payment</dt><dd data-testid="grace">{{ MembershipWords::grace($plan->gracePeriodSeconds) }}</dd>
        <dt>Who can join</dt><dd>{{ MembershipWords::soldTo($plan->publicCanBuy) }}</dd>
        <dt>An admin approves each new membership</dt><dd>{{ $plan->needsApproval ? 'Yes' : 'No' }}</dd>
        <dt>Members may pause it</dt><dd>{{ $plan->allowsPause ? 'Yes' : 'No' }}</dd>
        <dt>Last changed</dt><dd class="mb-0"><x-moment :at="$plan->updatedAt" /></dd>
    </dl>
</x-card>
