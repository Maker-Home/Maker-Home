{{--
    The Become a member page (App\Http\Controllers\Public\Join\ShowPlans), top to bottom: the head, the
    kit's hero, whose title is the page's h1 and whose line says what joining asks, with signing only where
    it asks an agreement ($asksAgreements); What membership includes, the organization's reasons to join
    ($reasons, App\Support\Join\ReasonToJoin), each with the check before it and a line's title bold on a line of its own, not
    drawn where there is none; the plans, one card for each, all one height: its name, the badge of what a
    yearly plan saves ($savings, by the plan's id, App\Support\Join\YearlySaving), its price large and how
    often after it, who it covers, what it grants where it is limited (public.join.planLimits), when its
    first term starts where it names a program (public.join.planFirstTerm), its description's lines as a
    list, and the button that chooses it. A plan that needs an admin's approval says how to apply instead,
    and draws no button. With none to show, one sentence says to ask an admin. Then How joining works, the
    kit's steps with none marked, running down the page on a phone, and the paragraph under them; and last
    the organization's words about membership ($about), Markdown drawn as a document's text is, under no
    heading of the page's own, not drawn while there are none. $referralCode, the code of a member's
    referral link where referrals are offered, rides on each plan's button to the details step
    (JoinReferral).
--}}
@use('App\Http\Controllers\Public\Join\JoinReferral')
@use('App\Http\Controllers\Public\Join\JoinSteps')
@use('App\Http\Controllers\Public\Join\ShowPlans')
@use('App\Support\Admin\MembershipWords')
<x-layouts.public :title="ShowPlans::TITLE" :site-name="$organizationName" :canonical="route('join')" :description="'The membership plans of '.$organizationName.' and how to join online.'">
    <x-slot:lead>
        <x-hero :eyebrow="ShowPlans::EYEBROW" :title="ShowPlans::TITLE" testid="joinHero">{{ $asksAgreements ? ShowPlans::LEAD_SIGNING : ShowPlans::LEAD }}</x-hero>
    </x-slot:lead>
    @if ($reasons !== [])
        <section class="mb-4" aria-labelledby="joinIncludes" data-testid="joinIncludes">
            <h2 class="h2 mb-3" id="joinIncludes">What membership includes</h2>
            <ul class="row g-3 list-unstyled mb-0">
                @foreach ($reasons as $reason)
                    <li class="col-sm-6 col-lg-3 d-flex gap-2" data-testid="joinReason">
                        <span class="text-success flex-shrink-0"><x-icon name="check" /></span>
                        <span>@if ($reason->title !== null)<strong class="d-block">{{ $reason->title }}</strong>@endif{{ $reason->words }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
    <section class="mb-4" aria-labelledby="joinPlans">
        <h2 class="h2 mb-2" id="joinPlans">Plans</h2>
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" />
        @elseif ($plans === [])
            <x-empty icon="user" testid="plansNone">No plan can be joined online just now. Please ask an admin how to join.</x-empty>
        @else
            <p class="text-secondary mb-3" data-testid="plansRenew">Every plan renews by itself until you cancel.@if ($savesAny) A yearly plan costs less than twelve months of the monthly one.@endif</p>
            <div class="row row-cards" data-testid="plans">
                @foreach ($plans as $plan)
                    <div class="col-sm-6 col-xl-3">
                        <section class="card h-100" id="plan-{{ $plan->id }}" aria-labelledby="planTitle-{{ $plan->id }}" data-testid="plan">
                            <div class="card-body d-flex flex-column">
                                <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                    <h3 class="card-title mb-0" id="planTitle-{{ $plan->id }}">{{ $plan->name }}</h3>
                                    @if ($savings[$plan->id] !== null)
                                        <x-status tone="success" data-testid="planSaving">Save {{ $savings[$plan->id] }}%</x-status>
                                    @endif
                                </div>
                                <p class="mb-1" data-testid="planPrice"><span class="display-6 fw-bold">{{ MembershipWords::money($plan->price) }}</span> <span class="text-secondary">{{ MembershipWords::perTerm($plan->term) }}</span></p>
                                <p class="mb-1 text-secondary d-flex align-items-center gap-1" data-testid="planCovers"><x-icon name="users" />{{ JoinSteps::people($plan->peopleCovered) }}</p>
                                @include('public.join.planLimits', ['plan' => $plan])
                                @include('public.join.planFirstTerm', ['plan' => $plan])
                                @if (MembershipWords::lines($plan->description) !== [])
                                    <ul class="list-unstyled mt-2 mb-3" data-testid="planDescription">
                                        @foreach (MembershipWords::lines($plan->description) as $line)
                                            <li class="d-flex gap-2 mb-1"><span class="text-success flex-shrink-0"><x-icon name="check" /></span><span>{{ $line }}</span></li>
                                        @endforeach
                                    </ul>
                                @endif
                                @if ($plan->needsApproval)
                                    <p class="mt-auto mb-0" data-testid="planNeedsApproval">An admin approves each membership on this plan, so it cannot be joined online yet. Ask an admin how to apply.</p>
                                @else
                                    <div class="mt-auto pt-2">
                                        <x-button variant="primary" class="w-100" :href="route('join.plan', JoinReferral::planParameters($plan->id, $referralCode), false)" testid="planChoose">Choose {{ $plan->name }}</x-button>
                                    </div>
                                @endif
                            </div>
                        </section>
                    </div>
                @endforeach
            </div>
        @endif
    </section>
    <section class="mb-4" aria-labelledby="joinHow">
        <h2 class="h2 mb-3" id="joinHow">How joining works</h2>
        <ol class="steps steps-counter mh-steps-stack mb-3" aria-label="How joining goes" data-testid="joinHow">
            <li class="step-item">Choose a plan</li>
            <li class="step-item">{{ JoinSteps::details($asksAgreements) }}</li>
            <li class="step-item">{{ JoinSteps::PAY }}<br><small class="text-success fw-bold">Access to classes</small></li>
            <li class="step-item">Orientation<br><small class="text-success fw-bold">24/7 access to the building</small></li>
        </ol>
        <p class="mb-0" data-testid="plansAfter">You are a member as soon as you have paid: classes at the member price, members-only classes and your member account are yours straight away. Your access card is given at an orientation, where your ID is checked. Come to one whenever suits you; until then, come in when a volunteer is there.</p>
    </section>
    @if ($about !== null)
        <section class="mb-4" aria-label="About membership" data-testid="aboutMembership">
            <x-feature::documents.version-body :body="$about" />
        </section>
    @endif
</x-layouts.public>
