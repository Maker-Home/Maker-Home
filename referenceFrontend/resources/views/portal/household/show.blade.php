{{--
    The family account (App\Http\Controllers\Portal\Household\ShowHousehold): its plan and who pays, and, for
    an adult on the account ($account is the payer's account, null where the API did not answer it), its
    standing, last paid day, what is owed and the next charge; then the people on it, each name a link to
    that person's page for an adult and plain words otherwise. A refusal of the account other than "not
    found" or one at the records is shown under the facts ($accountRefused). A person on no family account is told so.
--}}
@use('App\Http\Controllers\Portal\Household\ShowHousehold')
@use('App\Support\Admin\MembershipWords')
<x-layouts.portal :title="ShowHousehold::TITLE">
    <x-page-header :title="ShowHousehold::TITLE" />

    @if ($household === null)
        <x-card title="Your family account" id="householdTitle" testid="household">
            <x-empty icon="user" testid="noHousehold">You are not on a family account.</x-empty>
        </x-card>
    @else
        <x-card title="Your family account" id="householdTitle" testid="household" class="mb-3">
            <x-facts testid="householdFacts">
                <x-facts.fact label="Plan" :value="$household->plan?->name ?? 'None'" data-testid="householdPlan" />
                <x-facts.fact label="Paid by" :value="$household->payer->name" data-testid="householdPayer" />
                @if ($account !== null)
                    <x-facts.fact label="Standing" :value="$membership !== null ? MembershipWords::standing($membership->standing) : '—'" data-testid="householdStanding" />
                    <x-facts.fact :label="$membership !== null && \App\Support\Portal\MembershipChoices::firstTermWaits($membership) ? 'First term' : 'Paid through'" :value="$membership !== null && \App\Support\Portal\MembershipChoices::firstTermWaits($membership) ? MembershipWords::firstTermStarts($membership) : MembershipWords::day($membership?->paidThrough)" data-testid="householdPaidThrough" />
                    <x-facts.fact label="Owed" :value="MembershipWords::money($account->owed)" :attention="$account->overdue->amount > 0" data-testid="householdOwed" />
                    <x-facts.fact label="Next charge" :value="$account->nextCharge === null ? 'None' : [MembershipWords::money($account->nextCharge->total), MembershipWords::day($account->nextCharge->dueOn)]" data-testid="householdNextCharge" />
                @endif
            </x-facts>
            @if ($accountRefused !== null)
                <div class="mt-3" data-testid="householdAccountRefused"><x-refusal :refusal="$accountRefused" /></div>
            @endif
        </x-card>

        <x-card title="People" id="peopleTitle" testid="householdPeople" flush>
            <ul class="list-group list-group-flush">
                @foreach ($household->people as $member)
                    <li class="list-group-item" data-testid="householdPerson">
                        @if ($account !== null)
                            <a href="{{ route('portal.household.person', ['personId' => $member->id]) }}">{{ $member->name }}</a>
                        @else
                            {{ $member->name }}
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-card>
    @endif
</x-layouts.portal>
