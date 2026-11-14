{{--
    Every membership (App\Http\Controllers\Admin\Memberships\ListMemberships, ADM-1, MEM-6), with the
    operation's filters and sort, paged by the API's cursor. $memberships is null where the API
    refused, with $refusal then. One that covers a household is the payer's (R207), and says so.
--}}
@use('App\Support\Admin\Words')
@use('App\ApiClient\Standing')
@use('App\ApiClient\MembershipSort')
@php $kept = array_diff_key($filters, ['cursor' => true]); @endphp
<x-layouts.admin title="Memberships">
    <div class="page-header d-print-none">
        <h1 class="page-title">Memberships</h1>
    </div>
    <section class="card mb-3" aria-labelledby="filterTitle">
        <div class="card-header"><h2 class="card-title" id="filterTitle">Which memberships</h2></div>
        <div class="card-body">
            <form method="get" action="{{ route('admin.memberships.index') }}" data-testid="membershipFilters">
                @if (isset($filters['householdId']))
                    <input type="hidden" name="householdId" value="{{ $filters['householdId'] }}">
                    <p>Only one household's. <a href="{{ route('admin.memberships.index') }}">Every household's</a></p>
                @endif
                <div class="row g-3">
                    @if ($plans !== [])
                        <div class="col-12 col-md-4">
                            <label class="form-label" for="planId">Plan</label>
                            <select class="form-select" id="planId" name="planId">
                                <option value="">Any</option>
                                @foreach ($plans as $plan)
                                    <option value="{{ $plan->id }}" @selected(($filters['planId'] ?? '') === $plan->id)>{{ $plan->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @elseif (isset($filters['planId']))
                        <input type="hidden" name="planId" value="{{ $filters['planId'] }}">
                    @endif
                    <div class="col-6 col-md-4">
                        <label class="form-label" for="standing">Standing</label>
                        <select class="form-select" id="standing" name="standing">
                            <option value="">Any</option>
                            @foreach (Standing::cases() as $standing)
                                <option value="{{ $standing->value }}" @selected(($filters['standing'] ?? '') === $standing->value)>{{ Words::of($standing) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label" for="sort">Sort by</label>
                        <select class="form-select" id="sort" name="sort">
                            <option value="">As the list comes</option>
                            @foreach (MembershipSort::cases() as $sort)
                                <option value="{{ $sort->value }}" @selected(($filters['sort'] ?? '') === $sort->value)>{{ Words::of($sort) }}{{ str_starts_with($sort->value, '-') ? ', last first' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="btn-list mt-3">
                    <button type="submit" class="btn btn-primary">Show</button>
                    <a class="btn btn-secondary" href="{{ route('admin.memberships.index') }}">Clear</a>
                </div>
            </form>
        </div>
    </section>
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @else
        <section class="card" aria-labelledby="membershipsTitle">
            <div class="card-header"><h2 class="card-title" id="membershipsTitle">The memberships</h2></div>
            @if ($memberships->items === [])
                <div class="card-body"><p class="mb-0" data-testid="noMemberships">None matches.</p></div>
            @else
                <div class="table-responsive" tabindex="0" role="region" aria-label="The memberships, which scroll sideways on a narrow screen">
                    <table class="table card-table table-vcenter" data-testid="memberships">
                        <thead><tr><th scope="col">Held by</th><th scope="col">Plan</th><th scope="col">Standing</th><th scope="col">Started</th><th scope="col">Paid through</th></tr></thead>
                        <tbody>
                            @foreach ($memberships->items as $membership)
                                <tr>
                                    <td>
                                        <a href="{{ route('admin.memberships.show', ['membershipId' => $membership->id]) }}">{{ $membership->person->name }}</a>
                                        @if ($membership->householdId !== null)
                                            <span class="text-secondary small" data-testid="householdMembership">for a household, who pays</span>
                                        @endif
                                    </td>
                                    <td>{{ $membership->plan->name }}</td>
                                    <td>{{ Words::of($membership->standing) }}</td>
                                    <td>{{ $membership->startedOn ?? '—' }}</td>
                                    <td>{{ $membership->paidThrough ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <x-admin.pager footer :first="isset($filters['cursor']) ? route('admin.memberships.index', $kept) : null" :next="$memberships->nextCursor !== null ? route('admin.memberships.index', [...$kept, 'cursor' => $memberships->nextCursor]) : null" label="Pages of the memberships" />
        </section>
    @endif
</x-layouts.admin>
