{{-- One plan (App\Http\Controllers\Admin\Memberships\ShowPlan, MEM-3), with the form that changes it. --}}
@use('App\Support\Admin\Words')
<x-layouts.admin :title="$plan->name">
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.plans.index') }}">Plans</a></div>
        <h1 class="page-title" data-testid="planName">{{ $plan->name }}</h1>
    </div>
    @include('admin.shared.done')
    <div class="row row-cards">
        <div class="col-12 col-lg-6">
            <section class="card" aria-labelledby="aboutTitle" data-testid="plan">
                <div class="card-header"><h2 class="card-title" id="aboutTitle">The plan</h2></div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-6">Price for one term</dt><dd class="col-6" data-testid="price">{{ \App\Support\Admin\MoneyAmount::shown($plan->price->amount, $plan->price->currency) }}</dd>
                        <dt class="col-6">Term</dt><dd class="col-6">{{ Words::of($plan->term) }}</dd>
                        <dt class="col-6">People covered</dt><dd class="col-6">{{ $plan->peopleCovered }}</dd>
                        <dt class="col-6">Grace period</dt><dd class="col-6">{{ $plan->gracePeriodSeconds % \App\Http\Controllers\Admin\Memberships\PlanInput::DAY === 0 ? intdiv($plan->gracePeriodSeconds, \App\Http\Controllers\Admin\Memberships\PlanInput::DAY).' days' : $plan->gracePeriodSeconds.' seconds' }}</dd>
                        <dt class="col-6">Needs an admin's approval</dt><dd class="col-6">{{ $plan->needsApproval ? 'Yes' : 'No' }}</dd>
                        <dt class="col-6">May be paused</dt><dd class="col-6">{{ $plan->allowsPause ? 'Yes' : 'No' }}</dd>
                        <dt class="col-6">The public can buy it</dt><dd class="col-6">{{ $plan->publicCanBuy ? 'Yes' : 'No' }}</dd>
                        <dt class="col-6">Last changed</dt><dd class="col-6"><x-moment :at="$plan->updatedAt" /></dd>
                    </dl>
                    @if ($mayListMemberships)
                        <a class="d-inline-block mt-3" href="{{ route('admin.memberships.index', ['planId' => $plan->id]) }}">The memberships on this plan</a>
                    @endif
                </div>
            </section>
        </div>
        @if ($mayManage)
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="changeTitle">
                    <div class="card-header"><h2 class="card-title" id="changeTitle">Change it</h2></div>
                    <div class="card-body">
                        @include('admin.shared.formRefusal', ['form' => 'plan'])
                        <form method="post" action="{{ route('admin.plans.change', ['planId' => $plan->id]) }}" data-testid="planForm">
                            @csrf
                            @include('admin.memberships.planFields', ['form' => 'plan', 'drawn' => true])
                            <button type="submit" class="btn btn-primary mt-3">Save the plan</button>
                        </form>
                    </div>
                </section>
            </div>
        @endif
    </div>
</x-layouts.admin>
