{{--
    Every membership (App\Http\Controllers\Admin\Memberships\ListMemberships, ADM-1, MEM-6), paged by the
    API's cursor. The operation's filters and sort are rows of chips over the list, each a link that sets
    or drops one word of the address, so there is nothing to submit and it works with script off.
    $memberships is null where the API refused, with $refusal then. One that covers a household is the
    payer's (R207), and says so. The page leads to the plans for a person who may see them
    ($mayViewPlans) and offers New plan, in a modal, to a person who may make one ($mayManagePlans), so a
    plan is never more than one press from the memberships.
--}}
@use('App\Support\Admin\MembershipWords')
@use('App\ApiClient\Standing')
@use('App\ApiClient\MembershipSort')
@php
    $kept = array_diff_key($filters, ['cursor' => true]);
    $with = static fn (string $name, ?string $value): string => route('admin.memberships.index', array_filter([...$kept, $name => $value], static fn (?string $word): bool => $word !== null));
    $standingChips = [['label' => 'Every standing', 'href' => $with('standing', null), 'current' => ! isset($filters['standing'])]];
    foreach (Standing::cases() as $standing) {
        $standingChips[] = ['label' => MembershipWords::standing($standing), 'href' => $with('standing', $standing->value), 'current' => ($filters['standing'] ?? null) === $standing->value];
    }
    $planChips = [];
    if ($plans !== []) {
        $planChips[] = ['label' => 'Every plan', 'href' => $with('planId', null), 'current' => ! isset($filters['planId'])];
        foreach ($plans as $plan) {
            $planChips[] = ['label' => $plan->name, 'href' => $with('planId', $plan->id), 'current' => ($filters['planId'] ?? null) === $plan->id];
        }
    }
    $sorts = [
        MembershipSort::PaidThrough->value => 'Paid through, soonest first',
        MembershipSort::MinusPaidThrough->value => 'Paid through, latest first',
        MembershipSort::StartedOn->value => 'Start date, oldest first',
        MembershipSort::MinusStartedOn->value => 'Start date, newest first',
    ];
    $sortChips = [['label' => 'Default order', 'href' => $with('sort', null), 'current' => ! isset($filters['sort'])]];
    foreach ($sorts as $value => $label) {
        $sortChips[] = ['label' => $label, 'href' => $with('sort', $value), 'current' => ($filters['sort'] ?? null) === $value];
    }
    $filtered = array_diff_key($kept, ['sort' => true]) !== [];
@endphp
<x-layouts.admin title="Memberships">
    <x-page-header title="Memberships">
        @if ($mayViewPlans || $mayManagePlans)
            <x-slot:actions>
                @if ($mayViewPlans)
                    <a class="btn btn-outline-secondary" href="{{ route('admin.plans.index') }}" data-testid="plansLink">Plans</a>
                @endif
                @if ($mayManagePlans)
                    <a class="btn btn-primary" href="{{ route('admin.plans.create') }}" data-mh-modal data-testid="newPlan">New plan</a>
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <div class="mb-3" data-testid="membershipFilters">
        @if (isset($filters['householdId']))
            <p class="mb-2" data-testid="householdFilter">Showing one household's memberships. <a href="{{ $with('householdId', null) }}">Show all</a></p>
        @endif
        <x-chips label="Standing" :chips="$standingChips" class="mb-2" data-testid="standingChips" />
        @if ($planChips !== [])
            <x-chips label="Plan" :chips="$planChips" class="mb-2" data-testid="planChips" />
        @elseif (isset($filters['planId']))
            <p class="mb-2" data-testid="planFilter">Showing one plan's memberships. <a href="{{ $with('planId', null) }}">Show all</a></p>
        @endif
        <x-chips label="Order" :chips="$sortChips" data-testid="sortChips" />
    </div>
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @elseif ($memberships->items === [])
        <div class="card">
            <x-empty testid="noMemberships">
                {{ $filtered ? 'No memberships match. Try fewer filters.' : 'No membership yet.' }}
                @if ($filtered)
                    <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.memberships.index') }}">Show every membership</a></x-slot:action>
                @endif
            </x-empty>
        </div>
    @else
        <div class="card">
            <x-table label="Memberships" :headings="['Member', 'Plan', 'Standing', 'Started', 'Paid through']" data-testid="memberships">
                @foreach ($memberships->items as $membership)
                    <tr>
                        <td>
                            <a href="{{ route('admin.memberships.show', ['membershipId' => $membership->id]) }}">{{ $membership->person->name }}</a>
                            @if ($membership->householdId !== null)
                                <span class="text-secondary small" data-testid="householdMembership">pays for a household</span>
                            @endif
                        </td>
                        <td>{{ $membership->plan->name }}</td>
                        <td><span class="{{ MembershipWords::standingBadge($membership->standing) }}">{{ MembershipWords::standing($membership->standing) }}</span></td>
                        <td>{{ MembershipWords::day($membership->startedOn, 'Not yet') }}</td>
                        <td>{{ MembershipWords::day($membership->paidThrough) }}</td>
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager footer :first="isset($filters['cursor']) ? route('admin.memberships.index', $kept) : null" :next="$memberships->nextCursor !== null ? route('admin.memberships.index', [...$kept, 'cursor' => $memberships->nextCursor]) : null" label="Pages of the memberships" />
        </div>
    @endif
</x-layouts.admin>
