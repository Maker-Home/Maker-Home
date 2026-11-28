{{--
    The plans (App\Http\Controllers\Admin\Memberships\ListPlans, MEM-3), paged by the API's cursor: what
    each costs and how often, how it renews, how many it covers, how long its grace lasts and who can join
    on it, in a treasurer's words (App\Support\Admin\MembershipWords). Each row's name leads to the plan's
    page with the list's address ($from), so that page steps through the list (App\Http\Controllers\Admin\Memberships\PlanList).
    New plan leads to the new plan's page, and is drawn disabled, with the kit's sentence, for a person who
    may not make one; and the page leads back to the list of people for a person who may list them
    ($mayListPeople), which is where members are found by plan (D238).
--}}
@use('App\Support\Admin\MembershipWords')
<x-layouts.admin title="Plans">
    <x-page-header title="Plans" :back="$mayListPeople ? route('admin.people.index') : null" back-label="People">
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.plans.create')" testid="newPlan" operation="createPlan">New plan</x-button>
        </x-slot:actions>
    </x-page-header>
    <div class="card" id="plansList" data-mh-part>
        @if ($plans->items === [])
            <x-empty testid="noPlans">
                No plan yet.
                <x-slot:action>
                    <x-button :href="route('admin.plans.create')" testid="newPlanEmpty" operation="createPlan">New plan</x-button>
                </x-slot:action>
            </x-empty>
        @else
            <x-table label="Plans" :headings="['Plan', 'Price', 'Renews', 'Covers', 'Grace period', 'Who can join']" data-testid="plans">
                @foreach ($plans->items as $plan)
                    <tr>
                        <td><a href="{{ route('admin.plans.show', ['planId' => $plan->id, ...$from]) }}" data-testid="planLink">{{ $plan->name }}</a></td>
                        <td data-testid="planPrice">{{ MembershipWords::price($plan->price, $plan->term) }}</td>
                        <td>{{ MembershipWords::renews($plan->term) }}</td>
                        <td>{{ MembershipWords::covers($plan->peopleCovered) }}</td>
                        <td>{{ MembershipWords::grace($plan->gracePeriodSeconds) }}</td>
                        <td>{{ MembershipWords::soldTo($plan->publicCanBuy) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$plans" target="plansList" footer :first="$cursor !== null ? route('admin.plans.index') : null" :previous="$plans->previousCursor !== null ? route('admin.plans.index', ['cursor' => $plans->previousCursor]) : null" :next="$plans->nextCursor !== null ? route('admin.plans.index', ['cursor' => $plans->nextCursor]) : null" label="Pages of the plans" />
    </div>
</x-layouts.admin>
