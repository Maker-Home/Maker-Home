{{--
    One case of a failed payment (App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase, PAY-21 to
    PAY-26, R647): $case as read, and $daysOpen the whole days since it opened. The header names the payer,
    with where the case stands; an open case offers Close ($mayClose), its form in a modal. The summary
    gives the payer, what it is for, what it owes, the days since it opened, why the charge failed, whether
    its messages are held, the next retry and when it was closed. Then each line it is about, with its
    invoice, and each charge that tried to pay them, the oldest first, with where it stands and why it
    failed. What was sent and whether the case's link was opened are not given yet, which the page says.
--}}
@use('App\ApiClient\InvoiceLineType')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin :title="'Recovery case: '.$case->payer->name">
    <x-page-header :title="'Recovery case: '.$case->payer->name" :back="route('admin.accounts.show', ['personId' => $case->payer->id])" :back-label="$case->payer->name.'\'s account'">
        <span class="{{ BillingWords::caseBadge($case->standing) }}" data-testid="caseStanding">{{ BillingWords::caseStanding($case->standing) }}</span>
        @if ($mayClose)
            <x-slot:actions>
                <a class="btn btn-outline-danger" href="{{ route('admin.recoveryCases.close', ['recoveryCaseId' => $case->id]) }}" data-mh-modal data-testid="closeCase">Close</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <x-split>
        <x-slot:side>
            <x-card title="Summary" id="summaryTitle" testid="summary">
                <dl class="mb-0">
                    <dt>Payer</dt><dd><a href="{{ route('admin.people.show', ['personId' => $case->payer->id]) }}" data-testid="payer">{{ $case->payer->name }}</a></dd>
                    <dt>For</dt>
                    <dd data-testid="caseFor">
                        @if ($case->type === InvoiceLineType::MembershipTerm)
                            <a href="{{ route('admin.memberships.show', ['membershipId' => $case->forId]) }}">{{ MoneyWords::lineType($case->type) }}</a>
                        @else
                            {{ MoneyWords::lineType($case->type) }}
                        @endif
                    </dd>
                    <dt>Owed</dt><dd data-testid="caseOwed">{{ MoneyWords::money($case->owed) }}</dd>
                    <dt>Days overdue</dt><dd data-testid="daysOpen">{{ $daysOpen }}, since <x-moment :at="$case->openedAt" /></dd>
                    <dt>Reason</dt><dd data-testid="caseCause">{{ BillingWords::cause($case->cause) }}</dd>
                    <dt>Messages</dt><dd data-testid="caseHeld">{{ $case->held ? 'On hold, for a hardship' : 'Sent as set' }}</dd>
                    <dt>Next retry</dt><dd @class(['mb-0' => $case->closedAt === null]) data-testid="nextRetry">{{ MembershipWords::day($case->nextRetryOn, 'None to come') }}</dd>
                    @if ($case->closedAt !== null)
                        <dt>Closed</dt><dd class="mb-0" data-testid="closedAt"><x-moment :at="$case->closedAt" /></dd>
                    @endif
                </dl>
            </x-card>
            <x-card title="Messages" id="messagesTitle" testid="caseMessages">
                <p class="text-secondary mb-0">What was sent to the payer, and whether they opened the case's link, is not shown here yet.</p>
            </x-card>
        </x-slot:side>
        <x-card title="What it owes" id="linesTitle" flush testid="caseLines">
            @if ($case->lines === [])
                <x-empty testid="noLines">No line is owed on.</x-empty>
            @else
                <x-table label="What it owes" :headings="['Line', 'Invoice', 'Owed']">
                    @foreach ($case->lines as $line)
                        <tr data-testid="caseLine">
                            <td>{{ $line->words }}</td>
                            <td><a href="{{ route('admin.invoices.show', ['invoiceId' => $line->invoiceId]) }}" data-testid="caseInvoice">The invoice</a></td>
                            <td>{{ MoneyWords::money($line->owed) }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
        </x-card>
        <x-card title="Charges and retries" id="chargesTitle" flush testid="caseCharges">
            @if ($case->charges === [])
                <x-empty testid="noCharges">Nothing was charged: the payer has no saved payment method.</x-empty>
            @else
                <x-table label="Charges and retries" :headings="['Ordered', 'Amount', 'Status', 'Why it failed']">
                    @foreach ($case->charges as $charge)
                        <tr data-testid="caseCharge">
                            <td><a href="{{ route('admin.charges.show', ['chargeId' => $charge->chargeId]) }}"><x-moment :at="$charge->orderedAt" /></a></td>
                            <td>{{ MoneyWords::money($charge->amount) }}</td>
                            <td>{{ MoneyWords::chargeState($charge->state) }}</td>
                            <td>{{ $charge->failureReason !== null ? MoneyWords::failure($charge->failureReason) : '' }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
        </x-card>
    </x-split>
</x-layouts.admin>
