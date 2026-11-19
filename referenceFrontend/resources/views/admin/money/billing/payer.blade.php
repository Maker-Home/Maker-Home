{{--
    The Billing tab of one person's page (App\Http\Controllers\Admin\Money\Billing\ShowPayerBilling, ADM-2,
    PAY-6, PAY-33, MIG-27, R636), under the person's head and tabs: $person and $account as read, the head's
    permissions ($mayViewAccount, $maySuspend, $mayResetSecondFactor, $mayMerge), and $holds why each membership's renewal is on hold, by the membership's
    id, null where it could not be read. The summary gives the billing day and what falls
    due next, and leads to their account. Each thing billed to them is a row: what it is, its term, the
    last day paid for, the next day it falls due, how it is billed and how it stands. A membership
    offers Bill by invoice or Charge the saved method, each an "are you sure" box, and one held for a term
    refunded or voided says so and offers Resume renewal, which asks a reauthentication; each is drawn
    disabled for a person who may not run billing ($mayRun). A
    refusal is drawn above the row it is about.
--}}
@use('App\ApiClient\InvoiceLineType')
@use('App\ApiClient\RenewalHoldReason')
@use('App\Http\Controllers\Admin\Money\Billing\ShowPayerBilling')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Admin\PersonTabs')
<x-layouts.admin :title="$person->displayName">
    @include('admin.people.head', [
        'tabs' => PersonTabs::of($person, $mayViewAccount),
        'maySuspend' => $maySuspend && $person->suspended !== null,
        'mayReset' => $person->secondFactorSetUp === true && $mayResetSecondFactor,
        'mayMerge' => $mayMerge,
    ])

    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => 'suspend'])
    @include('admin.shared.formRefusal', ['form' => 'reinstate'])
    @foreach ($holds as $membershipId => $reasons)
        @include('admin.shared.formRefusal', ['form' => ShowPayerBilling::formFor($membershipId)])
    @endforeach
    <x-split>
        <x-slot:side>
            <x-card title="Summary" id="summaryTitle" testid="summary">
                <dl class="mb-0">
                    <dt>Billing day</dt><dd data-testid="billingDay">{{ $account->billingDay !== null ? 'Counted from '.MembershipWords::day($account->billingDay) : 'None yet' }}</dd>
                    <dt>Next charge</dt>
                    <dd data-testid="nextCharge">
                        @if ($account->nextCharge !== null)
                            {{ MoneyWords::money($account->nextCharge->total) }} on {{ MembershipWords::day($account->nextCharge->dueOn) }}
                        @else
                            Nothing falls due
                        @endif
                    </dd>
                    <dt>Owed now</dt><dd data-testid="owed">{{ MoneyWords::money($account->owed) }}</dd>
                </dl>
                <a class="btn btn-outline-secondary" href="{{ route('admin.accounts.show', ['personId' => $person->id]) }}" data-testid="toAccount">Account</a>
            </x-card>
        </x-slot:side>
        <x-card title="What is billed" id="thingsTitle" flush testid="billedThings">
            @if ($account->things === [])
                <x-empty testid="noThings">Nothing is billed to {{ $person->displayName }}.</x-empty>
            @else
                <x-table label="What is billed" :headings="['What', 'Paid through', 'Next due', 'Billed by', 'Status', '']" actions>
                    @foreach ($account->things as $thing)
                        @php
                            $isMembership = $thing->type === InvoiceLineType::MembershipTerm;
                            $reasons = $isMembership ? ($holds[$thing->forId] ?? null) : null;
                        @endphp
                        <tr data-testid="billedThing">
                            <td>
                                <div>@if ($isMembership)<a href="{{ route('admin.memberships.show', ['membershipId' => $thing->forId]) }}">{{ $thing->words }}</a>@else{{ $thing->words }}@endif</div>
                                <div class="text-secondary small">{{ MoneyWords::lineType($thing->type) }}@if ($thing->termStartsOn !== null), this term {{ MembershipWords::day($thing->termStartsOn) }} to {{ MembershipWords::day($thing->termEndsOn) }}@endif</div>
                                @foreach ($reasons ?? [] as $reason)
                                    <div class="text-warning small" data-testid="holdReason">{{ BillingWords::holdReason($reason) }}</div>
                                @endforeach
                            </td>
                            <td>{{ MembershipWords::day($thing->paidThrough, 'Nothing yet') }}</td>
                            <td>{{ MembershipWords::day($thing->nextDueOn, 'No more') }}</td>
                            <td data-testid="billedBy">{{ $thing->renewsByInvoice ? 'Invoice, paid by hand' : 'Saved payment method' }}</td>
                            <td>{{ $thing->state }}</td>
                            <td>
                                @if ($isMembership)
                                    <div class="btn-list flex-nowrap">
                                        @if ($thing->renewsByInvoice)
                                            <x-permitted-action :when="$mayRun" label="Charge the saved method" testid="chargeSavedMethod" small>
                                                <x-confirm-action :id="'bySaved'.$thing->forId" testid="chargeSavedMethod" label="Charge the saved method" tone="primary" small
                                                                  :title="'Charge '.$thing->words.' to the saved method?'" confirm="Charge the saved method"
                                                                  :action="route('admin.billing.bySavedMethod', ['personId' => $person->id, 'membershipId' => $thing->forId])">
                                                    <p class="text-secondary">From its next billing day, what falls due is charged to {{ $person->displayName }}'s saved payment method. Nothing is charged now.</p>
                                                </x-confirm-action>
                                            </x-permitted-action>
                                        @else
                                            <x-permitted-action :when="$mayRun" label="Bill by invoice" testid="billByInvoice" small>
                                                <x-confirm-action :id="'byInvoice'.$thing->forId" testid="billByInvoice" label="Bill by invoice" tone="primary" small
                                                                  :title="'Bill '.$thing->words.' by invoice?'" confirm="Bill by invoice"
                                                                  :action="route('admin.billing.byInvoice', ['personId' => $person->id, 'membershipId' => $thing->forId])">
                                                    <p class="text-secondary">From its next billing day, what falls due is invoiced and sent to {{ $person->displayName }}, who pays it by cash, check or transfer. Nothing is charged to the saved method.</p>
                                                </x-confirm-action>
                                            </x-permitted-action>
                                        @endif
                                        @if (array_filter($reasons ?? [], static fn (RenewalHoldReason|string $reason): bool => BillingWords::holdIsResumed($reason)) !== [])
                                            <x-permitted-action :when="$mayRun" label="Resume renewal" testid="resumeRenewal" small>
                                                <x-confirm-action :id="'resume'.$thing->forId" testid="resumeRenewal" label="Resume renewal" tone="primary" small
                                                                  :title="'Resume renewal of '.$thing->words.'?'" confirm="Resume renewal"
                                                                  :action="route('admin.billing.resume', ['personId' => $person->id, 'membershipId' => $thing->forId])">
                                                    <p class="text-secondary">The next term is invoiced at the next billing run. You may be asked to confirm it is you.</p>
                                                </x-confirm-action>
                                            </x-permitted-action>
                                        @endif
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
        </x-card>
    </x-split>
</x-layouts.admin>
