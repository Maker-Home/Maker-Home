{{--
    A person's account (App\Http\Controllers\Admin\Money\Accounts\ShowAccount, PAY-5, PAY-41): $person
    and $account as read. It is a record's page with no field of its own, under its head (<x-record-head>, the
    part #accountHead), which stays in view: Back alone to the person's page, by their name ($steps), since a
    person has one account and no list holds accounts, and the title. It has no Save. Its one main act, Pay out
    credit, stands where Save would while they have some ($inCredit), and More holds Create an invoice; each
    opens its form in a modal, and each is drawn disabled for a person who may not make the call it makes.

    Its first section, Account, holds the summary, which says what they owe, how much of it is overdue and
    what they have in credit, beside the ways to their invoices and payments, each list kept to them, and to
    their Billing. $cases is a page of their cases of a failed payment ($casesCursor its cursor), its refusal,
    or null for a person who may not view them, each leading to its page: the section Recovery cases. $orders is
    every order to pay their credit out, a page of the API's list ($cursor its cursor), the refusal in its place
    where the API refused it, or null for a person who may not list them: the section Credit paid out, each
    order leading to its page with the account's address ($payoutFrom), so that page steps through the person's
    orders. The head links to the three sections, and the tab of a section the person may not view is drawn
    disabled with the kit's sentence, with no section under it (docs/design.md D312).

    The head (#accountHead) and the summary (#accountSummary) are parts (public/assets/parts.js), which the
    two modals name (ShowAccount::HEAD); each save leads on to the page of what it made, the invoice or the
    order to pay out, which goes back to this account.
--}}
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Api\ShownRefusal')
@php
    $sections = ['accountOverview' => 'Account', 'accountCases' => 'Recovery cases', 'accountPayouts' => 'Credit paid out'];
    $sectionsOff = array_filter([
        'accountCases' => $cases === null ? \App\Support\Kit\NoPermission::WORDS : null,
        'accountPayouts' => $orders === null ? \App\Support\Kit\NoPermission::WORDS : null,
    ]);
@endphp
<x-layouts.admin :title="$person->displayName.': account'">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$person->displayName.'\'s account'" :steps="$steps" part="accountHead" :sections="$sections" :disabled="$sectionsOff">
        <x-slot:actions>
            <x-dropdown.item :href="route('admin.invoices.create', ['personId' => $person->id])" modal :target="\App\Http\Controllers\Admin\Money\Accounts\ShowAccount::HEAD" testid="raiseInvoice" operation="raiseInvoice">Create an invoice</x-dropdown.item>
        </x-slot:actions>
        @if ($inCredit)
            <x-slot:act>
                <x-button small variant="primary" :href="route('admin.accounts.payout', ['personId' => $person->id])" modal :target="\App\Http\Controllers\Admin\Money\Accounts\ShowAccount::HEAD" testid="payOut" operation="orderCreditPayout">Pay out credit</x-button>
            </x-slot:act>
        @endif
    </x-record-head>
    <div class="mh-record">
        <x-record-section id="accountOverview" title="Account" testid="sectionAccount">
            <x-card title="Summary" id="summaryTitle" part="accountSummary" testid="summary" :level="3">
                <dl class="mb-0">
                    <dt>Owed</dt><dd data-testid="owed">{{ MoneyWords::money($account->owed) }}</dd>
                    <dt>Of which overdue</dt><dd data-testid="overdue">{{ MoneyWords::money($account->overdue) }}</dd>
                    <dt>In credit</dt><dd class="mb-0" data-testid="inCredit">{{ MoneyWords::money($account->inCredit) }}</dd>
                </dl>
            </x-card>
            <x-slot:side>
                <x-card title="Records" id="recordsTitle" testid="records" :level="3">
                    <div class="btn-list">
                        <x-button :href="route('admin.invoices.index', ['personId' => $person->id])" testid="theirInvoices" operation="listInvoices">Their invoices</x-button>
                        <x-button :href="route('admin.payments.index', ['personId' => $person->id])" testid="theirPayments" operation="listPayments">Their payments</x-button>
                        <x-permitted-action operation="readAccount" :relationships="$relationships" label="Billing" testid="theirBilling">
                            <x-button :href="route('admin.people.show', ['personId' => $person->id]).'#'.\App\Support\Admin\PersonSections::BILLING" testid="theirBilling">Billing</x-button>
                        </x-permitted-action>
                    </div>
                </x-card>
            </x-slot:side>
        </x-record-section>
        @if ($cases !== null)
            <x-record-section id="accountCases" title="Recovery cases" testid="sectionCases">
                <x-card title="Recovery cases" id="casesTitle" part="casesList" flush testid="recoveryCases" :level="3">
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
                                    <td><x-status :tone="BillingWords::caseTone($case->standing)">{{ BillingWords::caseStanding($case->standing) }}</x-status></td>
                                </tr>
                            @endforeach
                        </x-table>
                        <x-admin.pager :list="$cases" target="casesList payoutsList" footer :first="$casesCursor !== null ? route('admin.accounts.show', ['personId' => $person->id]) : null"
                                       :previous="$cases->previousCursor !== null ? route('admin.accounts.show', ['personId' => $person->id, 'casesCursor' => $cases->previousCursor]) : null"
                                       :next="$cases->nextCursor !== null ? route('admin.accounts.show', ['personId' => $person->id, 'casesCursor' => $cases->nextCursor]) : null" label="Pages of the recovery cases" />
                    @endif
                </x-card>
            </x-record-section>
        @endif
        @if ($orders !== null)
            <x-record-section id="accountPayouts" title="Credit paid out" testid="sectionPayouts">
                <x-card title="Credit paid out" id="payoutsTitle" part="payoutsList" flush testid="payoutOrders" :level="3">
                    @if ($orders instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$orders" /></div>
                    @elseif ($orders->items === [])
                        <x-empty testid="noPayouts">None of their credit has been paid out.</x-empty>
                    @else
                        <x-table label="Credit paid out" :headings="['Ordered', 'Amount', 'Method', 'Status']">
                            @foreach ($orders->items as $order)
                                <tr data-testid="payoutRow">
                                    <td><a href="{{ route('admin.creditPayouts.show', ['creditPayoutOrderId' => $order->id, ...$payoutFrom]) }}" data-testid="payoutLink"><x-moment :at="$order->orderedAt" /></a></td>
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
            </x-record-section>
        @endif
    </div>
</x-layouts.admin>
