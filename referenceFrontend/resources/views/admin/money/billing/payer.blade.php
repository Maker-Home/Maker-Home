{{--
    The Billing tab of one person's page (App\Http\Controllers\Admin\Money\Billing\ShowPayerBilling, PAY-32,
    ADM-2, PAY-6, PAY-33, MIG-27, R636), under the person's head and tabs: their billing whole, as the member's
    own Billing page shows it, in the admin's words. $person and $account as read, the head's
    permissions ($maySuspend, $mayResetSecondFactor, $mayMerge), $currentPerson, what the caller may do, for the tabs, and $holds why each membership's renewal is on hold, by the membership's
    id, null where it could not be read, $freeMonths the free months each membership read has left, by its id, $terms the plan's term of each with any left, and $tags each membership's version tag as read, by its id, which its
    row's presses carry (App\Support\Admin\RecordTags), null where it was not read. The summary gives the
    billing day, the next charge with each of its lines and, under them, the taxes they include by name, what is owed now, what of it is overdue and the
    credit, and leads to their account. Under it the saved card ($method): the hints the payment company gave, the payment company that keeps it,
    when it expires and whether it runs out before the next renewal, or that none is saved. Each thing billed
    to them is a row: what it is, its term, the
    last day paid for, the next day it falls due, how it is billed and how it stands. A membership
    offers Bill by invoice, one press that the row's other press undoes, or Charge the saved method, an
    "are you sure" box, since a charge on the next billing day cannot be undone once it has come; one held for a term
    refunded or voided says so and offers Resume renewal, which asks a reauthentication; each is drawn
    disabled for a person who may not run billing ($mayRun). A membership with free months left says how
    many, leading to its page, and what they do on its plan's term, with the day it renews on a yearly
    plan as the server gives it (PAY-73). Each line of the next charge is followed by the changes that made
    its price, a free month among them, each by the server's words and amount. A
    refusal is drawn in the row it is about. Then their recurring items, ended ones included ($recurring),
    their invoices ($invoices), with Billed to and the legal name the invoice keeps where the answer gives it,
    their payments ($payments), each saying where more are not shown ($moreRecurring, $moreInvoices,
    $morePayments), the invoices and the payments with a link to the admin's list of them, drawn disabled
    without the permission to list them ($mayListInvoices, $mayListPayments), and, only where one is open, their failed payments ($cases); each row is a link
    to its record's admin page, and none of these cards has a press. A list the API refused is drawn in its
    card's place: the sentence that the caller can't see it where it was withheld, or the server's refusal
    ($methodsRefused, $recurringRefused, $invoicesRefused, $paymentsRefused, $casesRefused).
--}}
@use('App\ApiClient\InvoiceLineType')
@use('App\ApiClient\RenewalHoldReason')
@use('App\Http\Controllers\Admin\Money\Billing\ShowPayerBilling')
@use('App\Http\Controllers\Portal\Payments\PaymentWords')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Admin\PersonTabs')
<x-layouts.admin :title="$person->displayName">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.people.head', [
        'tabs' => PersonTabs::of($person, $currentPerson),
        'maySuspend' => $maySuspend,
        'mayReset' => $mayResetSecondFactor,
        'signInsRevocable' => $signInsRevocable,
        'mayMerge' => $mayMerge,
    ])

    <x-tab-panel>
        @include('admin.shared.done')
        <x-split>
            <x-slot:side>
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
                    <a class="btn btn-outline-secondary" href="{{ route('admin.accounts.show', ['personId' => $person->id]) }}" data-testid="toAccount">Account</a>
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
                        <p class="mb-1 text-secondary" data-testid="savedCardCompany">Saved with {{ $method->pluginName }}</p>
                        @if ($method->expiryMonth !== null && $method->expiryYear !== null)
                            <p class="mb-1 text-secondary">Expires {{ sprintf('%02d/%d', $method->expiryMonth, $method->expiryYear) }}</p>
                        @endif
                        @if ($method->runsOutBeforeNextRenewal)
                            <p class="mb-0 text-warning" data-testid="savedCardRunsOut">Runs out before the next renewal.</p>
                        @endif
                    @endif
                </x-card>
            </x-slot:side>
            <x-card title="What is billed" id="thingsTitle" part="billedList" flush testid="billedThings">
                @if ($account->things === [])
                    <x-empty testid="noThings">Nothing is billed to {{ $person->displayName }}.</x-empty>
                @else
                    <x-table label="What is billed" :headings="['What', 'Paid through', 'Next due', 'Billed by', 'Status', '']" actions>
                        @foreach ($account->things as $thing)
                            @php
                                $isMembership = $thing->type === InvoiceLineType::MembershipTerm;
                                $reasons = $isMembership ? ($holds[$thing->forId] ?? null) : null;
                                $rowTag = $isMembership ? \App\Support\Admin\RecordTags::forForm(request(), ShowPayerBilling::formFor($thing->forId), $tags[$thing->forId] ?? null) : '';
                            @endphp
                            <tr data-testid="billedThing">
                                <td>
                                    <div>@if ($isMembership)<a href="{{ route('admin.memberships.show', ['membershipId' => $thing->forId]) }}">{{ $thing->words }}</a>@else{{ $thing->words }}@endif</div>
                                    <div class="text-secondary small">{{ MoneyWords::lineType($thing->type) }}@if ($thing->termStartsOn !== null), this term {{ MembershipWords::day($thing->termStartsOn) }} to {{ MembershipWords::day($thing->termEndsOn) }}@endif</div>
                                    @if (($freeMonths[$thing->forId] ?? 0) > 0)
                                        <div class="small" data-testid="freeMonthsLeft"><a href="{{ route('admin.memberships.show', ['membershipId' => $thing->forId]) }}">{{ \App\Support\Portal\FreeMonthWords::left($freeMonths[$thing->forId], $terms[$thing->forId] ?? null, $thing->nextChargedOn, 'their') }}</a></div>
                                    @endif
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
                                        @include('admin.shared.formRefusal', ['form' => ShowPayerBilling::formFor($thing->forId)])
                                        <div class="btn-list flex-nowrap">
                                            @if ($thing->renewsByInvoice)
                                                <x-permitted-action :when="$mayRun" label="Charge the saved method" testid="chargeSavedMethod" small>
                                                    <x-confirm-action :id="'bySaved'.$thing->forId" testid="chargeSavedMethod" label="Charge the saved method" tone="primary" small
                                                                      :title="'Charge '.$thing->words.' to the saved method?'" confirm="Charge the saved method"
                                                                      :action="route('admin.billing.bySavedMethod', ['personId' => $person->id, 'membershipId' => $thing->forId])" :target="\App\Http\Controllers\Admin\Money\Billing\ShowPayerBilling::BILLED"
                                                                      :etag="$rowTag">
                                                        <p class="text-secondary">From its next billing day, what falls due is charged to {{ $person->displayName }}'s saved payment method. Nothing is charged now.</p>
                                                    </x-confirm-action>
                                                </x-permitted-action>
                                            @else
                                                <x-permitted-action :when="$mayRun" label="Bill by invoice" testid="billByInvoice" small>
                                                    <form method="post" action="{{ route('admin.billing.byInvoice', ['personId' => $person->id, 'membershipId' => $thing->forId]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Money\Billing\ShowPayerBilling::BILLED }}">
                                                        @csrf
                                                        <x-record-tag :etag="$rowTag" />
                                                        <button type="submit" class="btn btn-sm btn-outline-primary" data-testid="billByInvoice">Bill by invoice</button>
                                                    </form>
                                                </x-permitted-action>
                                            @endif
                                            @if (array_filter($reasons ?? [], static fn (RenewalHoldReason|string $reason): bool => BillingWords::holdIsResumed($reason)) !== [])
                                                <x-permitted-action :when="$mayRun" label="Resume renewal" testid="resumeRenewal" small>
                                                    <x-confirm-action :id="'resume'.$thing->forId" testid="resumeRenewal" label="Resume renewal" tone="primary" small
                                                                      :title="'Resume renewal of '.$thing->words.'?'" confirm="Resume renewal"
                                                                      :action="route('admin.billing.resume', ['personId' => $person->id, 'membershipId' => $thing->forId])" :target="\App\Http\Controllers\Admin\Money\Billing\ShowPayerBilling::BILLED"
                                                                      :etag="$rowTag">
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
            <x-card title="Recurring items" id="recurringItemsTitle" flush testid="payerRecurring">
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
                                <td><span class="badge {{ ItemWords::stateBadge($holding->state) }}">{{ ItemWords::state($holding->state) }}</span></td>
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
                                    <span class="{{ MoneyWords::invoiceBadge($invoice->state) }}">{{ MoneyWords::invoiceState($invoice->state) }}</span>
                                    @if ($invoice->overdue)
                                        <span class="badge bg-danger-lt" data-testid="invoiceOverdue">Overdue</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                    @if ($moreInvoices)
                        <div class="card-body d-flex flex-wrap align-items-center gap-2" data-testid="moreInvoices">
                            <span class="text-secondary">Older invoices are not shown here.</span>
                            <x-permitted-action :when="$mayListInvoices" label="Their invoices" testid="theirInvoices">
                                <a class="btn btn-outline-secondary" href="{{ route('admin.invoices.index', ['personId' => $person->id]) }}" data-testid="theirInvoices">Their invoices</a>
                            </x-permitted-action>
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
                                        <span class="badge bg-warning-lt ms-1" data-testid="awaitingDecision">Waiting for a decision</span>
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
                            <x-permitted-action :when="$mayListPayments" label="Their payments" testid="theirPayments">
                                <a class="btn btn-outline-secondary" href="{{ route('admin.payments.index', ['personId' => $person->id]) }}" data-testid="theirPayments">Their payments</a>
                            </x-permitted-action>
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
                                    <td><span class="{{ BillingWords::caseBadge($case->standing) }}">{{ BillingWords::caseStanding($case->standing) }}</span></td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                </x-card>
            @endif
        </x-split>
    </x-tab-panel>
</x-layouts.admin>
