{{--
    The side column of the Billing section of one person's page (admin.money.billing.payer, which says what
    each card holds): the summary, the part billingSummary, which leads to their account, and the saved card.
--}}
@use('App\Http\Controllers\Portal\Payments\PaymentWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
<x-card title="Summary" id="summaryTitle" part="billingSummary" testid="summary">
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
        @if ($account->nextCharge !== null)
            <dd>
                <ul class="list-unstyled mb-0" data-testid="nextChargeLines">
                    @foreach ($account->nextCharge->lines as $line)
                        <li class="d-flex justify-content-between gap-2" data-testid="nextChargeLine"><span>{{ $line->words }}</span><span>{{ MoneyWords::money($line->total) }}</span></li>
                        @foreach ($line->priceChanges as $change)
                            <li class="d-flex justify-content-between gap-2 ps-3 text-secondary" data-testid="nextChargePriceChange"><span>{{ $change->reason }}</span><span>{{ MoneyWords::money($change->amount) }}</span></li>
                        @endforeach
                    @endforeach
                </ul>
            </dd>
            @if ($account->nextCharge->taxes !== [])
                <dd class="text-secondary small ms-3" data-testid="nextChargeTaxes">Includes
                    @foreach ($account->nextCharge->taxes as $tax)
                        <span data-testid="nextChargeTax">{{ $tax->name }} {{ MoneyWords::money($tax->amount) }}</span>{{ $loop->last ? '' : ',' }}
                    @endforeach
                </dd>
            @endif
        @endif
        <dt>Owed now</dt><dd data-testid="owed">{{ MoneyWords::money($account->owed) }}</dd>
        <dt>Overdue</dt><dd data-testid="overdue">{{ MoneyWords::isNothing($account->overdue) ? 'None' : MoneyWords::money($account->overdue) }}</dd>
        <dt>Credit</dt><dd data-testid="inCredit">{{ MoneyWords::isNothing($account->inCredit) ? 'None' : MoneyWords::money($account->inCredit) }}</dd>
    </dl>
    <x-button :href="route('admin.accounts.show', ['personId' => $person->id])" testid="toAccount">Account</x-button>
</x-card>
<x-card title="Saved card" id="savedCardTitle" testid="savedCard">
    @if (is_string($methodsRefused))
        <x-empty testid="savedCardHidden">{{ $methodsRefused }}</x-empty>
    @elseif ($methodsRefused !== null)
        <x-refusal :refusal="$methodsRefused" />
    @elseif ($method === null)
        <p class="mb-0" data-testid="noSavedCard">No saved card.</p>
    @else
        <p class="mb-1 fw-bold" data-testid="savedCardHints">{{ PaymentWords::method($method->type, $method->brand, $method->lastFour) }}</p>
        <p class="mb-1 text-secondary" data-testid="savedCardCompany">Saved with {{ $method->plugin->name }}</p>
        @if ($method->expiryMonth !== null && $method->expiryYear !== null)
            <p class="mb-1 text-secondary">Expires {{ sprintf('%02d/%d', $method->expiryMonth, $method->expiryYear) }}</p>
        @endif
        @if ($method->runsOutBeforeNextRenewal)
            <p class="mb-0 text-warning" data-testid="savedCardRunsOut">Runs out before the next renewal.</p>
        @endif
    @endif
</x-card>
