{{--
    The member's Billing page (App\Http\Controllers\Portal\Payments\ShowPayments): first, beside each other
    where the screen is wide enough, the membership's card with its buttons (portal.payments.membership), what
    they owe with the next charge and each of its lines, followed by the changes that made its price (a free
    month among them, by the server's words and amount), and, under its lines, the taxes they include by name, and the saved card with the payment company that keeps it with Replace and Remove, or Add card; then, for the
    payer of a plan that covers more than one person, the people on the plan (portal.membership.people); then
    each invoice still owed on, under its heading the line that it was raised for the household's former payer
    where it passed to this person ($invoice->reassigned), with the forms that pay it (portal.payments.payForms),
    the reference leading to the invoice's own page; and the invoices, each leading to its page by its
    reference, and the payments, which are the receipts. A membership canceled ($canceled) is said to be charged no more, with
    the day it ends, and a change of plan scheduled for the next billing day ($scheduledPlan) is named with its
    day. The sentence that says what was done is at the top, and the API's refusal of the forms that cancel or
    keep the membership is in the membership's card. Each invoice and each receipt listed says Billed to with the
    legal name it keeps, where the answer gives it (MEM-13). Every form works with script switched off; typing a card, on the checkout page
    the forms lead to, does not. A read the API refused says so in its place.

    Last, the card Reimbursements ($reimbursements, PAY-74, PAY-78, the part ShowPayments::REIMBURSEMENTS): the
    person's own requests, newest first, each its amount (with what was approved where it differs), what it was
    for with its class where it names one, its way, where it stands and the treasurer's reason, and Withdraw behind
    the kit's "are you sure" beside one that waits; then Ask for a reimbursement, which opens its form in the modal
    (portal.reimbursements.ask) and is drawn disabled with the kit's sentence for a person who may not ask. Both
    redraw the card in place.

    Remove the card acts in place (public/assets/parts.js), redrawing the saved card and To pay, the parts
    ShowPayments::METHOD; Keep membership redraws the membership's card, with its refusal, and What you owe
    (ShowPayments::MEMBERSHIP); End and Stop on the card Recurring redraw it and What you owe
    (ShowPayments::RECURRING). Add card, Replace the card, Pay with your saved card and Pay with a new card
    each start a checkout or a charge, so each is marked a page of its own (data-mh-page). Each form that starts a
    checkout draws the ways to pay offered for it where there is more than one (<x-feature::billing.pay-with>, $methodChoice and
    $payChoices); ticking "Also save the card for renewals" shows those offered for saving it in their place
    (assets/formFits.js). Where that form was refused, its box is drawn as it was sent, so the ways to pay
    shown, and the one chosen, are those the member left.
--}}
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyAmount')
@use('App\Http\Controllers\Portal\Payments\ShowPayments')
@use('App\Http\Controllers\Portal\Payments\PaymentWords')
@use('App\ApiClient\Relationship')
@use('App\Support\InstructorPay\ReimbursementWords')
@php
    $money = static fn (\App\ApiClient\Money $amount): string => MoneyAmount::shown($amount->amount, $amount->currency);
@endphp
<x-layouts.portal :title="ShowPayments::TITLE">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ShowPayments::TITLE" />

    <x-grid>
        @include('portal.payments.membership')
        <x-card title="What you owe" id="owedTitle" part="paymentsOwedCard" testid="paymentsOwed">
            @if ($accountRefused !== null)
                <x-refusal :refusal="$accountRefused" />
            @else
                <dl class="row mb-0">
                    <dt class="col-7">You owe</dt>
                    <dd class="col-5 text-end" data-testid="paymentsOwedAmount">{{ $money($account->owed) }}</dd>
                    <dt class="col-7">Of that, overdue</dt>
                    <dd class="col-5 text-end" data-testid="paymentsOverdue">{{ $money($account->overdue) }}</dd>
                    <dt class="col-7">In credit</dt>
                    <dd class="col-5 text-end" data-testid="paymentsInCredit">{{ $money($account->inCredit) }}</dd>
                </dl>
                @if ($account->nextCharge !== null)
                    <h3 class="h4 mt-3">Next charge, on {{ MembershipWords::day($account->nextCharge->dueOn) }}</h3>
                    <ul class="list-unstyled mb-2" data-testid="paymentsNextCharge">
                        @foreach ($account->nextCharge->lines as $line)
                            <li class="d-flex justify-content-between"><span>{{ $line->words }}</span><span>{{ $money($line->total) }}</span></li>
                            @foreach ($line->priceChanges as $change)
                                <li class="d-flex justify-content-between ps-3 text-secondary" data-testid="paymentsNextChargePriceChange"><span>{{ $change->reason }}</span><span>{{ $money($change->amount) }}</span></li>
                            @endforeach
                        @endforeach
                    </ul>
                    @if ($account->nextCharge->taxes !== [])
                        <p class="text-secondary small ms-3 mb-2" data-testid="paymentsNextChargeTaxes">Includes
                            @foreach ($account->nextCharge->taxes as $tax)
                                <span data-testid="paymentsNextChargeTax">{{ $tax->name }} {{ $money($tax->amount) }}</span>{{ $loop->last ? '' : ',' }}
                            @endforeach
                        </p>
                    @endif
                    <p class="mb-0 fw-bold d-flex justify-content-between"><span>Total, tax included</span><span data-testid="paymentsNextChargeTotal">{{ $money($account->nextCharge->total) }}</span></p>
                @elseif ($canceled === null && $membership !== null && \App\Support\Portal\MembershipChoices::firstTermWaits($membership))
                    <p class="text-secondary mt-3 mb-0" data-testid="paymentsNoNextCharge">Nothing is due until your first term starts.</p>
                @elseif ($canceled === null)
                    <p class="text-secondary mt-3 mb-0" data-testid="paymentsNoNextCharge">Nothing is due to be charged next.</p>
                @endif
                @if ($scheduledPlan !== null)
                    <p class="text-secondary mt-3 mb-0" data-testid="paymentsPlanChange">Your plan changes to {{ $scheduledPlan->toPlan->name }} on {{ MembershipWords::day($scheduledPlan->effectiveOn) }}, and is charged at that plan's price from then.</p>
                @endif
                @if ($canceled !== null)
                    <p class="text-secondary mt-3 mb-0" data-testid="paymentsCanceled">{{ $account->nextCharge === null ? 'No further charges.' : 'Your membership is not charged again.' }} Your membership ends on {{ MembershipWords::day($canceled->endsOn) }}.</p>
                @endif
            @endif
        </x-card>

        <x-card title="Your saved card" id="methodTitle" part="savedCard" testid="paymentsMethod">
            @if ($faults->refusalFor(ShowPayments::METHOD_FORM) !== null)
                <x-refusal :refusal="$faults->refusalFor(ShowPayments::METHOD_FORM)" />
            @endif
            @if ($methodsRefused !== null)
                <x-refusal :refusal="$methodsRefused" />
            @elseif ($method === null)
                <p data-testid="paymentsNoMethod">No card is saved, so renewals are not charged by themselves. Save one to have them charged to it.</p>
                <form method="post" action="{{ route('portal.payments.saveMethod') }}" data-testid="saveMethodForm" data-mh-page>
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $methodKey }}">
                    <x-feature::billing.pay-with :choice="$methodChoice" />
                    <x-button variant="primary">Add card</x-button>
                </form>
            @else
                <p class="mb-1 fw-bold" data-testid="paymentsMethodHints">{{ PaymentWords::method($method->type, $method->brand, $method->lastFour) }}</p>
                <p class="mb-1 text-secondary" data-testid="paymentsMethodCompany">Saved with {{ $method->plugin->name }}</p>
                @if ($method->expiryMonth !== null && $method->expiryYear !== null)
                    <p class="mb-1 text-secondary">Expires {{ sprintf('%02d/%d', $method->expiryMonth, $method->expiryYear) }}</p>
                @endif
                @if ($method->expiresBeforeNextRenewal)
                    <p class="text-warning" data-testid="paymentsMethodExpires">This card expires before your next renewal. Replace it so the renewal goes through.</p>
                @endif
                <div class="d-flex flex-wrap gap-2 mt-3">
                    <form method="post" action="{{ route('portal.payments.replaceMethod') }}" data-testid="replaceMethodForm" data-mh-page>
                        @csrf
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $methodKey }}">
                        <x-feature::billing.pay-with :choice="$methodChoice" />
                        <x-button variant="primary">Replace the card</x-button>
                    </form>
                    <x-confirm-action id="removeMethod" testid="removeMethod" label="Remove the card" title="Remove your saved card?"
                                      confirm="Remove" :action="route('portal.payments.removeMethod', ['paymentMethodId' => $method->id])" method="delete" :target="\App\Http\Controllers\Portal\Payments\ShowPayments::METHOD">
                        <p class="mb-0">Renewals will no longer be charged to it. You then pay each one here when it falls due.</p>
                    </x-confirm-action>
                </div>
                <p class="form-hint mt-2 mb-0">You may be asked to confirm it is you before the card is replaced or removed. The card stays saved until a new one is.</p>
            @endif
        </x-card>
    </x-grid>

    @if ($planPeople !== null)
        @include('portal.membership.people', ['membership' => $membership, 'planPeople' => $planPeople])
    @endif

    <x-card title="To pay" id="toPayTitle" part="toPay" testid="paymentsToPay" flush>
        @if (ShowPayments::payRefusal($faults) !== null)
            <div class="card-body pb-0"><x-refusal :refusal="ShowPayments::payRefusal($faults)" /></div>
        @endif
        @if ($invoicesRefused !== null)
            <div class="card-body"><x-refusal :refusal="$invoicesRefused" /></div>
        @elseif ($toPay === [])
            <div class="card-body"><x-empty icon="inbox" testid="paymentsNothingToPay">Nothing is waiting to be paid.</x-empty></div>
        @else
            <div class="list-group list-group-flush">
                @foreach ($toPay as $invoice)
                    <div class="list-group-item" data-testid="invoiceToPay">
                        <p class="mb-1 fw-bold"><a href="{{ route('portal.payments.invoice', ['invoiceId' => $invoice->id]) }}" data-testid="invoiceToPayLink">Invoice {{ $invoice->reference }}</a>: {{ $money($invoice->owed) }} owed</p>
                        @if ($invoice->reassigned)
                            <p class="mb-1 text-secondary" data-testid="invoiceReassigned">Raised for the household's former payer. You owe it since you became the payer.</p>
                        @endif
                        <p class="mb-1">{{ implode(', ', array_map(static fn (\App\ApiClient\LedgerInvoiceLine $line): string => $line->words, $invoice->lines)) }}</p>
                        <p @class(['mb-2', 'text-danger' => $invoice->overdue, 'text-secondary' => ! $invoice->overdue])>{{ $invoice->overdue ? 'Overdue since' : 'Due' }} {{ MembershipWords::day($invoice->dueOn) }}</p>
                        @include('portal.payments.payForms', ['read' => $dues[$invoice->id] ?? null, 'keys' => $payKeys[$invoice->id] ?? [], 'payChoice' => $payChoices[$invoice->id] ?? \App\Services\Checkout\PaymentChoice::none(), 'fromInvoice' => false])
                    </div>
                @endforeach
            </div>
        @endif
    </x-card>

    <x-card title="Invoices" id="invoicesTitle" testid="paymentsInvoices" flush>
        @if ($invoicesRefused !== null)
            <div class="card-body"><x-refusal :refusal="$invoicesRefused" /></div>
        @elseif ($invoices === [])
            <div class="card-body"><x-empty icon="inbox" testid="paymentsNoInvoices">You have no invoices yet.</x-empty></div>
        @else
            <x-table label="Your invoices" :headings="['Invoice', 'For', 'Due', 'Total', 'Owed', 'Status']">
                @foreach ($invoices as $invoice)
                    <tr data-testid="invoice">
                        <td><a href="{{ route('portal.payments.invoice', ['invoiceId' => $invoice->id]) }}" data-testid="invoiceLink">{{ $invoice->reference }}</a>@if ($invoice->raisedFor !== null)<span class="d-block text-secondary" data-testid="billedTo">Billed to {{ $invoice->raisedFor->legalName }}</span>@endif</td>
                        <td>{{ implode(', ', array_map(static fn (\App\ApiClient\LedgerInvoiceLine $line): string => $line->words, $invoice->lines)) }}</td>
                        <td>{{ MembershipWords::day($invoice->dueOn) }}</td>
                        <td>{{ $money($invoice->total) }}</td>
                        <td>{{ $money($invoice->owed) }}</td>
                        <td>{{ PaymentWords::invoiceState($invoice->state) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>

    <x-card title="Payments and receipts" id="receiptsTitle" testid="paymentsReceipts" flush>
        @if ($paymentsRefused !== null)
            <div class="card-body"><x-refusal :refusal="$paymentsRefused" /></div>
        @elseif ($payments === [])
            <div class="card-body"><x-empty icon="inbox" testid="paymentsNoPayments">You have made no payments yet.</x-empty></div>
        @else
            <x-table label="Your payments" :headings="['Receipt', 'Received', 'Amount', 'Payment method', 'What it paid']">
                @foreach ($payments as $payment)
                    <tr data-testid="receipt">
                        <td>{{ $payment->reference }}@if ($payment->payerLegalName !== null)<span class="d-block text-secondary" data-testid="billedTo">Billed to {{ $payment->payerLegalName }}</span>@endif</td>
                        <td>{{ MembershipWords::day($payment->receivedOn) }}</td>
                        <td>{{ $money($payment->amount) }}@if ($payment->refunded->amount > 0)<span class="d-block text-secondary">{{ $money($payment->refunded) }} refunded</span>@endif</td>
                        <td>{{ PaymentWords::paidBy($payment->method) }}</td>
                        <td>{{ implode(', ', array_map(static fn (\App\ApiClient\LedgerPaidLine $line): string => $line->words.' ('.$money($line->amount).')', $payment->paidLines)) }}@if ($payment->leftAsCredit->amount > 0)<span class="d-block text-secondary">{{ $money($payment->leftAsCredit) }} kept as credit</span>@endif</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>
    <x-feature::billing.recurring from="payments" :target="\App\Http\Controllers\Portal\Payments\ShowPayments::RECURRING" />

    <x-card title="Reimbursements" id="reimbursementsTitle" part="billingReimbursements" testid="billingReimbursements">
        <p class="text-secondary">Bought something for the space? Ask to be paid back, with a picture of the receipt.</p>
        @if ($faults->form !== null && str_starts_with($faults->form, \App\Http\Controllers\Portal\Reimbursements\WithdrawReimbursement::FORM) && $faults->refusal !== null)
            <div data-testid="reimbursementsRefused"><x-refusal :refusal="$faults->refusal" /></div>
        @endif
        @if ($reimbursements['refused'] !== null)
            <x-refusal :refusal="$reimbursements['refused']" />
        @elseif ($reimbursements['requests'] === [])
            <x-empty icon="inbox" testid="noReimbursements">You have asked for no reimbursement.</x-empty>
        @else
            <ul class="list-unstyled mb-3" data-testid="reimbursementRequests">
                @foreach ($reimbursements['requests'] as $one)
                    @php($asked = $one['request'])
                    <li class="d-flex flex-wrap align-items-center gap-2 py-2 border-bottom" data-testid="reimbursementRequest">
                        <span class="fw-medium" data-testid="reimbursementAmount">{{ ReimbursementWords::amount($asked) }}</span>
                        <span class="flex-grow-1" data-testid="reimbursementAbout">{{ ReimbursementWords::about($asked) }}</span>
                        <span class="text-secondary small" data-testid="reimbursementMethod">{{ ReimbursementWords::method($asked) }}</span>
                        <x-status :tone="ReimbursementWords::tone($asked)" data-testid="reimbursementState">{{ ReimbursementWords::state($asked) }}</x-status>
                        @if ($asked->reason !== null)
                            <span class="w-100 text-secondary small" data-testid="reimbursementReason">{{ $asked->reason }}</span>
                        @endif
                        @if ($one['withdraw'] !== null)
                            <x-confirm-action :id="'withdrawReimbursement-'.$asked->id" testid="withdrawReimbursement" label="Withdraw" title="Withdraw this request?" confirm="Withdraw" method="delete"
                                              :action="$one['withdraw']" small :target="\App\Http\Controllers\Portal\Payments\ShowPayments::REIMBURSEMENTS" :etag="$one['etag']" />
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        <x-permitted-action operation="createReimbursementRequest" :relationships="[Relationship::Own]" :label="ShowPayments::ASK_FOR_REIMBURSEMENT" testid="askReimbursement">
            <x-button variant="primary" :href="route('portal.payments.reimbursements.new')" modal :target="\App\Http\Controllers\Portal\Payments\ShowPayments::REIMBURSEMENTS" testid="askReimbursement">{{ ShowPayments::ASK_FOR_REIMBURSEMENT }}</x-button>
        </x-permitted-action>
    </x-card>
</x-layouts.portal>
