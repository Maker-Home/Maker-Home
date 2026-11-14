{{-- The plans (App\Http\Controllers\Admin\Memberships\ListPlans, MEM-3), paged by the API's cursor. --}}
@use('App\Support\Admin\Words')
<x-layouts.admin title="Plans">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col"><h1 class="page-title">Plans</h1></div>
            @if ($mayManage)
                <div class="col-auto"><a class="btn btn-primary" href="{{ route('admin.plans.create') }}">New plan</a></div>
            @endif
        </div>
    </div>
    <section class="card" aria-labelledby="plansTitle">
        <div class="card-header"><h2 class="card-title" id="plansTitle">Every plan</h2></div>
        @if ($plans->items === [])
            <div class="card-body"><p class="mb-0">No plan yet.</p></div>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-label="The plans, which scroll sideways on a narrow screen">
                <table class="table card-table table-vcenter" data-testid="plans">
                    <thead><tr><th scope="col">Name</th><th scope="col">Price, in minor units</th><th scope="col">Term</th><th scope="col">People covered</th><th scope="col">The public can buy it</th></tr></thead>
                    <tbody>
                        @foreach ($plans->items as $plan)
                            <tr>
                                <td><a href="{{ route('admin.plans.show', ['planId' => $plan->id]) }}">{{ $plan->name }}</a></td>
                                <td>{{ \App\Support\Admin\MoneyAmount::shown($plan->price->amount, $plan->price->currency) }}</td>
                                <td>{{ Words::of($plan->term) }}</td>
                                <td>{{ $plan->peopleCovered }}</td>
                                <td>{{ $plan->publicCanBuy ? 'Yes' : 'No' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <x-admin.pager footer :first="$cursor !== null ? route('admin.plans.index') : null" :next="$plans->nextCursor !== null ? route('admin.plans.index', ['cursor' => $plans->nextCursor]) : null" label="Pages of the plans" />
    </section>
</x-layouts.admin>
