{{-- A new plan (App\Http\Controllers\Admin\Memberships\ShowCreatePlan, MEM-3). $idempotencyKey is the key the form sends, so a second press makes no second plan. --}}
<x-layouts.admin title="New plan">
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.plans.index') }}">Plans</a></div>
        <h1 class="page-title">New plan</h1>
    </div>
    <section class="card" aria-labelledby="planTitle">
        <div class="card-header"><h2 class="card-title" id="planTitle">The plan</h2></div>
        <div class="card-body">
            @include('admin.shared.done')
            @include('admin.shared.formRefusal', ['form' => 'plan'])
            <form method="post" action="{{ route('admin.plans.store') }}" data-testid="planForm">
                @csrf
                <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                @include('admin.memberships.planFields', ['form' => 'plan', 'plan' => null])
                <button type="submit" class="btn btn-primary mt-3">Make the plan</button>
            </form>
        </div>
    </section>
</x-layouts.admin>
