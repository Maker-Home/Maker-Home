{{--
    The payments board (App\Http\Controllers\Admin\Money\Recovery\ListRecoveryCases, PAY-35, ADM-12,
    PAY-26): $cases a page of the API's list, $status the status chosen ("open" by default), $filters the
    filters on as the address carries them, $cursor the page's cursor and $today the organization's day.
    The chips choose a status; the filters a type, cases overdue more than some days, whether a contact
    was logged and whether a hold is in force. Each row names the payer, leading to their page, and what
    is affected, leading to the case where $caseLinks has its address; then what is owed, the days overdue,
    the status (and "On hold"), the last message, when the link was opened, the last contact and the next
    step. An open row offers Log a contact, a form in a modal, and, where it is not held, Send a reminder,
    an "are you sure" box carrying its key from $reminderKeys, each drawn disabled where the person may
    not work cases ($mayWork). On a phone the table is a stack
    of blocks.
--}}
@use('App\Http\Controllers\Admin\Money\Recovery\ListRecoveryCases')
@use('App\Support\Admin\BillingWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Admin\RecoveryWords')
@php
    $chips = [];
    foreach (RecoveryWords::statusChoices() as $value => $words) {
        $chips[] = ['label' => $words, 'href' => route('admin.recoveryCases.index', array_filter([...$filters, 'status' => $value === RecoveryWords::OPEN ? null : $value])), 'current' => $status === $value];
    }
    $types = ['' => 'Any'];
    foreach (RecoveryWords::TYPES as $one) {
        $types[$one->value] = MoneyWords::lineType($one);
    }
    $active = count(array_diff_key($filters, ['status' => true]));
@endphp
<x-layouts.admin title="Payments">
    <x-page-header title="Payments">
        Payments that failed and are still being followed up, the oldest first.
    </x-page-header>
    @include('admin.shared.done')
    @include('admin.money.payments.filter', ['at' => 'toRecover'])
    @foreach ($reminderKeys as $caseId => $key)
        @include('admin.shared.formRefusal', ['form' => ListRecoveryCases::reminderForm($caseId)])
    @endforeach
    <x-chips label="Status" :chips="$chips" class="mb-3" data-testid="statusChips" />
    <x-filters :action="route('admin.recoveryCases.index')" id="caseFilters" :active="$active" label="Filter the cases" data-testid="caseFilters">
        @if (isset($filters['status']))
            <input type="hidden" name="status" value="{{ $filters['status'] }}">
        @endif
        <div>
            <label class="form-label" for="filterType">Type</label>
            <select class="form-select" id="filterType" name="type">
                @foreach ($types as $value => $words)
                    <option value="{{ $value }}" @selected(($filters['type'] ?? '') === $value)>{{ $words }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="form-label" for="filterOverdue">Overdue more than (days)</label>
            <input type="number" class="form-control" id="filterOverdue" name="overdue" min="0" max="3650" step="1" value="{{ $filters['overdue'] ?? '' }}">
        </div>
        <x-choices name="contacted" label="Contact" :choices="['' => 'Any', 'yes' => 'Logged', 'no' => 'None']" :value="$filters['contacted'] ?? ''" id="filterContacted" />
        <x-choices name="held" label="On hold" :choices="['' => 'Any', 'yes' => 'Yes', 'no' => 'No']" :value="$filters['held'] ?? ''" id="filterHeld" />
    </x-filters>
    <x-card title="Cases" id="casesTitle" flush testid="recoveryCases">
        @if ($cases->items === [])
            <x-empty testid="noCases">{{ $status === RecoveryWords::OPEN && $active === 0 ? 'Nobody is behind.' : 'No case is in this list.' }}</x-empty>
        @else
            <x-table label="Cases" :headings="['Payer', 'For', 'Owed', 'Days overdue', 'Status', 'Last message', 'Link opened', 'Last contact', 'Next step', '']" actions>
                @foreach ($cases->items as $case)
                    @php($open = BillingWords::caseIsOpen($case->standing))
                    <tr data-testid="caseRow">
                        <td><a href="{{ route('admin.people.show', ['personId' => $case->payer->id]) }}">{{ $case->payer->name }}</a></td>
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
                            @if ($open)
                                <div class="btn-list">
                                    <x-permitted-action :when="$mayWork" label="Log a contact" testid="logContact" small>
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.recoveryCases.contact', ['recoveryCaseId' => $case->id, 'return' => 'board']) }}" data-mh-modal data-testid="logContact">Log a contact</a>
                                    </x-permitted-action>
                                    @if (isset($reminderKeys[$case->id]))
                                        <x-permitted-action :when="$mayWork" label="Send a reminder" testid="sendReminder" small>
                                            <x-confirm-action :id="'remind'.$case->id" testid="sendReminder" label="Send a reminder" tone="primary" small
                                                              :title="'Send '.$case->payer->name.' a reminder?'" confirm="Send the reminder"
                                                              :action="route('admin.recoveryCases.remind', ['recoveryCaseId' => $case->id])">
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
        <x-admin.pager footer :first="$cursor !== null ? route('admin.recoveryCases.index', $filters) : null"
                       :next="$cases->nextCursor !== null ? route('admin.recoveryCases.index', [...$filters, 'cursor' => $cases->nextCursor]) : null" label="Pages of the cases" />
    </x-card>
</x-layouts.admin>
