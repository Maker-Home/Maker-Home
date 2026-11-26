{{--
    A person's account (App\Http\Controllers\Admin\Money\Accounts\ShowAccount, PAY-5, PAY-41): $person
    and $account as read. The header names the person and leads back to their page; its actions are
    Raise an invoice and Pay out credit (while they have some: $inCredit), each
    opening its form in a modal, and each drawn disabled for a person who may not make the call it makes. The
    summary says what they owe, how much of it is overdue and what they have in credit, with the ways to
    their invoices and payments, each list kept to them. $orders is every order to pay their credit out, a page of the API's list ($cursor its cursor),
    the refusal in its place where the API refused it, or null for a person who may not list them.
    $cases is a page of their cases of a failed payment ($casesCursor its cursor), its refusal, or null
    for a person who may not view them; Billing leads to their renewals.

    The head (#accountHead) and the summary (#accountSummary) are parts (public/assets/parts.js), which the
    two modals name (ShowAccount::HEAD); each save leads on to the page of what it made, the invoice or the
    order to pay out.
--}}
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Api\ShownRefusal')
<x-layouts.admin :title="$person->displayName.': account'">
    <div id="accountHead" data-mh-part>
        <x-page-header :title="$person->displayName.'\'s account'" :back="route('admin.people.show', ['personId' => $person->id])" :back-label="$person->displayName">
            <x-slot:actions>
                <div class="btn-list">
                    <x-permitted-action operation="raiseInvoice" label="Create an invoice" testid="raiseInvoice">
                        <a class="btn btn-outline-primary" href="{{ route('admin.invoices.create', ['personId' => $person->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Accounts\ShowAccount::HEAD }}" data-testid="raiseInvoice">Create an invoice</a>
                    </x-permitted-action>
                    @if ($inCredit)
                        <x-permitted-action operation="orderCreditPayout" label="Pay out credit" testid="payOut">
                            <a class="btn btn-primary" href="{{ route('admin.accounts.payout', ['personId' => $person->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Accounts\ShowAccount::HEAD }}" data-testid="payOut">Pay out credit</a>
                        </x-permitted-action>
                    @endif
                </div>
            </x-slot:actions>
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <x-split>
        <x-slot:side>
            <x-card title="Summary" id="summaryTitle" part="accountSummary" testid="summary">
                <dl class="mb-0">
                    <dt>Owed</dt><dd data-testid="owed">{{ MoneyWords::money($account->owed) }}</dd>
                    <dt>Of which overdue</dt><dd data-testid="overdue">{{ MoneyWords::money($account->overdue) }}</dd>
                    <dt>In credit</dt><dd class="mb-0" data-testid="inCredit">{{ MoneyWords::money($account->inCredit) }}</dd>
                </dl>
            </x-card>
            <x-card title="Records" id="recordsTitle" testid="records">
                <div class="btn-list">
                    <x-permitted-action operation="listInvoices" label="Their invoices" testid="theirInvoices">
                        <a class="btn btn-outline-secondary" href="{{ route('admin.invoices.index', ['personId' => $person->id]) }}" data-testid="theirInvoices">Their invoices</a>
                    </x-permitted-action>
                    <x-permitted-action operation="listPayments" label="Their payments" testid="theirPayments">
                        <a class="btn btn-outline-secondary" href="{{ route('admin.payments.index', ['personId' => $person->id]) }}" data-testid="theirPayments">Their payments</a>
                    </x-permitted-action>
                    <x-permitted-action operation="readAccount" :relationships="$relationships" label="Billing" testid="theirBilling">
                        <a class="btn btn-outline-secondary" href="{{ route('admin.billing.payer', ['personId' => $person->id]) }}" data-testid="theirBilling">Billing</a>
                    </x-permitted-action>
                </div>
            </x-card>
        </x-slot:side>
        @if ($cases !== null)
            <x-card title="Recovery cases" id="casesTitle" part="casesList" flush testid="recoveryCases">
                @if ($cases instanceof ShownRefusal)
                    <div class="card-body"><x-refusal :refusal="$cases" /></div>
                @elseif ($cases->items === [])
                    <x-empty testid="noCases">No payment of theirs has failed.</x-empty>
                @else
                    <x-table label="Recovery cases" :headings="['Opened', 'For', 'Owed', 'Reason', 'Status']">
                        @foreach ($cases->items as $case)
                            <tr data-testid="caseRow">
                                <td><a href="{{ route('admin.recoveryCases.show', ['recoveryCaseId' => $case->id]) }}" data-testid="caseLink"><x-moment :at="$case->openedAt" /></a></td>
                                <td>{{ MoneyWords::lineType($case->type) }}</td>
                                <td>{{ MoneyWords::money($case->owed) }}</td>
                                <td>{{ BillingWords::cause($case->cause) }}</td>
                                <td><span class="{{ BillingWords::caseBadge($case->standing) }}">{{ BillingWords::caseStanding($case->standing) }}</span></td>
                            </tr>
                        @endforeach
                    </x-table>
                    <x-admin.pager :list="$cases" target="casesList payoutsList" footer :first="$casesCursor !== null ? route('admin.accounts.show', ['personId' => $person->id]) : null"
                                   :previous="$cases->previousCursor !== null ? route('admin.accounts.show', ['personId' => $person->id, 'casesCursor' => $cases->previousCursor]) : null"
                                   :next="$cases->nextCursor !== null ? route('admin.accounts.show', ['personId' => $person->id, 'casesCursor' => $cases->nextCursor]) : null" label="Pages of the recovery cases" />
                @endif
            </x-card>
        @endif
        @if ($orders !== null)
            <x-card title="Credit paid out" id="payoutsTitle" part="payoutsList" flush testid="payoutOrders">
                @if ($orders instanceof ShownRefusal)
                    <div class="card-body"><x-refusal :refusal="$orders" /></div>
                @elseif ($orders->items === [])
                    <x-empty testid="noPayouts">None of their credit has been paid out.</x-empty>
                @else
                    <x-table label="Credit paid out" :headings="['Ordered', 'Amount', 'Method', 'Status']">
                        @foreach ($orders->items as $order)
                            <tr data-testid="payoutRow">
                                <td><a href="{{ route('admin.creditPayouts.show', ['creditPayoutOrderId' => $order->id]) }}"><x-moment :at="$order->orderedAt" /></a></td>
                                <td>{{ MoneyWords::money($order->amount) }}</td>
                                <td>{{ MoneyWords::outsideMethod($order->method) }}</td>
                                <td>{{ MoneyWords::payoutState($order->state) }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                    <x-admin.pager :list="$orders" target="casesList payoutsList" footer :first="$cursor !== null ? route('admin.accounts.show', ['personId' => $person->id]) : null"
                                   :previous="$orders->previousCursor !== null ? route('admin.accounts.show', ['personId' => $person->id, 'cursor' => $orders->previousCursor]) : null"
                                   :next="$orders->nextCursor !== null ? route('admin.accounts.show', ['personId' => $person->id, 'cursor' => $orders->nextCursor]) : null" label="Pages of the credit paid out" />
                @endif
            </x-card>
        @endif
    </x-split>
</x-layouts.admin>
