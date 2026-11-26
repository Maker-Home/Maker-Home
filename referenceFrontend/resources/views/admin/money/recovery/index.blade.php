{{--
    The payments board (App\Http\Controllers\Admin\Money\Recovery\ListRecoveryCases, PAY-35, ADM-12,
    PAY-26, ADM-1): $cases a page of the API's list, or null where the API refused, with $refusal then,
    shown above the rows; $cursor the page's cursor and $kept the address's filters, for the pager;
    $everyOpen whether every case or every open one is asked, where an empty list says nobody is behind;
    and $today the organization's day. Over it stands the list's bar
    (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\Money\Recovery\RecoveryCaseList): Views, with the built-in views Open, With
    admins, Waiting on member, Retrying, Recovered and Ended; then one form with Status, Type, First due,
    Contact logged and On hold, sent by its one Apply; then Clear all. Each row names the payer, leading to
    their page, and what is affected, leading to the case where $caseLinks has its address; then what is
    owed, the days overdue, the status (and "On hold"), the last message, when the link was opened, the
    last contact and the next step. An open row offers Log a contact, a form in a modal, and, where it is
    not held, Send a reminder, an "are you sure" box carrying its key from $reminderKeys, each drawn
    disabled where the person may not make the call it makes. On a phone the table is a stack of blocks.

    Send a reminder, behind its "are you sure", and the save of Log a contact act in place
    (public/assets/parts.js): each comes back to the board as the person had it and redraws its results,
    with a refusal of the reminder in the row it is about.
--}}
@use('App\Http\Controllers\Admin\Money\Recovery\ListRecoveryCases')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Admin\RecoveryWords')
<x-layouts.admin title="Payments">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Payments">
        Payments that failed and are still being followed up, the oldest first.
    </x-page-header>
    @include('admin.money.payments.filter', ['at' => 'toRecover'])

    <x-tab-panel>
        @include('admin.shared.done')
        <x-list-bar :bar="$bar" label="Cases" class="mb-3" />

        <x-list-bar.results>
            <x-card title="Cases" id="casesTitle" flush testid="recoveryCases">
                @if ($refusal !== null)
                    <div class="card-body"><x-refusal :refusal="$refusal" /></div>
                @elseif ($cases->items === [])
                    <x-empty testid="noCases">{{ $everyOpen ? 'Nobody is behind.' : 'No case is in this list.' }}</x-empty>
                @else
                    <x-table label="Cases" :headings="['Payer', 'For', 'Owed', 'Days overdue', 'Status', 'Last message', 'Link opened', 'Last contact', 'Next step', '']" actions>
                        @foreach ($cases->items as $case)
                            @php($open = BillingWords::caseIsOpen($case->standing))
                            <tr data-testid="caseRow">
                                <td><x-person-link :id="$case->payer->id" :name="$case->payer->name" /></td>
                                <td>
                                    @if (isset($caseLinks[$case->id]))
                                        <a href="{{ $caseLinks[$case->id] }}" data-testid="caseLink">{{ $case->words }}</a>
                                    @else
                                        {{ $case->words }}
                                    @endif
                                </td>
                                <td>{{ MoneyWords::money($case->owed) }}</td>
                                <td>{{ RecoveryWords::daysOverdue($case->dueOn, $today) }}</td>
                                <td>
                                    <span class="{{ BillingWords::caseBadge($case->standing) }}">{{ BillingWords::caseStanding($case->standing) }}</span>
                                    @if ($case->hold !== null)
                                        <span class="badge bg-info-lt" data-testid="onHold">On hold</span>
                                    @endif
                                </td>
                                <td>@if ($case->lastMessageAt !== null)<x-moment :at="$case->lastMessageAt" />@else None @endif</td>
                                <td>@if ($case->linkOpenedAt !== null)<x-moment :at="$case->linkOpenedAt" />@else Not opened @endif</td>
                                <td>@if ($case->lastContactAt !== null)<x-moment :at="$case->lastContactAt" />@else None @endif</td>
                                <td>{{ $open ? RecoveryWords::nextStep($case->nextStep) : 'None' }}</td>
                                <td>
                                    @include('admin.shared.formRefusal', ['form' => ListRecoveryCases::reminderForm($case->id)])
                                    @if ($open)
                                        <div class="btn-list">
                                            <x-permitted-action operation="addRecoveryCaseNote" label="Log a contact" testid="logContact" small>
                                                <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.recoveryCases.contact', ['recoveryCaseId' => $case->id, 'return' => 'board']) }}" data-mh-modal data-mh-target="{{ \App\Support\Admin\Lists\ListBar::RESULTS }}" data-testid="logContact">Log a contact</a>
                                            </x-permitted-action>
                                            @if (isset($reminderKeys[$case->id]))
                                                <x-permitted-action operation="sendRecoveryCaseReminder" label="Send a reminder" testid="sendReminder" small>
                                                    <x-confirm-action :id="'remind'.$case->id" testid="sendReminder" label="Send a reminder" tone="primary" small
                                                                      :title="'Send '.$case->payer->name.' a reminder?'" confirm="Send the reminder"
                                                                      :action="route('admin.recoveryCases.remind', ['recoveryCaseId' => $case->id])" :target="\App\Support\Admin\Lists\ListBar::RESULTS">
                                                        <x-slot:fields>
                                                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $reminderKeys[$case->id] }}">
                                                            <input type="hidden" name="return" value="board">
                                                        </x-slot:fields>
                                                        <p class="text-secondary">They get the payment problem notice again, with a new link to pay {{ MoneyWords::money($case->owed) }}.</p>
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
                <x-admin.pager :list="$cases" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.recoveryCases.index', $kept) : null"
                               :previous="$cases !== null && $cases->previousCursor !== null ? route('admin.recoveryCases.index', [...$kept, 'cursor' => $cases->previousCursor]) : null"
                               :next="$cases !== null && $cases->nextCursor !== null ? route('admin.recoveryCases.index', [...$kept, 'cursor' => $cases->nextCursor]) : null" label="Pages of the cases" />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
