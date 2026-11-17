{{--
    Change plan (App\Http\Controllers\Portal\Membership\ShowChangePlan): one card for each plan the member may
    move to, the plan they are on left out, with its name, its price and how often, how many people it covers
    where it covers more than one, and its description with its line breaks. Its button leads to the review,
    which shows what the change would charge before anything is done: "Upgrade" for a dearer plan of the same
    term length than the one they are on, "Choose" for any other. With none to show, one sentence says so.
--}}
@use('App\Http\Controllers\Portal\Membership\ShowChangePlan')
@use('App\Http\Controllers\Public\Join\JoinSteps')
@use('App\Support\Admin\MembershipWords')
<x-layouts.portal :title="ShowChangePlan::TITLE">
    <x-page-header :title="ShowChangePlan::TITLE" :back="route('portal.membership')" back-label="Manage membership">You are on {{ $membership->plan->name }}.</x-page-header>
    @if ($refused !== null)
        <x-refusal :refusal="$refused" />
    @elseif ($plans === [])
        <x-empty icon="user" testid="changePlanNone">No other plan is offered just now.</x-empty>
    @else
        <x-grid data-testid="changePlans">
            @foreach ($plans as $plan)
                <x-card plain :title="$plan->name" id="plan-{{ $plan->id }}" level="2" testid="changePlan">
                    <p class="h3 mb-1" data-testid="planPrice">{{ MembershipWords::price($plan->price, $plan->term) }}</p>
                    @if (JoinSteps::covers($plan->peopleCovered) !== null)
                        <p class="mb-1" data-testid="planCovers">{{ JoinSteps::covers($plan->peopleCovered) }}</p>
                    @endif
                    @if (MembershipWords::lines($plan->description) !== [])
                        <p class="mt-2 mb-1" data-testid="planDescription">@foreach (MembershipWords::lines($plan->description) as $line){{ $line }}@if (! $loop->last)<br>@endif @endforeach</p>
                    @endif
                    <x-slot:actions>
                        <a class="btn btn-primary" href="{{ route('portal.membership.review', ['planId' => $plan->id]) }}" data-testid="planReview" aria-label="{{ $upgrades[$plan->id] ? 'Upgrade' : 'Choose' }} {{ $plan->name }}">{{ $upgrades[$plan->id] ? 'Upgrade' : 'Choose' }}</a>
                    </x-slot:actions>
                </x-card>
            @endforeach
        </x-grid>
    @endif
</x-layouts.portal>
