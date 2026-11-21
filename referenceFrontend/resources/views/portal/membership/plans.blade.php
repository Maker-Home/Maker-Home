{{--
    Change plan (App\Http\Controllers\Portal\Membership\ShowChangePlan): one card for each plan the member may
    move up to, with its name, its price and how often, what it grants where it is limited (public.join.planLimits), how many people it covers where it covers more than
    one, and its description with its line breaks. Its "Upgrade" leads to the review, which shows what the
    change would charge before anything is done. With none to show, one sentence says so. Under the list, one
    sentence says how to move to a lower-priced plan.
--}}
@use('App\Http\Controllers\Portal\Membership\ShowChangePlan')
@use('App\Http\Controllers\Public\Join\JoinSteps')
@use('App\Support\Admin\MembershipWords')
<x-layouts.portal :title="ShowChangePlan::TITLE">
    <x-page-header :title="ShowChangePlan::TITLE" :back="route('portal.payments')" back-label="Billing">You are on {{ $membership->plan->name }}.</x-page-header>
    @if ($refused !== null)
        <x-refusal :refusal="$refused" />
    @elseif ($plans === [])
        <x-empty icon="user" testid="changePlanNone">No higher-priced plan is offered just now.</x-empty>
    @else
        <x-grid data-testid="changePlans">
            @foreach ($plans as $plan)
                <x-card plain :title="$plan->name" id="plan-{{ $plan->id }}" level="2" testid="changePlan">
                    <p class="h3 mb-1" data-testid="planPrice">{{ MembershipWords::price($plan->price, $plan->term) }}</p>
                    @include('public.join.planLimits', ['plan' => $plan])
                    @if (JoinSteps::covers($plan->peopleCovered) !== null)
                        <p class="mb-1" data-testid="planCovers">{{ JoinSteps::covers($plan->peopleCovered) }}</p>
                    @endif
                    @if (MembershipWords::lines($plan->description) !== [])
                        <p class="mt-2 mb-1" data-testid="planDescription">@foreach (MembershipWords::lines($plan->description) as $line){{ $line }}@if (! $loop->last)<br>@endif @endforeach</p>
                    @endif
                    <x-slot:actions>
                        <a class="btn btn-primary" href="{{ route('portal.membership.review', ['planId' => $plan->id]) }}" data-testid="planReview" aria-label="Upgrade {{ $plan->name }}">Upgrade</a>
                    </x-slot:actions>
                </x-card>
            @endforeach
        </x-grid>
    @endif
    @if ($refused === null)
        <p class="text-secondary mt-3" data-testid="changePlanLower">To move to a lower-priced plan, contact us.</p>
    @endif
</x-layouts.portal>
