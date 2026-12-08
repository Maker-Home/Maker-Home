{{--
    One person on the family account, as an adult on it sees them
    (App\Http\Controllers\Portal\Household\ShowHouseholdPerson): their standing, plan and last paid day as
    their record answers them ($shown); what recurs for them now ($holdings), each with its unit, how often
    it is charged, its status, its last paid day and what comes next; and the registrations they have
    coming ($registrations), each leading to its event, with when its first meeting starts and how it
    stands. A list the API refused says so in its place ($holdingsRefused, $registrationsRefused). A
    registration the signed-in person made and paid for this person, while it may be canceled ($cancels, by
    its id: what is given back and the box's key), has "Cancel registration" behind a box that says what is given back,
    sent once and acting in place: it redraws the list of registrations, with the server's refusal above it
    (App\Http\Controllers\Portal\Household\CancelHouseholdRegistration). On a phone the table is a stack
    of blocks, with Cancel registration last in its row's block.
--}}
@use('App\Http\Controllers\Portal\Household\CancelHouseholdRegistration')
@use('App\Support\Admin\IdempotencyKeys')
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
            <x-facts.fact label="Paid through" :value="MembershipWords::personPaidThrough($shown)" data-testid="personPaidThrough" />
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
                        <td><x-status :tone="ItemWords::stateTone($holding->state)">{{ ItemWords::state($holding->state) }}</x-status></td>
                        <td>{{ MembershipWords::day($holding->paidThrough) }}</td>
                        <td>{{ ItemWords::next($holding) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>

    <x-card title="Registrations" id="registrationsTitle" part="personRegistrationsList" testid="personRegistrations" flush>
        <x-kept-line :of="\App\Http\Controllers\Portal\Registrations\Cancellations::REFUNDED" card testid="refunded" />
        @if (CancelHouseholdRegistration::refusalOf($faults) !== null)
            <div class="card-body pb-0" data-testid="cancelRefused"><x-refusal :refusal="CancelHouseholdRegistration::refusalOf($faults)" /></div>
        @endif
        @if ($registrationsRefused !== null)
            <div class="card-body"><x-refusal :refusal="$registrationsRefused" /></div>
        @elseif ($registrations === [])
            <x-empty icon="calendar-event" testid="noRegistrations">{{ $shown->displayName }} is not registered for anything upcoming.</x-empty>
        @else
            <x-table label="Upcoming registrations of {{ $shown->displayName }}" :headings="['Event', 'Starts', 'Status', 'Actions']" actions>
                @foreach ($registrations as $registration)
                    <tr data-testid="personRegistration">
                        <td><a href="{{ route('events.event', ['eventId' => $registration->event->id]) }}">{{ $registration->event->name }}</a></td>
                        <td>{{ $registration->mayCancelUntil !== null ? $moments->show($registration->mayCancelUntil) : '—' }}</td>
                        <td>{{ RegistrationsReader::stateWords($registration->state) }}</td>
                        <td class="text-end">
                            @if (($cancels[$registration->id] ?? null) !== null)
                                <x-confirm-action :id="'cancel'.$registration->id" testid="householdCancel" label="Cancel registration" :title="'Cancel the registration of '.$shown->displayName.' for '.$registration->event->name.'?'"
                                                  confirm="Cancel the registration" keep-label="Keep the registration" small level="3"
                                                  :action="route('portal.household.person.cancel', ['personId' => $shown->id, 'eventRegistrationId' => $registration->id])"
                                                  target="personRegistrationsList"
                                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), CancelHouseholdRegistration::form($registration->id), $registration->etag)">
                                    <x-slot:fields>
                                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $cancels[$registration->id]['key'] }}">
                                    </x-slot:fields>
                                    <p class="mb-0" data-testid="householdGivenBack">{{ $cancels[$registration->id]['givenBack'] }}</p>
                                </x-confirm-action>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>
</x-layouts.portal>
