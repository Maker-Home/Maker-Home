{{--
    One case of a failed payment (App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase, PAY-21 to
    PAY-26, PAY-35, ADM-1), a record's page with no field of its own, under its head
    (<x-record-head>, the part #caseHead), which stays in view: the way back and stepping ($steps), the payer,
    and in the head's line where the case stands, in its tone, and On hold where it is held. It has no Save.
    An open case's one main act, Log a contact, a form in a modal, stands where Save would. More holds the
    others, each drawn disabled with the kit's words for a person who may not make the call it makes: Send a
    reminder (where $reminderKey, so not while held) or Release, each an "are you sure" box that holds its
    refusal and opens again where it comes back refused; Hold, a form in a modal; for a membership's case
    Extend grace, a form in a modal, drawn disabled too where the case gives no last day of grace, since the
    membership is then not past its last paid day and the API would refuse it; and Close, a form in a modal,
    its words in the danger colour. $today is the organization's day.

    Under the head, the part #caseActs: a refusal of Send a reminder or Release as a notice where its box is
    not drawn ($boxDrawn). Then the sections the head links to. Case: the summary (#caseSummary) gives the
    payer, what it is for, what it owes, the days overdue from the day it was due, why the charge failed, its
    hold, for a membership's case the last day of its grace with the extension that stands and Remove
    extension (an "are you sure" box, drawn disabled for a person who may not remove it, its refusal under it),
    the next step, the next retry and when it was closed; beside it each line the case is about, with its
    invoice, and each charge that tried to pay them, $lines and $charges, the includes as given or a later page of
    one, each with its pager. Messages and Notes, where the API gives them:
    $messages and $notes are the includes as given, a later page of one, a ShownRefusal where that page was
    refused, which costs that card alone, or null where the caller may not see them, which draws no card and
    no section. The messages say when, the channel, the notification and its status, then whether the case's
    link was opened. The notes say who wrote each and when, and Contact where it is one; their words are plain
    text. Add note stands in the notes' card head and opens the form that adds one in the modal
    (admin.money.recovery.note), drawn disabled for a person who may not add one; a note is a record of its
    own, attached to the case. Each pager keeps the place the page was opened from ($kept). Every press
    acts in place (public/assets/parts.js) and comes back to the page as it was opened. The
    page's parts, each drawn always, empty where it shows nothing: the head (#caseHead), the notices under it
    (#caseActs), the summary (#caseSummary), the lines (#linesList), the charges (#chargesList), the messages
    (#messagesList) and the notes (#notesList). The
    head's presses and modals name them the head first (ShowRecoveryCase::HEAD), Add note the notes first
    (ShowRecoveryCase::NOTES). Send a reminder and Release keep their "are you sure".
--}}
@use('App\ApiClient\InvoiceLineType')
@use('App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Admin\RecoveryWords')
@use('App\Support\Api\ShownRefusal')
@php
    $open = BillingWords::caseIsOpen($case->state);
    $title = 'Recovery case: '.$case->payer->name;
    $tone = BillingWords::caseTone($case->state);
    $sections = ['caseSection' => 'Case'];
    if ($messages !== null) {
        $sections['caseMessagesSection'] = 'Messages';
    }
    if ($notes !== null) {
        $sections['caseNotesSection'] = 'Notes';
    }
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="caseHead" :tone="$tone" :sections="$sections">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="caseStanding">{{ BillingWords::caseStanding($case->state) }}</x-status>
            @if ($case->hold !== null)
                <x-status tone="info" data-testid="onHold">On hold</x-status>
            @endif
        </x-slot:line>
        @if ($open)
            <x-slot:actions>
                @if ($reminderKey !== null)
                    <x-permitted-action item operation="sendRecoveryCaseReminder" label="Send a reminder" testid="sendReminder">
                        <x-confirm-action item id="sendReminder" testid="sendReminder" label="Send a reminder" tone="primary"
                                          :title="'Send '.$case->payer->name.' a reminder?'" confirm="Send the reminder"
                                          :action="route('admin.recoveryCases.remind', ['recoveryCaseId' => $case->id, ...$kept])" :opens="$faults->form === ShowRecoveryCase::REMINDER_FORM"
                                          :target="\App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD">
                            <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $reminderKey }}">@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                            @include('admin.shared.formRefusal', ['form' => ShowRecoveryCase::REMINDER_FORM])
                            <p class="text-secondary">They get the payment problem notice again, with a new link to pay {{ MoneyWords::money($case->owed) }}.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
                @if ($case->hold === null)
                    <x-dropdown.item :href="route('admin.recoveryCases.hold', ['recoveryCaseId' => $case->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD" testid="holdCase" operation="holdRecoveryCase">Hold</x-dropdown.item>
                @else
                    <x-permitted-action item operation="releaseRecoveryCase" label="Release" testid="releaseHold">
                        <x-confirm-action item id="releaseHold" testid="releaseHold" label="Release" tone="primary" method="delete"
                                          title="Release the hold?" confirm="Release the hold"
                                          :action="route('admin.recoveryCases.release', ['recoveryCaseId' => $case->id, ...$kept])" :opens="$faults->form === ShowRecoveryCase::RELEASE_FORM"
                                          :target="\App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD"
                                          :etag="RecordTags::forForm(request(), ShowRecoveryCase::RELEASE_FORM, $case->etag)">
                            <x-slot:fields>@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                            @include('admin.shared.formRefusal', ['form' => ShowRecoveryCase::RELEASE_FORM])
                            <p class="text-secondary">The messages start again from the first, and the payment may be retried again.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
                @if ($case->type === InvoiceLineType::MembershipTerm)
                    <x-permitted-action item operation="setGraceExtension" :when="$case->graceEndsOn !== null" label="Extend grace" testid="extendGrace" :words="$mayExtendGrace ? RecoveryWords::NOT_IN_GRACE : \App\Support\Kit\NoPermission::WORDS">
                        <x-dropdown.item :href="route('admin.recoveryCases.graceExtension', ['recoveryCaseId' => $case->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD" testid="extendGrace">Extend grace</x-dropdown.item>
                    </x-permitted-action>
                @endif
                <x-dropdown.divider />
                <x-dropdown.item :href="route('admin.recoveryCases.close', ['recoveryCaseId' => $case->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD" testid="closeCase" operation="closeRecoveryCase" tone="danger">Close</x-dropdown.item>
            </x-slot:actions>
            <x-slot:act>
                <x-button small variant="primary" :href="route('admin.recoveryCases.contact', ['recoveryCaseId' => $case->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD" testid="logContact" operation="addRecoveryCaseNote">Log a contact</x-button>
            </x-slot:act>
        @endif
    </x-record-head>

    <div class="mh-record">
        <div id="caseActs" data-mh-part>
            @foreach ($boxDrawn as $boxForm => $drawn)
                @unless ($drawn)
                    @include('admin.shared.formRefusal', ['form' => $boxForm, 'asNotice' => true])
                @endunless
            @endforeach
        </div>

        <x-record-section id="caseSection" title="Case" testid="sectionCase">
            <x-card title="What it owes" id="linesTitle" part="linesList" flush testid="caseLines" :level="3">
                @if ($lines instanceof ShownRefusal)
                    <div class="card-body"><x-refusal :refusal="$lines" /></div>
                @elseif ($lines === null || $lines->items === [])
                    <x-empty testid="noLines">No line is owed on.</x-empty>
                @else
                    <x-table label="What it owes" :headings="['Line', 'Invoice', 'Owed']">
                        @foreach ($lines->items as $line)
                            <tr data-testid="caseLine">
                                <td>{{ $line->words }}</td>
                                <td><a href="{{ route('admin.invoices.show', ['invoiceId' => $line->invoiceId]) }}" data-testid="caseInvoice">The invoice</a></td>
                                <td>{{ MoneyWords::money($line->owed) }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                    <x-pager :list="$lines" target="linesList chargesList" footer :first="$cursors['lines'] !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'lines', null, $kept)) : null"
                                   :previous="$lines->previousCursor !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'lines', $lines->previousCursor, $kept)) : null"
                                   :next="$lines->nextCursor !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'lines', $lines->nextCursor, $kept)) : null" label="Pages of the lines" />
                @endif
            </x-card>
            <x-card title="Charges and retries" id="chargesTitle" part="chargesList" flush testid="caseCharges" :level="3">
                @if ($charges instanceof ShownRefusal)
                    <div class="card-body"><x-refusal :refusal="$charges" /></div>
                @elseif ($charges === null || $charges->items === [])
                    <x-empty testid="noCharges">Nothing was charged: the payer has no saved payment method.</x-empty>
                @else
                    <x-table label="Charges and retries" :headings="['Ordered', 'Amount', 'Status', 'Why it failed']">
                        @foreach ($charges->items as $charge)
                            <tr data-testid="caseCharge">
                                <td><a href="{{ route('admin.charges.show', ['chargeId' => $charge->chargeId]) }}"><x-moment :at="$charge->orderedAt" /></a></td>
                                <td>{{ MoneyWords::money($charge->amount) }}</td>
                                <td>{{ MoneyWords::chargeState($charge->state) }}</td>
                                <td>{{ $charge->failureReason !== null ? MoneyWords::failure($charge->failureReason) : '' }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                    <x-pager :list="$charges" target="linesList chargesList" footer :first="$cursors['charges'] !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'charges', null, $kept)) : null"
                                   :previous="$charges->previousCursor !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'charges', $charges->previousCursor, $kept)) : null"
                                   :next="$charges->nextCursor !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'charges', $charges->nextCursor, $kept)) : null" label="Pages of the charges" />
                @endif
            </x-card>
            <x-slot:side>
                <x-card title="Summary" id="summaryTitle" part="caseSummary" testid="summary" :level="3">
                    <dl class="mb-0">
                        <dt>Payer</dt><dd><x-person-link :person="$case->payer" data-testid="payer" /></dd>
                        <dt>For</dt>
                        <dd data-testid="caseFor">
                            @if ($case->type === InvoiceLineType::MembershipTerm)
                                <a href="{{ route('admin.memberships.show', ['membershipId' => $case->forId]) }}">{{ $case->words }}</a>
                            @else
                                {{ $case->words }}
                            @endif
                        </dd>
                        <dt>Owed</dt><dd data-testid="caseOwed">{{ MoneyWords::money($case->owed) }}</dd>
                        <dt>Days overdue</dt><dd data-testid="daysOverdue">{{ RecoveryWords::daysOverdue($case->dueOn, $today) }}, due {{ MembershipWords::day($case->dueOn) }}</dd>
                        <dt>Opened</dt><dd data-testid="openedAt"><x-moment :at="$case->openedAt" /></dd>
                        <dt>Reason</dt><dd data-testid="caseCause">{{ BillingWords::cause($case->cause) }}</dd>
                        <dt>Hold</dt>
                        <dd data-testid="caseHold">
                            @if ($case->hold !== null)
                                {{ $case->hold->reason }}
                                <div class="text-secondary small">
                                    @if ($case->hold->expectedPaymentOn !== null)
                                        Payment expected {{ MembershipWords::day($case->hold->expectedPaymentOn) }}.
                                    @endif
                                    Held <x-moment :at="$case->hold->heldAt" />@if ($case->hold->heldBy !== null) by {{ $case->hold->heldBy->name }}@endif.
                                </div>
                            @elseif ($case->held)
                                On hold
                            @else
                                None
                            @endif
                        </dd>
                        @if ($case->type === InvoiceLineType::MembershipTerm)
                            <dt>Grace ends</dt>
                            <dd data-testid="graceEnds">
                                {{ MembershipWords::day($case->graceEndsOn, 'Not in grace') }}
                                @if ($case->graceExtension !== null)
                                    <div class="text-secondary small" data-testid="graceExtension">{{ RecoveryWords::graceExtended($case->graceExtension) }}</div>
                                    <x-permitted-action operation="clearGraceExtension" label="Remove extension" testid="clearGraceExtension" small>
                                        <x-confirm-action id="clearGraceExtension" testid="clearGraceExtension" label="Remove extension" tone="secondary" method="delete" small
                                                          title="Remove the extension?" confirm="Remove"
                                                          :action="route('admin.recoveryCases.clearGraceExtension', ['recoveryCaseId' => $case->id, ...$kept])" :target="\App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD"
                                                          :etag="$membershipTag">
                                            <x-slot:fields>@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                                            <p class="text-secondary">Grace ends when the plan says again.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                @endif
                                @include('admin.shared.formRefusal', ['form' => ShowRecoveryCase::CLEAR_EXTENSION_FORM])
                            </dd>
                        @endif
                        <dt>Next step</dt><dd data-testid="nextStep">{{ $open ? RecoveryWords::nextStep($case->nextStep) : 'None' }}</dd>
                        <dt>Next retry</dt><dd @class(['mb-0' => $case->closedAt === null]) data-testid="nextRetry">{{ MembershipWords::day($case->nextRetryOn, 'None to come') }}</dd>
                        @if ($case->closedAt !== null)
                            <dt>Closed</dt><dd class="mb-0" data-testid="closedAt"><x-moment :at="$case->closedAt" /></dd>
                        @endif
                    </dl>
                </x-card>
            </x-slot:side>
        </x-record-section>
        @if ($messages !== null)
            <x-record-section id="caseMessagesSection" title="Messages" testid="sectionMessages">
                <x-card title="Messages" id="messagesTitle" part="messagesList" flush testid="caseMessages" :level="3">
                    @if ($messages instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$messages" /></div>
                    @else
                        @if ($messages->items === [])
                            <x-empty testid="noMessages">No message was sent.</x-empty>
                        @else
                            <x-table label="Messages" :headings="['When', 'Channel', 'Message', 'Status']">
                                @foreach ($messages->items as $message)
                                    <tr data-testid="caseMessage">
                                        <td>@if ($message->sentAt !== null)<x-moment :at="$message->sentAt" />@else Not yet @endif</td>
                                        <td>{{ RecoveryWords::channel($message->channel) }}</td>
                                        <td>{{ RecoveryWords::notification($message->notificationKey) }}</td>
                                        <td>{{ RecoveryWords::messageState($message->state) }}</td>
                                    </tr>
                                @endforeach
                            </x-table>
                        @endif
                        <div class="card-body" data-testid="linkOpened">
                            @if ($case->linkOpenedAt !== null)
                                Link opened <x-moment :at="$case->linkOpenedAt" />
                            @else
                                Link not opened
                            @endif
                        </div>
                        <x-pager :list="$messages" target="messagesList notesList" footer :first="$cursors['messages'] !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'messages', null, $kept)) : null"
                                       :previous="$messages->previousCursor !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'messages', $messages->previousCursor, $kept)) : null"
                                       :next="$messages->nextCursor !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'messages', $messages->nextCursor, $kept)) : null" label="Pages of the messages" />
                    @endif
                </x-card>
            </x-record-section>
        @else
            <div id="messagesList" data-mh-part></div>
        @endif
        @if ($notes !== null)
            <x-record-section id="caseNotesSection" title="Notes" testid="sectionNotes">
                <x-card title="Notes" id="notesTitle" part="notesList" flush testid="caseNotes" :level="3">
                    <x-slot:actions>
                        <x-button small :href="route('admin.recoveryCases.note', ['recoveryCaseId' => $case->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::NOTES" testid="addNote" operation="addRecoveryCaseNote">Add note</x-button>
                    </x-slot:actions>
                    @if ($notes instanceof ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$notes" /></div>
                    @else
                        @if ($notes->items === [])
                            <x-empty testid="noNotes">No note was written.</x-empty>
                        @else
                            <ul class="list-group list-group-flush">
                                @foreach ($notes->items as $note)
                                    <li class="list-group-item" data-testid="caseNote">
                                        <div class="text-secondary small">
                                            {{ $note->writtenBy?->name ?? 'An admin' }}, <x-moment :at="$note->writtenAt" />
                                            @if ($note->contact)
                                                <x-status tone="success" data-testid="noteContact">Contact</x-status>
                                            @endif
                                        </div>
                                        <p class="mb-0">@foreach (preg_split('/\R/', $note->words) ?: [] as $line){{ $line }}@if (! $loop->last)<br>@endif @endforeach</p>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        <x-pager :list="$notes" target="messagesList notesList" footer :first="$cursors['notes'] !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'notes', null, $kept)) : null"
                                       :previous="$notes->previousCursor !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'notes', $notes->previousCursor, $kept)) : null"
                                       :next="$notes->nextCursor !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'notes', $notes->nextCursor, $kept)) : null" label="Pages of the notes" />
                    @endif
                </x-card>
            </x-record-section>
        @else
            <div id="notesList" data-mh-part></div>
        @endif
    </div>
</x-layouts.admin>
