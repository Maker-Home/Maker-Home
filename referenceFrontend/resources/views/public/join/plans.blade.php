{{--
    The plans a visitor may join on (App\Http\Controllers\Public\Join\ShowPlans), under the organization's
    name: a line that says what joining asks, with signing only where it asks an agreement
    ($asksAgreements), and what comes after, then one card for each plan, its name,
    its price and how often as money is written, what it grants where it is limited (public.join.planLimits),
    when its first term starts where it names a program (public.join.planFirstTerm), how many people it covers where it covers more than one,
    its description as text with its line breaks, and one button that chooses it. A plan that needs an admin's approval says
    how to apply instead, and draws no button. With none to show, one sentence says to ask an admin.
    $referralCode, the code of a member's referral link where referrals are offered, rides on each plan's
    button to the details step (JoinReferral).
--}}
@use('App\Http\Controllers\Public\Join\JoinReferral')
@use('App\Http\Controllers\Public\Join\JoinSteps')
@use('App\Http\Controllers\Public\Join\ShowPlans')
@use('App\Support\Admin\MembershipWords')
<x-layouts.public :title="ShowPlans::TITLE" :site-name="$organizationName" :canonical="route('join')" :description="'The membership plans of '.$organizationName.' and how to join online.'">
    <x-page-header :title="ShowPlans::TITLE">{{ $asksAgreements ? ShowPlans::LEAD_SIGNING : ShowPlans::LEAD }}</x-page-header>
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @elseif ($plans === [])
        <x-empty icon="user" testid="plansNone">No plan can be joined online just now. Please ask an admin how to join.</x-empty>
    @else
        <x-grid data-testid="plans">
            @foreach ($plans as $plan)
                <x-card plain :title="$plan->name" id="plan-{{ $plan->id }}" level="2" testid="plan">
                    <p class="h3 mb-1" data-testid="planPrice">{{ MembershipWords::price($plan->price, $plan->term) }}</p>
                    @include('public.join.planLimits', ['plan' => $plan])
                    @include('public.join.planFirstTerm', ['plan' => $plan])
                    @if (JoinSteps::covers($plan->peopleCovered) !== null)
                        <p class="mb-1" data-testid="planCovers">{{ JoinSteps::covers($plan->peopleCovered) }}</p>
                    @endif
                    @if (MembershipWords::lines($plan->description) !== [])
                        <p class="mt-2 mb-1" data-testid="planDescription">@foreach (MembershipWords::lines($plan->description) as $line){{ $line }}@if (! $loop->last)<br>@endif @endforeach</p>
                    @endif
                    @if ($plan->needsApproval)
                        <p class="mb-0" data-testid="planNeedsApproval">An admin approves each membership on this plan, so it cannot be joined online yet. Ask an admin how to apply.</p>
                    @else
                        <x-slot:actions>
                            <x-button variant="primary" :href="route('join.plan', JoinReferral::planParameters($plan->id, $referralCode), false)" testid="planChoose" aria-label="Choose {{ $plan->name }}">Choose</x-button>
                        </x-slot:actions>
                    @endif
                </x-card>
            @endforeach
        </x-grid>
        <p class="text-secondary mt-3" data-testid="plansAfter">Member prices and members-only classes are yours as soon as you have paid. You get your access card at an orientation, where your ID is checked.</p>
    @endif
</x-layouts.public>
