{{--
    The cards of the main column of the Billing section of one person's page (App\Http\Controllers\Admin\People\ShowPerson,
    App\Http\Controllers\Admin\Money\Billing\PayerBillingReader, PAY-32, ADM-2, PAY-6, PAY-33, MIG-27, R636):
    their billing whole, as the member's own Billing page shows it, in the admin's words. $person and
    $account as read, and $holds why each membership's renewal is on hold, by the membership's
    id, null where it could not be read, $freeMonths the free months each membership read has left, by its id, $terms the plan's term of each with any left, and $tags each membership's version tag as read, by its id, which its
    row's presses carry (App\Support\Admin\RecordTags), null where it was not read. The saved card stands in the section's side column
    (admin.money.billing.payerSummary), and the summary of their money, which leads to their account, in the page's At a glance column
    (admin.people.summaryCard). The saved card ($method): the hints the payment company gave, the payment company that keeps it,
    when it expires and whether that is before the next renewal, or that none is saved. Each thing billed
    to them is a row: what it is, its term, the
    last day paid for, the next day it falls due, how it is billed and how it stands. A membership
    offers Bill by invoice, one press that the row's other press undoes, or Charge the saved method, an
    "are you sure" box, since a charge on the next billing day cannot be undone once it has come; one held for a term
    refunded or voided says so and offers Resume renewal, which asks a reauthentication; each is drawn
    disabled for a person who may not make the call it makes. A membership with free months left says how
    many, leading to its page, and what they do on its plan's term, with the day it renews on a yearly
    plan as the server gives it (PAY-73). Each line of the next charge is followed by the changes that made
    its price, a free month among them, each by the server's words and amount. A
    refusal is drawn in the row it is about. Then their recurring items, ended ones included ($recurring),
    their invoices ($invoices), with Billed to and the legal name the invoice keeps where the answer gives it,
    their payments ($payments), each saying where more are not shown ($moreRecurring, $moreInvoices,
    $morePayments), the invoices and the payments with a link to the admin's list of them, drawn disabled
    for a person who may not list them, and, only where one is open, their failed payments ($cases); each row is a link
    to its record's admin page, and none of these cards has a press. A list the API refused is drawn in its
    card's place: the sentence that the caller can't see it where it was withheld, or the server's refusal
    ($methodsRefused, $recurringRefused, $invoicesRefused, $paymentsRefused, $casesRefused).
--}}
@use('App\ApiClient\InvoiceLineType')
@use('App\ApiClient\RenewalHoldReason')
@use('App\Http\Controllers\Admin\Money\Billing\PayerBillingReader')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
<x-card title="What is billed" id="thingsTitle" part="billedList" flush testid="billedThings">
    @if ($account->things === [])
        <x-empty testid="noThings">Nothing is billed to {{ $person->displayName }}.</x-empty>
    @else
        <x-table label="What is billed" :headings="['What', 'Paid through', 'Next due', 'Billed by', 'Status', '']" actions>
            @foreach ($account->things as $thing)
                @php
                    $isMembership = $thing->type === InvoiceLineType::MembershipTerm;
                    $reasons = $isMembership ? ($holds[$thing->forId] ?? null) : null;
                    $rowTag = $isMembership ? \App\Support\Admin\RecordTags::forForm(request(), PayerBillingReader::formFor($thing->forId), $tags[$thing->forId] ?? null) : '';
                @endphp
                <tr data-testid="billedThing">
                    <td>
                        <div>@if ($isMembership)<a href="{{ route('admin.memberships.show', ['membershipId' => $thing->forId]) }}">{{ $thing->words }}</a>@else{{ $thing->words }}@endif</div>
                        <div class="text-secondary small">{{ MoneyWords::lineType($thing->type) }}@if ($thing->termStartsOn !== null), this term {{ lcfirst((string) MembershipWords::period($thing->termStartsOn, $thing->termEndsOn)) }}@endif</div>
                        @if (($freeMonths[$thing->forId] ?? 0) > 0)
                            <div class="small" data-testid="freeMonthsLeft"><a href="{{ route('admin.memberships.show', ['membershipId' => $thing->forId]) }}">{{ \App\Support\Portal\FreeMonthWords::left($freeMonths[$thing->forId], $terms[$thing->forId] ?? null, $thing->nextChargedOn, 'their') }}</a></div>
                        @endif
                        @foreach ($reasons ?? [] as $reason)
                            <div class="text-warning small" data-testid="holdReason">{{ BillingWords::holdReason($reason) }}</div>
                        @endforeach
                    </td>
                    @if (isset($firstTerms[$thing->forId]))
                        <td data-testid="firstTermAfter">{{ $firstTerms[$thing->forId] }}</td>
                        <td>—</td>
                    @else
                        <td>{{ MembershipWords::day($thing->paidThrough, 'Nothing yet') }}</td>
                        <td>{{ MembershipWords::day($thing->nextDueOn, 'No more') }}</td>
                    @endif
                    <td data-testid="billedBy">{{ $thing->renewsByInvoice ? 'Invoice, paid by hand' : 'Saved payment method' }}</td>
                    <td>{{ $thing->state }}</td>
                    <td>
                        @if ($isMembership)
                            @include('admin.shared.formRefusal', ['form' => PayerBillingReader::formFor($thing->forId)])
                            <div class="btn-list flex-nowrap">
                                @if ($thing->renewsByInvoice)
                                    <x-permitted-action operation="clearRenewalByInvoice" label="Charge the saved method" testid="chargeSavedPaymentMethod" small>
                                        <x-confirm-action :id="'bySaved'.$thing->forId" testid="chargeSavedPaymentMethod" label="Charge the saved method" tone="primary" small
                                                          :title="'Charge '.$thing->words.' to the saved method?'" confirm="Charge the saved method"
                                                          :action="route('admin.billing.bySavedMethod', ['personId' => $person->id, 'membershipId' => $thing->forId, ...($fromList ?? [])])" :target="\App\Http\Controllers\Admin\Money\Billing\PayerBillingReader::BILLED"
                                                          :etag="$rowTag">
                                            <x-slot:fields>@foreach (($fromList ?? []) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                                            <p class="text-secondary">From its next billing day, what falls due is charged to {{ $person->displayName }}'s saved payment method. Nothing is charged now.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                @else
                                    <x-permitted-action operation="setRenewalByInvoice" label="Bill by invoice" testid="billByInvoice" small>
                                        <form method="post" action="{{ route('admin.billing.byInvoice', ['personId' => $person->id, 'membershipId' => $thing->forId, ...($fromList ?? [])]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Money\Billing\PayerBillingReader::BILLED }}">
                                            @csrf
                                            @foreach (($fromList ?? []) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                                            <x-record-tag :etag="$rowTag" />
                                            <x-button small testid="billByInvoice">Bill by invoice</x-button>
                                        </form>
                                    </x-permitted-action>
                                @endif
                                @if (array_filter($reasons ?? [], static fn (RenewalHoldReason|string $reason): bool => BillingWords::holdIsResumed($reason)) !== [])
                                    <x-permitted-action operation="resumeRenewal" label="Resume renewal" testid="resumeRenewal" small>
                                        <x-confirm-action :id="'resume'.$thing->forId" testid="resumeRenewal" label="Resume renewal" tone="primary" small
                                                          :title="'Resume renewal of '.$thing->words.'?'" confirm="Resume renewal"
                                                          :action="route('admin.billing.resume', ['personId' => $person->id, 'membershipId' => $thing->forId, ...($fromList ?? [])])" :target="\App\Http\Controllers\Admin\Money\Billing\PayerBillingReader::BILLED"
                                                          :etag="$rowTag">
                                            <x-slot:fields>@foreach (($fromList ?? []) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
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
<x-card title="Recurring items" id="payerRecurringTitle" flush testid="payerRecurring">
    @if (is_string($recurringRefused))
        <x-empty testid="recurringHidden">{{ $recurringRefused }}</x-empty>
    @elseif ($recurringRefused !== null)
        <div class="card-body"><x-refusal :refusal="$recurringRefused" /></div>
    @elseif ($recurring === [])
        <x-empty testid="noRecurring">Nothing recurring, now or before.</x-empty>
    @else
        <x-table label="Recurring items" :headings="['Item', 'Unit', 'Status', 'Paid through']">
            @foreach ($recurring as $holding)
                <tr data-testid="payerRecurringItem">
                    <td><a href="{{ route('admin.store.recurring', ['recurringItemId' => $holding->id]) }}">{{ $holding->item->name }}</a></td>
                    <td>{{ $holding->unit !== null ? ItemWords::unit($holding->unit) : '—' }}</td>
                    <td><x-status :tone="ItemWords::stateTone($holding->state)">{{ ItemWords::state($holding->state) }}</x-status></td>
                    <td>{{ MembershipWords::day($holding->paidThrough) }}</td>
                </tr>
            @endforeach
        </x-table>
        @if ($moreRecurring)
            <p class="card-body text-secondary mb-0" data-testid="moreRecurring">More recurring items are not shown here.</p>
        @endif
    @endif
</x-card>
<x-card title="Invoices" id="invoicesTitle" flush testid="payerInvoices">
    @if (is_string($invoicesRefused))
        <x-empty testid="invoicesHidden">{{ $invoicesRefused }}</x-empty>
    @elseif ($invoicesRefused !== null)
        <div class="card-body"><x-refusal :refusal="$invoicesRefused" /></div>
    @elseif ($invoices === [])
        <x-empty testid="noInvoices">No invoices yet.</x-empty>
    @else
        <x-table label="Invoices" :headings="['Invoice', 'Due', 'Total', 'Owed', 'Status']">
            @foreach ($invoices as $invoice)
                <tr data-testid="payerInvoice">
                    <td>
                        <a href="{{ route('admin.invoices.show', ['invoiceId' => $invoice->id]) }}">{{ $invoice->reference }}</a>
                        @if ($invoice->raisedFor !== null)<span class="d-block text-secondary" data-testid="billedTo">Billed to {{ $invoice->raisedFor->legalName }}</span>@endif
                    </td>
                    <td>{{ MembershipWords::day($invoice->dueOn) }}</td>
                    <td>{{ MoneyWords::money($invoice->total) }}</td>
                    <td>{{ MoneyWords::money($invoice->owed) }}</td>
                    <td>
                        <x-status :tone="MoneyWords::invoiceTone($invoice->state)">{{ MoneyWords::invoiceState($invoice->state) }}</x-status>
                        @if ($invoice->overdue)
                            <x-status tone="danger" data-testid="invoiceOverdue">Overdue</x-status>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-table>
        @if ($moreInvoices)
            <div class="card-body d-flex flex-wrap align-items-center gap-2" data-testid="moreInvoices">
                <span class="text-secondary">Older invoices are not shown here.</span>
                <x-button :href="route('admin.invoices.index', ['personId' => $person->id])" testid="theirInvoices" operation="listInvoices">Their invoices</x-button>
            </div>
        @endif
    @endif
</x-card>
<x-card title="Payments" id="paymentsTitle" flush testid="payerPayments">
    @if (is_string($paymentsRefused))
        <x-empty testid="paymentsHidden">{{ $paymentsRefused }}</x-empty>
    @elseif ($paymentsRefused !== null)
        <div class="card-body"><x-refusal :refusal="$paymentsRefused" /></div>
    @elseif ($payments === [])
        <x-empty testid="noPayments">No payments yet.</x-empty>
    @else
        <x-table label="Payments" :headings="['Payment', 'Received', 'Method', 'Amount', 'Refunded']">
            @foreach ($payments as $payment)
                <tr data-testid="payerPayment">
                    <td>
                        <a href="{{ route('admin.payments.show', ['paymentId' => $payment->id]) }}">{{ $payment->reference }}</a>
                        @if ($payment->awaitingDecision)
                            <x-status tone="warning" class="ms-1" data-testid="awaitingDecision">Waiting for a decision</x-status>
                        @endif
                        @if ($payment->payerLegalName !== null)<span class="d-block text-secondary" data-testid="billedTo">Billed to {{ $payment->payerLegalName }}</span>@endif
                    </td>
                    <td>{{ MembershipWords::day($payment->receivedOn) }}</td>
                    <td>{{ MoneyWords::method($payment->method) }}</td>
                    <td>{{ MoneyWords::money($payment->amount) }}</td>
                    <td>{{ MoneyWords::isNothing($payment->refunded) ? '—' : MoneyWords::money($payment->refunded) }}</td>
                </tr>
            @endforeach
        </x-table>
        @if ($morePayments)
            <div class="card-body d-flex flex-wrap align-items-center gap-2" data-testid="morePayments">
                <span class="text-secondary">Older payments are not shown here.</span>
                <x-button :href="route('admin.payments.index', ['personId' => $person->id])" testid="theirPayments" operation="listPayments">Their payments</x-button>
            </div>
        @endif
    @endif
</x-card>
@if ($casesRefused !== null || $cases !== [])
    <x-card title="Failed payments" id="failedPaymentsTitle" flush testid="payerFailedPayments">
        @if (is_string($casesRefused))
            <x-empty testid="failedPaymentsHidden">{{ $casesRefused }}</x-empty>
        @elseif ($casesRefused !== null)
            <div class="card-body"><x-refusal :refusal="$casesRefused" /></div>
        @else
            <x-table label="Failed payments" :headings="['For', 'Owed', 'Status']">
                @foreach ($cases as $case)
                    <tr data-testid="payerFailedPayment">
                        <td><a href="{{ route('admin.recoveryCases.show', ['recoveryCaseId' => $case->id]) }}">{{ $case->words }}</a></td>
                        <td>{{ MoneyWords::money($case->owed) }}</td>
                        <td><x-status :tone="BillingWords::caseTone($case->status)">{{ BillingWords::caseStanding($case->status) }}</x-status></td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>
@endif
