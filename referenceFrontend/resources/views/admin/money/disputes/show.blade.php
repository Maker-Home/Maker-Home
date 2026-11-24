{{--
    One dispute (App\Http\Controllers\Admin\Money\Disputes\ShowDispute, PAY-11, W-16): $dispute as read.
    The header names the payer, with where it stands. The page says that nothing is done to the member,
    and, for one open or lost, that its payment is not refunded here, and why. Where the bank took the
    money back and no report came, Record a chargeback leads to the payment's form that records it, drawn
    disabled for a person who may not record a refund made outside. The
    summary leads to the person, the charge and the payment; then every report of it, oldest first, with
    the amount each named, and the notes, with the form that adds one, carrying $noteKey, its field and its submit drawn
    disabled for a person who may not work disputes ($mayNote).

    Add the note acts in place (public/assets/parts.js): it redraws the notes (#disputeNotes), with its
    refusal beside it and what was typed put back (ShowDispute::NOTES). Record a chargeback names the head
    (#disputeHead, ShowDispute::HEAD); its save leads on to the payment's page.
--}}
@use('App\ApiClient\PaymentDisputeState')
@use('App\Http\Controllers\Admin\Money\Disputes\ShowDispute')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin :title="'Dispute by '.$dispute->payer->name">
    <div id="disputeHead" data-mh-part>
        <x-page-header :title="'Dispute by '.$dispute->payer->name" :back="route('admin.disputes.index')" back-label="Disputes">
            <span class="{{ MoneyWords::disputeBadge($dispute->state) }}" data-testid="disputeState">{{ MoneyWords::disputeState($dispute->state) }}</span>
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <div @class(['alert', 'alert-warning' => MoneyWords::disputeStopsRefunds($dispute->state), 'alert-info' => ! MoneyWords::disputeStopsRefunds($dispute->state)]) role="status" data-testid="noRefund">
        @if ($dispute->state === PaymentDisputeState::Opened)
            <p>The payer disputed this charge with their bank, which holds the money while it decides. Nothing is done to the member. The payment is not refunded here while the bank decides: a refund now would refund the money twice.</p>
        @elseif ($dispute->state === PaymentDisputeState::Lost)
            <p>The bank decided for the payer, and the money was refunded to them. The ledger records that as a refund of the payment, so it is not refunded here again.</p>
        @else
            <p>The bank decided for the organization, and the money stays. Nothing is done to the member.</p>
        @endif
        @if ($dispute->paymentId !== null && MoneyWords::disputeStopsRefunds($dispute->state))
            <x-permitted-action operation="recordOutsideRefund" label="Record a chargeback" testid="recordChargeback" small>
                <a class="btn btn-outline-secondary btn-sm" href="{{ route('admin.payments.outsideRefund', ['paymentId' => $dispute->paymentId]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Disputes\ShowDispute::HEAD }}" data-testid="recordChargeback">Record a chargeback</a>
            </x-permitted-action>
        @endif
    </div>
    <x-split>
        <x-slot:side>
            <x-card title="Summary" id="summaryTitle" testid="summary">
                <dl class="mb-0">
                    <dt>Payer</dt><dd><a href="{{ route('admin.people.show', ['personId' => $dispute->payer->id]) }}" data-testid="payer">{{ $dispute->payer->name }}</a></dd>
                    <dt>First recorded</dt><dd><x-moment :at="$dispute->recordedAt" /></dd>
                    <dt>Charge</dt><dd @class(['mb-0' => $dispute->paymentId === null])><a href="{{ route('admin.charges.show', ['chargeId' => $dispute->chargeId]) }}" data-testid="chargeLink">The charge disputed</a></dd>
                    @if ($dispute->paymentId !== null)
                        <dt>Payment</dt><dd class="mb-0"><a href="{{ route('admin.payments.show', ['paymentId' => $dispute->paymentId]) }}" data-testid="paymentLink">The payment it made</a></dd>
                    @endif
                </dl>
            </x-card>
        </x-slot:side>
        <x-card title="Reports from the payment company" id="eventsTitle" flush testid="disputeEvents">
            @if ($dispute->events === [])
                <x-empty testid="noEvents">No report yet.</x-empty>
            @else
                <x-table label="Reports from the payment company" :headings="['When', 'It said', 'Amount']">
                    @foreach ($dispute->events as $event)
                        <tr data-testid="disputeEvent">
                            <td><x-moment :at="$event->at" /></td>
                            <td>{{ MoneyWords::disputeState($event->state) }}</td>
                            <td>{{ $event->amount !== null ? MoneyWords::money($event->amount) : 'Not named' }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
        </x-card>
        <x-card title="Notes" id="notesTitle" part="disputeNotes" testid="disputeNotes">
            @if ($dispute->notes === null)
                <p class="text-secondary" data-testid="notesHidden">The notes are not shown to you.</p>
            @elseif ($dispute->notes === [])
                <p class="text-secondary" data-testid="noNotes">No note yet.</p>
            @else
                <ul class="list-unstyled">
                    @foreach ($dispute->notes as $note)
                        <li class="mb-2" data-testid="disputeNote">
                            <div>{{ $note->words }}</div>
                            <div class="text-secondary small"><x-moment :at="$note->writtenAt" />@if ($note->writtenByPersonId !== null), <a href="{{ route('admin.people.show', ['personId' => $note->writtenByPersonId]) }}">who wrote it</a>@endif</div>
                        </li>
                    @endforeach
                </ul>
            @endif
            <form method="post" action="{{ route('admin.disputes.notes', ['disputeId' => $dispute->id]) }}" data-testid="noteForm" data-mh-target="{{ \App\Http\Controllers\Admin\Money\Disputes\ShowDispute::NOTES }}">
                @csrf
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $noteKey }}">
                @include('admin.shared.formRefusal', ['form' => ShowDispute::NOTE_FORM])
                @include('admin.shared.field', ['form' => ShowDispute::NOTE_FORM, 'field' => 'words', 'name' => 'words', 'label' => 'Add a note', 'type' => 'textarea', 'required' => true, 'value' => '', 'hint' => 'What you sent the payment company, or what the payer said.', 'noPermission' => ! $mayNote])
                <x-permitted-action operation="addDisputeNote" label="Add the note" testid="addNote">
                    <button type="submit" class="btn btn-primary" data-testid="addNote">Add the note</button>
                </x-permitted-action>
            </form>
        </x-card>
    </x-split>
</x-layouts.admin>
