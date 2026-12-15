{{--
    The Balance card that leads the Billing section of one person's page (App\Http\Controllers\Admin\People\ShowPerson,
    App\Http\Controllers\Admin\Money\Billing\PayerBillingReader, PAY-5, PAY-32, PAY-41), read from the account
    the section reads ($account), with no read of its own: Owed now; Overdue, the part of it past its due day,
    or None; Credit, kept as PAY-32 asks, or None; and Next charge, its total and day, each of its lines with
    the changes that made its price under it, and the taxes it includes, or "Nothing falls due". Its head holds
    Pay out credit, which opens the order to pay the credit out (App\Http\Controllers\Admin\Money\Accounts\ShowOrderPayout),
    drawn disabled with why while they have no credit ($inCredit), and Create an invoice, which opens the form
    that raises one for them (App\Http\Controllers\Admin\Money\Invoices\ShowRaiseInvoice); each opens in a
    modal, names the parts PayerBillingReader::ACTS, and is drawn disabled for a caller who may not make its
    call (orderCreditPayout, raiseInvoice). Each save leads on to the page of what it made, which goes back to
    this tab. It is the part personBalance, which a press of a billed row redraws too (PayerBillingReader::BILLED).
--}}
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $payoutWhyOff = match (true) {
        ! $currentPerson->mayCall('orderCreditPayout') => \App\Support\Kit\NoPermission::WORDS,
        ! $inCredit => 'They have no credit to pay out.',
        default => null,
    };
@endphp
<x-card title="Balance" id="balanceTitle" part="personBalance" testid="balance">
    <x-slot:actions>
        <x-permitted-action operation="orderCreditPayout" :when="$payoutWhyOff === null" :words="$payoutWhyOff ?? ''" label="Pay out credit" testid="payOut" small>
            <x-button small :href="route('admin.accounts.payout', ['personId' => $person->id])" modal :target="\App\Http\Controllers\Admin\Money\Billing\PayerBillingReader::ACTS" testid="payOut">Pay out credit</x-button>
        </x-permitted-action>
        <x-button small :href="route('admin.invoices.create', ['personId' => $person->id])" modal :target="\App\Http\Controllers\Admin\Money\Billing\PayerBillingReader::ACTS" operation="raiseInvoice" testid="raiseInvoice">Create an invoice</x-button>
    </x-slot:actions>
    <dl class="mb-0">
        <dt>Owed now</dt><dd data-testid="owed">{{ MoneyWords::money($account->owed) }}</dd>
        <dt>Overdue</dt><dd data-testid="overdue">{{ MoneyWords::isNothing($account->overdue) ? 'None' : MoneyWords::money($account->overdue) }}</dd>
        <dt>Credit</dt><dd data-testid="inCredit">{{ MoneyWords::isNothing($account->inCredit) ? 'None' : MoneyWords::money($account->inCredit) }}</dd>
        <dt>Next charge</dt>
        <dd class="mb-0" data-testid="nextCharge">
            @if ($account->nextCharge !== null)
                {{ MoneyWords::money($account->nextCharge->total) }} on {{ MembershipWords::day($account->nextCharge->dueOn) }}
                <ul class="list-unstyled mb-0 small" data-testid="nextChargeLines">
                    @foreach ($account->nextCharge->lines as $line)
                        <li class="d-flex justify-content-between gap-2" data-testid="nextChargeLine"><span>{{ $line->words }}</span><span>{{ MoneyWords::money($line->total) }}</span></li>
                        @foreach ($line->priceChanges as $change)
                            <li class="d-flex justify-content-between gap-2 ps-3 text-secondary" data-testid="nextChargePriceChange"><span>{{ $change->reason }}</span><span>{{ MoneyWords::money($change->amount) }}</span></li>
                        @endforeach
                    @endforeach
                </ul>
                @if ($account->nextCharge->taxes !== [])
                    <div class="text-secondary small" data-testid="nextChargeTaxes">Includes
                        @foreach ($account->nextCharge->taxes as $tax)
                            <span data-testid="nextChargeTax">{{ $tax->name }} {{ MoneyWords::money($tax->amount) }}</span>{{ $loop->last ? '' : ',' }}
                        @endforeach
                    </div>
                @endif
            @else
                Nothing falls due
            @endif
        </dd>
    </dl>
</x-card>
