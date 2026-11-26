{{--
    One case of a failed payment (App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase, PAY-21 to
    PAY-26, PAY-35, R647, R172): $case as read, $today the organization's day. The header names the payer,
    with where the case stands; an open case offers Log a contact and Hold, each a form in a modal, Send a
    reminder (where $reminderKey, so not while held) or Release, each an "are you sure" box, for a
    membership's case Extend grace, a form in a modal, and Close, each drawn disabled for a person who may
    not make the call it makes; Extend grace is drawn disabled too where the case gives no last day of grace,
    since the membership is then not past its last paid day and the API would refuse it. The summary gives
    the payer, what it is for, what it owes, the days overdue from the day it was due, why the charge
    failed, its hold, for a membership's case the last day of its grace with the extension that stands and
    Remove extension (an "are you sure" box, drawn disabled for a person who may not remove it, its refusal under it), the
    next step, the next retry and when it was closed.
    $messages and $notes are the includes as given, a later page of one, a ShownRefusal where that page
    was refused, or null where the caller may not see them, which draws no card. The messages say when,
    the channel, the notification and its status, then whether the case's link was opened. The notes say
    who wrote each and when, and Contact where it is one; their words are plain text. Where $noteKey, the
    notes' card holds the form that adds one, its fields and its submit drawn disabled without $mayAddNote. Then each line the case is about, with its invoice, and
    each charge that tried to pay them.

    Every press acts in place (public/assets/parts.js). The page's parts, each drawn always, empty where it
    shows nothing: the head, with a refusal of Send a reminder or Release under it (#caseHead), the summary
    (#caseSummary), the messages (#messagesList) and the notes with their form (#notesList). The head's
    presses and modals name them the head first (ShowRecoveryCase::HEAD), the note's form the notes first
    (ShowRecoveryCase::NOTES). Send a reminder and Release keep their "are you sure".
--}}
@use('App\ApiClient\InvoiceLineType')
@use('App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Admin\RecoveryWords')
@use('App\Support\Api\ShownRefusal')
@php
    $noteForm = ShowRecoveryCase::NOTE_FORM;
    $open = BillingWords::caseIsOpen($case->standing);
@endphp
<x-layouts.admin :title="'Recovery case: '.$case->payer->name">
    <div id="caseHead" data-mh-part>
        <x-page-header :title="'Recovery case: '.$case->payer->name" :back="route('admin.accounts.show', ['personId' => $case->payer->id])" :back-label="$case->payer->name.'\'s account'">
            <span class="{{ BillingWords::caseBadge($case->standing) }}" data-testid="caseStanding">{{ BillingWords::caseStanding($case->standing) }}</span>
            @if ($case->hold !== null)
                <span class="badge bg-info-lt" data-testid="onHold">On hold</span>
            @endif
            @if ($open)
                <x-slot:actions>
                    <x-permitted-action operation="addRecoveryCaseNote" label="Log a contact" testid="logContact">
                        <a class="btn btn-outline-primary" href="{{ route('admin.recoveryCases.contact', ['recoveryCaseId' => $case->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD }}" data-testid="logContact">Log a contact</a>
                    </x-permitted-action>
                    @if ($reminderKey !== null)
                        <x-permitted-action operation="sendRecoveryCaseReminder" label="Send a reminder" testid="sendReminder">
                            <x-confirm-action id="sendReminder" testid="sendReminder" label="Send a reminder" tone="primary"
                                              :title="'Send '.$case->payer->name.' a reminder?'" confirm="Send the reminder"
                                              :action="route('admin.recoveryCases.remind', ['recoveryCaseId' => $case->id])" :target="\App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD">
                                <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $reminderKey }}"></x-slot:fields>
                                <p class="text-secondary">They get the payment problem notice again, with a new link to pay {{ MoneyWords::money($case->owed) }}.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    @endif
                    @if ($case->hold === null)
                        <x-permitted-action operation="holdRecoveryCase" label="Hold" testid="holdCase">
                            <a class="btn btn-outline-secondary" href="{{ route('admin.recoveryCases.hold', ['recoveryCaseId' => $case->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD }}" data-testid="holdCase">Hold</a>
                        </x-permitted-action>
                    @else
                        <x-permitted-action operation="releaseRecoveryCase" label="Release" testid="releaseHold">
                            <x-confirm-action id="releaseHold" testid="releaseHold" label="Release" tone="primary" method="delete"
                                              title="Release the hold?" confirm="Release the hold"
                                              :action="route('admin.recoveryCases.release', ['recoveryCaseId' => $case->id])" :target="\App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD"
                                              :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::RELEASE_FORM, $case->etag)">
                                <p class="text-secondary">The messages start again from the first, and the payment may be retried again.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    @endif
                    @if ($case->type === InvoiceLineType::MembershipTerm)
                        <x-permitted-action operation="extendGrace" :when="$case->graceEndsOn !== null" label="Extend grace" testid="extendGrace" :words="$mayExtendGrace ? RecoveryWords::NOT_IN_GRACE : \App\Support\Kit\NoPermission::WORDS">
                            <a class="btn btn-outline-secondary" href="{{ route('admin.recoveryCases.graceExtension', ['recoveryCaseId' => $case->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD }}" data-testid="extendGrace">Extend grace</a>
                        </x-permitted-action>
                    @endif
                    <x-permitted-action operation="closeRecoveryCase" label="Close" testid="closeCase">
                        <a class="btn btn-outline-danger" href="{{ route('admin.recoveryCases.close', ['recoveryCaseId' => $case->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD }}" data-testid="closeCase">Close</a>
                    </x-permitted-action>
                </x-slot:actions>
            @endif
        </x-page-header>
        @include('admin.shared.formRefusal', ['form' => ShowRecoveryCase::REMINDER_FORM])
        @include('admin.shared.formRefusal', ['form' => ShowRecoveryCase::RELEASE_FORM])
    </div>
    @include('admin.shared.done')
    <x-split>
        <x-slot:side>
            <x-card title="Summary" id="summaryTitle" part="caseSummary" testid="summary">
                <dl class="mb-0">
                    <dt>Payer</dt><dd><x-person-link :id="$case->payer->id" :name="$case->payer->name" data-testid="payer" /></dd>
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
                                                      title="Remove the extension?" confirm="Remove extension"
                                                      :action="route('admin.recoveryCases.clearGraceExtension', ['recoveryCaseId' => $case->id])" :target="\App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::HEAD"
                                                      :etag="$membershipTag">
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
        @if ($messages !== null)
            <x-card title="Messages" id="messagesTitle" part="messagesList" flush testid="caseMessages">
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
                    <x-admin.pager :list="$messages" target="messagesList notesList" footer :first="$cursors['messages'] !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'messages', null)) : null"
                                   :previous="$messages->previousCursor !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'messages', $messages->previousCursor)) : null"
                                   :next="$messages->nextCursor !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'messages', $messages->nextCursor)) : null" label="Pages of the messages" />
                @endif
            </x-card>
        @else
            <div id="messagesList" data-mh-part></div>
        @endif
        @if ($notes !== null)
            <x-card title="Notes" id="notesTitle" part="notesList" flush testid="caseNotes">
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
                                            <span class="badge bg-success-lt" data-testid="noteContact">Contact</span>
                                        @endif
                                    </div>
                                    <p class="mb-0">@foreach (preg_split('/\R/', $note->words) ?: [] as $line){{ $line }}@if (! $loop->last)<br>@endif @endforeach</p>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <x-admin.pager :list="$notes" target="messagesList notesList" footer :first="$cursors['notes'] !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'notes', null)) : null"
                                   :previous="$notes->previousCursor !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'notes', $notes->previousCursor)) : null"
                                   :next="$notes->nextCursor !== null ? route('admin.recoveryCases.show', ShowRecoveryCase::pageQuery($case, $cursors, 'notes', $notes->nextCursor)) : null" label="Pages of the notes" />
                    @if ($noteKey !== null)
                        <div class="card-body">
                            @include('admin.shared.formRefusal', ['form' => $noteForm])
                            <form method="post" action="{{ route('admin.recoveryCases.notes', ['recoveryCaseId' => $case->id]) }}" data-testid="noteForm" data-mh-target="{{ \App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase::NOTES }}">
                                <fieldset {{ $mayAddNote ? '' : 'disabled' }}>
                                    @csrf
                                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $noteKey }}">
                                    <input type="hidden" name="form" value="{{ $noteForm }}">
                                    @include('admin.shared.field', ['form' => $noteForm, 'field' => 'words', 'name' => 'words', 'label' => 'Note', 'type' => 'textarea', 'required' => true, 'value' => '', 'hint' => 'For the admins. The payer is not shown it.'])
                                    <div class="mb-3">
                                        <label class="form-check">
                                            <input class="form-check-input" type="checkbox" name="contact" value="1" @checked($faults->form === $noteForm && old('contact') === '1')>
                                            <span class="form-check-label">I contacted the payer</span>
                                        </label>
                                    </div>
                                    <x-permitted-action operation="addRecoveryCaseNote" label="Add note" testid="addNote">
                                        <button type="submit" class="btn btn-primary" data-testid="addNote">Add note</button>
                                    </x-permitted-action>
                                </fieldset>
                            </form>
                        </div>
                    @endif
                @endif
            </x-card>
        @else
            <div id="notesList" data-mh-part></div>
        @endif
        <x-card title="What it owes" id="linesTitle" flush testid="caseLines">
            @if (($case->lines ?? []) === [])
                <x-empty testid="noLines">No line is owed on.</x-empty>
            @else
                <x-table label="What it owes" :headings="['Line', 'Invoice', 'Owed']">
                    @foreach ($case->lines ?? [] as $line)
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
            @if (($case->charges ?? []) === [])
                <x-empty testid="noCharges">Nothing was charged: the payer has no saved payment method.</x-empty>
            @else
                <x-table label="Charges and retries" :headings="['Ordered', 'Amount', 'Status', 'Why it failed']">
                    @foreach ($case->charges ?? [] as $charge)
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
