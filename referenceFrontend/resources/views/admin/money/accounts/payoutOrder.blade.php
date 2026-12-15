{{--
    One order to pay credit out (App\Http\Controllers\Admin\Money\Accounts\ShowPayoutOrder, PAY-41,
    SEC-59, ADM-1): $order as read. It is a record's page with no field of its own, under its head
    (<x-record-head>, the part #payoutHead), which stays in view: the way back and stepping through the
    person's orders ($steps), the payout by its amount and its person, and in the head's line where it stands,
    in its tone. It has no Save. While it waits, More holds Confirm the payout, drawn disabled for a person who
    may not confirm it, an "are you sure" box whose title and button carry the amount and the person, with
    $confirmKey; its refusal stands inside the box, which opens again where it comes back refused.

    Under the head, in the part #payoutActs: a refusal of the confirmation as a notice wherever its box is
    not drawn, the order no longer waiting or the person not allowed to confirm it ($confirmRefusedAsNotice); while it waits, that nothing is spent yet, and what to hand over
    before confirming it in More; once lapsed, that it can no longer be confirmed, with the way to order it
    again from the Billing tab of the person's page. Then the page's one section, the summary (#payoutFacts).

    Confirm the payout acts in place (public/assets/parts.js), behind its "are you sure": it redraws the
    page's parts, each drawn always, where it is made first (ShowPayoutOrder::ACTS): what waits
    (#payoutActs), the head (#payoutHead) and the summary (#payoutFacts). A press the API asks a
    reauthentication of loads the page with the dialog that confirms it is you, as before.
--}}
@use('App\ApiClient\LedgerPayoutOrderState')
@use('App\Enums\Tone')
@use('App\Http\Controllers\Admin\Money\Accounts\ShowPayoutOrder')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
@php
    $amount = MoneyWords::money($order->amount);
    $waits = $order->state === LedgerPayoutOrderState::Waiting;
    $tone = match ($order->state) { LedgerPayoutOrderState::Waiting => Tone::Warning, LedgerPayoutOrderState::Confirmed => Tone::Success, default => Tone::Neutral };
@endphp
<x-layouts.admin :title="'Payout of '.$amount">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="'Payout of '.$amount.' to '.$order->payer->name" :steps="$steps" part="payoutHead" :tone="$tone">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="payoutState">{{ MoneyWords::payoutState($order->state) }}</x-status>
        </x-slot:line>
        @if ($waits)
            <x-slot:actions>
                <x-permitted-action item operation="confirmCreditPayout" label="Confirm the payout" testid="confirmPayout">
                    <x-confirm-action item id="confirmPayout" testid="confirmPayout" label="Confirm the payout" tone="primary"
                                      :title="'Pay '.$amount.' of credit out to '.$order->payer->name.'?'" :confirm="'Pay out '.$amount"
                                      :action="route('admin.creditPayouts.confirm', ['creditPayoutOrderId' => $order->id, ...$kept])" :opens="$faults->form === ShowPayoutOrder::CONFIRM_FORM"
                                      :target="\App\Http\Controllers\Admin\Money\Accounts\ShowPayoutOrder::ACTS">
                        <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $confirmKey }}">@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                        @include('admin.shared.formRefusal', ['form' => ShowPayoutOrder::CONFIRM_FORM])
                        <p class="text-secondary">Confirm only once the money has been handed over. It cannot be undone here. You may be asked to confirm it is you.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
        @endif
    </x-record-head>
    <div class="mh-record">
        <div id="payoutActs" data-mh-part>
            @if ($confirmRefusedAsNotice)
                @include('admin.shared.formRefusal', ['form' => ShowPayoutOrder::CONFIRM_FORM, 'asNotice' => true])
            @endif
            @if ($waits)
                <x-alert tone="info" data-testid="confirmation">
                    <h2 class="h3">Nothing has been spent yet</h2>
                    <p class="mb-0">Hand {{ $amount }} to {{ $order->payer->name }} by {{ lcfirst(MoneyWords::externalMethod($order->method)) }}, then confirm it in More. Their credit is spent by that amount. You may be asked to confirm it is you.</p>
                </x-alert>
            @elseif ($order->state === LedgerPayoutOrderState::Lapsed)
                <x-alert tone="warning" data-testid="lapsed">This payout was never confirmed and is now too old to confirm. Nothing was spent. Order it again from <a href="{{ route('admin.people.show', ['personId' => $order->payer->id]).'#'.\App\Support\Admin\PersonSections::BILLING }}">their billing</a>.</x-alert>
            @endif
        </div>
        <x-record-section id="payoutSummary" title="Payout" testid="sectionPayout">
            <x-card title="Summary" id="summaryTitle" part="payoutFacts" testid="summary" :level="3">
                <dl class="mb-0">
                    <dt>Amount</dt><dd data-testid="amount">{{ $amount }}</dd>
                    <dt>Paid to</dt><dd><x-person-link :person="$order->payer" data-testid="payer" /></dd>
                    <dt>Method</dt><dd data-testid="method">{{ MoneyWords::externalMethod($order->method) }}</dd>
                    <dt>Ordered</dt><dd><x-moment :at="$order->orderedAt" /></dd>
                    <dt>Confirmed</dt><dd @class(['mb-0' => $order->note === null])>@if ($order->confirmedAt !== null)<x-moment :at="$order->confirmedAt" />@else Not yet @endif</dd>
                    @if ($order->note !== null)
                        <dt>Note</dt><dd class="mb-0" data-testid="note">{{ $order->note }}</dd>
                    @endif
                </dl>
            </x-card>
        </x-record-section>
    </div>
</x-layouts.admin>
