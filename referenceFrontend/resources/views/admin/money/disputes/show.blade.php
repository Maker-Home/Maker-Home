{{--
    One dispute (App\Http\Controllers\Admin\Money\Disputes\ShowDispute, PAY-11, W-16, ADM-1), a record's page
    with no field of its own, under its head (<x-record-head>, the part #disputeHead), which stays in view: the
    way back and stepping ($steps), the payer it names, and in the head's line where it stands, in its tone. It
    has no Save. Where the bank took the money back and no report came, its one act, Record a chargeback, stands
    where Save would: it opens the payment's form that records a refund made outside in the modal, drawn
    disabled for a person who may not record one, and its save leads on to the payment's page. It is offered
    only for a dispute open or lost whose payment is known.

    Under the head: that nothing is done to the member, and, for one open or lost, that its payment is not
    refunded here, and why. Then two sections the head links to. Dispute: every report of it from the payment
    company, oldest first, with the amount each named, beside the summary, which leads to the person, the
    charge and the payment. Notes (#disputeNotes, a part): the notes admins wrote, or that they are not shown to
    the person, with Add note in the card's head, which opens the form that adds one in the modal
    (admin.money.disputes.note), drawn disabled for a person who may not work disputes; a note is a record of
    its own, attached to the dispute. Its save redraws the notes and the head (ShowDispute::NOTES), with its
    sentence as the notice; Record a chargeback names the head (ShowDispute::HEAD).
--}}
@use('App\ApiClient\PaymentDisputeState')
@use('App\Enums\Tone')
@use('App\Http\Controllers\Admin\Money\Disputes\ShowDispute')
@use('App\Support\Admin\MoneyWords')
@php
    $title = 'Dispute by '.$dispute->payer->name;
    $tone = MoneyWords::disputeTone($dispute->state);
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="disputeHead" :tone="$tone" :sections="['disputeSection' => 'Dispute', 'disputeNotesSection' => 'Notes']">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="disputeState">{{ MoneyWords::disputeState($dispute->state) }}</x-status>
        </x-slot:line>
        @if ($dispute->paymentId !== null && MoneyWords::disputeStopsRefunds($dispute->state))
            <x-slot:act>
                <x-button small variant="primary" :href="route('admin.payments.outsideRefund', ['paymentId' => $dispute->paymentId])" modal :target="\App\Http\Controllers\Admin\Money\Disputes\ShowDispute::HEAD" testid="recordChargeback" operation="recordOutsideRefund">Record a chargeback</x-button>
            </x-slot:act>
        @endif
    </x-record-head>

    <div class="mh-record">
        <x-alert :tone="MoneyWords::disputeStopsRefunds($dispute->state) ? Tone::Warning : Tone::Info" data-testid="noRefund">
            @if ($dispute->state === PaymentDisputeState::Opened)
                <p class="mb-0">The payer disputed this charge with their bank, which holds the money while it decides. Nothing is done to the member. The payment is not refunded here while the bank decides: a refund now would refund the money twice.</p>
            @elseif ($dispute->state === PaymentDisputeState::Lost)
                <p class="mb-0">The bank decided for the payer, and the money was refunded to them. The ledger records that as a refund of the payment, so it is not refunded here again.</p>
            @else
                <p class="mb-0">The bank decided for the organization, and the money stays. Nothing is done to the member.</p>
            @endif
        </x-alert>

        <x-record-section id="disputeSection" title="Dispute" testid="sectionDispute">
            <x-card title="Reports from the payment company" id="eventsTitle" flush testid="disputeEvents" :level="3">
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
            <x-slot:side>
                <x-card title="Summary" id="summaryTitle" testid="summary" :level="3">
                    <dl class="mb-0">
                        <dt>Payer</dt><dd><x-person-link :id="$dispute->payer->id" :name="$dispute->payer->name" data-testid="payer" /></dd>
                        <dt>First recorded</dt><dd><x-moment :at="$dispute->recordedAt" /></dd>
                        <dt>Charge</dt><dd @class(['mb-0' => $dispute->paymentId === null])><a href="{{ route('admin.charges.show', ['chargeId' => $dispute->chargeId]) }}" data-testid="chargeLink">The charge disputed</a></dd>
                        @if ($dispute->paymentId !== null)
                            <dt>Payment</dt><dd class="mb-0"><a href="{{ route('admin.payments.show', ['paymentId' => $dispute->paymentId]) }}" data-testid="paymentLink">The payment it made</a></dd>
                        @endif
                    </dl>
                </x-card>
            </x-slot:side>
        </x-record-section>

        <x-record-section id="disputeNotesSection" title="Notes" testid="sectionNotes">
            <x-card title="Notes" id="notesTitle" part="disputeNotes" testid="disputeNotes" :level="3">
                <x-slot:actions>
                    <x-button small :href="route('admin.disputes.note', ['disputeId' => $dispute->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Money\Disputes\ShowDispute::NOTES" testid="addNote" operation="addDisputeNote">Add note</x-button>
                </x-slot:actions>
                @if ($dispute->notes === null)
                    <p class="text-secondary mb-0" data-testid="notesHidden">The notes are not shown to you.</p>
                @elseif ($dispute->notes === [])
                    <p class="text-secondary mb-0" data-testid="noNotes">No note yet.</p>
                @else
                    <ul class="list-unstyled mb-0">
                        @foreach ($dispute->notes as $note)
                            <li class="mb-2" data-testid="disputeNote">
                                <div>{{ $note->words }}</div>
                                <div class="text-secondary small"><x-moment :at="$note->writtenAt" />@if ($note->writtenByPersonId !== null), <a href="{{ route('admin.people.show', ['personId' => $note->writtenByPersonId]) }}">who wrote it</a>@endif</div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>
        </x-record-section>
    </div>
</x-layouts.admin>
