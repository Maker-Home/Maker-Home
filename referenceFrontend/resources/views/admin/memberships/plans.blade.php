{{--
    The plans (App\Http\Controllers\Admin\Memberships\ListPlans, MEM-3), paged by the API's cursor: what
    each costs and how often, how it renews, how many it covers, how long its grace lasts and who can join
    on it, in a treasurer's words (App\Support\Admin\MembershipWords). New plan opens in a modal, and is
    drawn disabled, with the kit's sentence, for a person who may not make one; and the page leads back to the list of people for a person who
    may list them ($mayListPeople), which is where members are found by plan (D238). New plan's opener names
    the list as the part under the modal, though a plan saved goes to its own page.
--}}
@use('App\Support\Admin\MembershipWords')
<x-layouts.admin title="Plans">
    <x-page-header title="Plans" :back="$mayListPeople ? route('admin.people.index') : null" back-label="People">
        <x-slot:actions>
            <x-permitted-action operation="createPlan" label="New plan" testid="newPlan">
                <a class="btn btn-primary" href="{{ route('admin.plans.create') }}" data-mh-modal data-mh-target="plansList" data-testid="newPlan">New plan</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <div class="card" id="plansList" data-mh-part>
        @if ($plans->items === [])
            <x-empty testid="noPlans">
                No plan yet.
                <x-slot:action>
                    <x-permitted-action operation="createPlan" label="New plan" testid="newPlanEmpty">
                        <a class="btn btn-outline-secondary" href="{{ route('admin.plans.create') }}" data-mh-modal data-mh-target="plansList" data-testid="newPlanEmpty">New plan</a>
                    </x-permitted-action>
                </x-slot:action>
            </x-empty>
        @else
            <x-table label="Plans" :headings="['Plan', 'Price', 'Renews', 'Covers', 'Grace period', 'Who can join']" data-testid="plans">
                @foreach ($plans->items as $plan)
                    <tr>
                        <td><a href="{{ route('admin.plans.show', ['planId' => $plan->id]) }}">{{ $plan->name }}</a></td>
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
