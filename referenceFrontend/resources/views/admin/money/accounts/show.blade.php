{{--
    A person's account (App\Http\Controllers\Admin\Money\Accounts\ShowAccount, PAY-5, PAY-41): $person
    and $account as read. The header names the person and leads back to their page; its actions are
    Raise an invoice ($mayRaise) and Pay out credit ($mayPayOut, while they have some), each opening its
    form in a modal. The summary says what they owe, how much of it is overdue and what they have in
    credit, with the ways to their invoices ($listsInvoices) and payments ($listsPayments), each list kept
    to them. $orders is every order to pay their credit out, a page of the API's list ($cursor its cursor),
    the refusal in its place where the API refused it, or null for a person who may not pay credit out.
    $cases is a page of their cases of a failed payment ($casesCursor its cursor), its refusal, or null
    for a person who may not view them; $viewsBilling leads to their renewals.
--}}
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Api\ShownRefusal')
<x-layouts.admin :title="$person->name.': account'">
    <x-page-header :title="$person->name.'\'s account'" :back="route('admin.people.show', ['personId' => $person->id])" :back-label="$person->name">
        @if ($mayRaise || $mayPayOut)
            <x-slot:actions>
                <div class="btn-list">
                    @if ($mayRaise)
                        <a class="btn btn-outline-primary" href="{{ route('admin.invoices.create', ['personId' => $person->id]) }}" data-mh-modal data-testid="raiseInvoice">Create an invoice</a>
                    @endif
                    @if ($mayPayOut)
                        <a class="btn btn-primary" href="{{ route('admin.accounts.payout', ['personId' => $person->id]) }}" data-mh-modal data-testid="payOut">Pay out credit</a>
                    @endif
                </div>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <x-split>
        <x-slot:side>
            <x-card title="Summary" id="summaryTitle" testid="summary">
                <dl class="mb-0">
                    <dt>Owed</dt><dd data-testid="owed">{{ MoneyWords::money($account->owed) }}</dd>
                    <dt>Of which overdue</dt><dd data-testid="overdue">{{ MoneyWords::money($account->overdue) }}</dd>
                    <dt>In credit</dt><dd class="mb-0" data-testid="inCredit">{{ MoneyWords::money($account->inCredit) }}</dd>
                </dl>
            </x-card>
            @if ($listsInvoices || $listsPayments || $viewsBilling)
                <x-card title="Records" id="recordsTitle" testid="records">
                    <div class="btn-list">
                        @if ($listsInvoices)
                            <a class="btn btn-outline-secondary" href="{{ route('admin.invoices.index', ['personId' => $person->id]) }}" data-testid="theirInvoices">Their invoices</a>
                        @endif
                        @if ($listsPayments)
                            <a class="btn btn-outline-secondary" href="{{ route('admin.payments.index', ['personId' => $person->id]) }}" data-testid="theirPayments">Their payments</a>
                        @endif
                        @if ($viewsBilling)
                            <a class="btn btn-outline-secondary" href="{{ route('admin.billing.payer', ['personId' => $person->id]) }}" data-testid="theirBilling">Billing</a>
                        @endif
                    </div>
                </x-card>
            @endif
        </x-slot:side>
        @if ($cases !== null)
            <x-card title="Recovery cases" id="casesTitle" flush testid="recoveryCases">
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
                    <x-admin.pager footer :first="$casesCursor !== null ? route('admin.accounts.show', ['personId' => $person->id]) : null"
                                   :next="$cases->nextCursor !== null ? route('admin.accounts.show', ['personId' => $person->id, 'casesCursor' => $cases->nextCursor]) : null" label="Pages of the recovery cases" />
                @endif
            </x-card>
        @endif
        @if ($orders !== null)
            <x-card title="Credit paid out" id="payoutsTitle" flush testid="payoutOrders">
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
                    <x-admin.pager footer :first="$cursor !== null ? route('admin.accounts.show', ['personId' => $person->id]) : null"
                                   :next="$orders->nextCursor !== null ? route('admin.accounts.show', ['personId' => $person->id, 'cursor' => $orders->nextCursor]) : null" label="Pages of the credit paid out" />
                @endif
            </x-card>
        @endif
    </x-split>
</x-layouts.admin>
