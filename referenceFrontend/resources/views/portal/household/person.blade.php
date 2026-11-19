{{--
    One person on the family account, as an adult on it sees them
    (App\Http\Controllers\Portal\Household\ShowHouseholdPerson): their standing, plan and last paid day as
    their record answers them ($shown); what recurs for them now ($holdings), each with its unit, how often
    it is charged, its status, its last paid day and what comes next; and the registrations they have
    coming ($registrations), each leading to its event, with when its first meeting starts and how it
    stands. A list the API refused says so in its place ($holdingsRefused, $registrationsRefused).
--}}
@use('App\Http\Controllers\Portal\Registrations\RegistrationsReader')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ItemWords')
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.portal :title="$shown->displayName">
    <x-page-header :title="$shown->displayName" :back="route('portal.household')" back-label="Family account" />

    <x-card title="Membership" id="membershipTitle" testid="personMembership" class="mb-3">
        <x-facts testid="personFacts">
            <x-facts.fact label="Standing" :value="$shown->standing !== null ? MembershipWords::standing($shown->standing) : 'No membership'" data-testid="personStanding" />
            <x-facts.fact label="Plan" :value="$shown->plan?->name ?? '—'" data-testid="personPlan" />
            <x-facts.fact label="Paid through" :value="MembershipWords::day($shown->paidThrough)" data-testid="personPaidThrough" />
        </x-facts>
    </x-card>

    <x-card title="Recurring" id="recurringTitle" testid="personRecurring" class="mb-3" flush>
        @if ($holdingsRefused !== null)
            <div class="card-body"><x-refusal :refusal="$holdingsRefused" /></div>
        @elseif ($holdings === [])
            <x-empty testid="noRecurring">Nothing recurs for {{ $shown->displayName }} now.</x-empty>
        @else
            <x-table label="What recurs for {{ $shown->displayName }}" :headings="['Name', 'Unit', 'Charged', 'Status', 'Paid through', 'Next']">
                @foreach ($holdings as $holding)
                    <tr data-testid="recurringItem">
                        <td>{{ $holding->item->name }}</td>
                        <td>{{ $holding->unit !== null ? ItemWords::unit($holding->unit) : '—' }}</td>
                        <td>{{ ItemWords::term($holding->term) }}</td>
                        <td><span class="badge {{ ItemWords::stateBadge($holding->state) }}">{{ ItemWords::state($holding->state) }}</span></td>
                        <td>{{ MembershipWords::day($holding->paidThrough) }}</td>
                        <td>{{ ItemWords::next($holding) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>

    <x-card title="Registrations" id="registrationsTitle" testid="personRegistrations" flush>
        @if ($registrationsRefused !== null)
            <div class="card-body"><x-refusal :refusal="$registrationsRefused" /></div>
        @elseif ($registrations === [])
            <x-empty icon="calendar-event" testid="noRegistrations">{{ $shown->displayName }} is not registered for anything upcoming.</x-empty>
        @else
            <x-table label="Upcoming registrations of {{ $shown->displayName }}" :headings="['Event', 'Starts', 'Status']">
                @foreach ($registrations as $registration)
                    <tr data-testid="personRegistration">
                        <td><a href="{{ route('events.event', ['eventId' => $registration->eventId]) }}">{{ $registration->eventTitle }}</a></td>
                        <td>{{ $registration->mayCancelUntil !== null ? $moments->show($registration->mayCancelUntil) : '—' }}</td>
                        <td>{{ RegistrationsReader::stateWords($registration->state) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>
</x-layouts.portal>
