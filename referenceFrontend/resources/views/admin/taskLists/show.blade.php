{{--
    A task list's tasks (App\Http\Controllers\Admin\TaskLists\ShowTaskList, QUE-2) as one kit table (<x-table>), the
    same for every task list, which stacks each row into a block on a phone. Its columns: Task, what the task is
    about, the person's link where it is about one and otherwise its title, which leads to where it is fixed
    ($links, by task, null where it leads nowhere the person may go), with under it, muted, the line the task list
    adds (the class and its first day, what the source should show, the refund owed, a person's points with the
    threshold they reach and their newest violation's type and day, and so on); Details, the
    facts the task list gives beside it: for a security event its limit and what it was counted against as far as
    the API gives them to the person, for a fault the type of its record and, where it came back after a
    resolution, the mark Came back with when and by whom it was last resolved, and for a task about a person
    that leads on to a second record, the link to it; Waiting since, or, on a task list that counts repeats
    ($resolvable), Count, which leads to the system log filtered by the task's fingerprint for a task of
    logged errors, First seen and Last seen; Assignee, the person and since when, Unassigned, or Someone you
    may not see; Notes, their count, or Add note, which opens the task's notes in the kit's modal
    (App\Http\Controllers\Admin\TaskLists\ShowTaskNotes); and the row's actions: a payment's Refund and
    Record a refund made outside (App\Http\Controllers\Admin\Money\Payments\RefundOfItem), each drawn disabled
    where the person may not make the call its form makes; Resolve, on a task list that counts repeats alone;
    and More, the kit's dropdown: Assign to me, Assign to… (the kit's search of the roll in a modal,
    App\Http\Controllers\Admin\TaskLists\FindTaskAssignee, drawn disabled for a person who may not list
    people), Unassign, drawn disabled with a few words where nobody is assigned, and Add note.

    Over the tasks stands the list's bar (<x-list-bar>, $bar), drawn from what the list declares
    (App\Http\Controllers\Admin\TaskLists\TasksList): the Assignee pill (Any, Me, Unassigned, Find a
    person…), sent by its Apply, then Sort, the oldest first or the newest first, which redraw the bar and the
    tasks in place, the address following. List settings opens the task list's settings in a modal, and is drawn
    disabled where the person may not change them. The form of a row's acts carries the task's version tag
    and the assignee, the order and the page of the list it was sent from, and an answer about a task no
    longer on this page is shown at the top of the tasks.

    Every form of a row acts in place (public/assets/parts.js) and redraws the tasks with their pager
    (\App\Http\Controllers\Admin\TaskLists\ShowTaskList::ITEMS), and so does a save of List settings, of a note or of a refund recorded outside, in its
    modal. A refusal is drawn in its row, beside its form. A refund ordered from a task leads on to the
    order's page, where it is confirmed.
--}}
@use('App\Support\Admin\Words')
@use('App\Support\Admin\TaskListWords')
@use('App\Support\Admin\SystemWords')
@use('App\Http\Controllers\Admin\TaskLists\TaskForm')
@use('App\Http\Controllers\Admin\Money\Payments\RefundOfItem')
@use('App\Support\Admin\RecordTags')
@php
    $taskListRole = [\App\ApiClient\Relationship::TaskListRole];
    $onPage = array_map(static fn ($item): string => $item->id, $items->items);
    $answeredItem = TaskForm::itemOf($faults->form);
    $word = static fn (string $of, \BackedEnum|string $value): string => trim(view('admin.taskLists.words', ['of' => $of, 'value' => $value])->render());
    $gone = $answeredItem !== null && ! in_array($answeredItem, $onPage, true) ? $faults->refusalFor((string) $faults->form) : null;
    $headings = ['Task', 'Details', ...($resolvable ? ['Count', 'First seen', 'Last seen'] : ['Waiting since']), 'Assignee', 'Notes', 'Actions'];
@endphp
<x-layouts.admin :title="TaskListWords::title($taskList, 2)">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
        <script src="/assets/pillsField.js?v={{ (int) filemtime(public_path('assets/pillsField.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="TaskListWords::title($taskList, 2)" :back="route('admin.home')" back-label="Needs Attention">
        <x-slot:actions>
            <x-button :href="route('admin.taskLists.settings', ['taskListKey' => $taskList->value])" modal :target="\App\Http\Controllers\Admin\TaskLists\ShowTaskList::ITEMS" testid="listSettings" operation="changeTaskList">List settings</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-list-bar :bar="$bar" :label="TaskListWords::title($taskList, 2)" class="mb-3" />

    <x-list-bar.results>
        <div id="{{ \App\Http\Controllers\Admin\TaskLists\ShowTaskList::ITEMS }}" data-mh-part>
            @if ($gone !== null)
                <div class="mb-3" data-testid="itemGone">
                    <p class="mb-1">That task is no longer on this page.</p>
                    <x-refusal :refusal="$gone" />
                </div>
            @endif
            <div class="card">
                @if ($items->items === [])
                    <x-empty testid="emptyTaskList">Nothing is in this list now.</x-empty>
                @else
                    <x-table :headings="$headings" :label="TaskListWords::title($taskList, 2)" actions data-testid="tasks">
                        @foreach ($items->items as $row)
                            @php
                                $type = $row->record->type instanceof \BackedEnum ? (string) $row->record->type->value : $row->record->type;
                                $link = $links[$row->id] ?? null;
                                $heading = $row->title ?? match (true) {
                                    $row->securityEvent !== null => $word('event', $row->securityEvent->type).', '.($row->securityEvent->count === 1 ? 'once' : $row->securityEvent->count.' times'),
                                    $row->refundNotMade !== null => 'A refund not made',
                                    default => TaskListWords::record($taskList, $type) ?? $word('record', $type),
                                };
                                $rowForm = TaskForm::name('row', $row->id);
                                $here = ['taskListKey' => $taskList->value, 'taskId' => $row->id];
                            @endphp
                            <tr id="item-{{ $row->id }}" data-testid="task">
                                <td>
                                    @if ($row->person !== null)
                                        <x-person-link :person="$row->person" data-testid="itemPerson" />
                                    @elseif ($link !== null)
                                        <a href="{{ $link['address'] }}" data-testid="itemLeadsTo">{{ $heading }}</a>
                                    @else
                                        <span data-testid="itemTitle">{{ $heading }}</span>
                                    @endif
                                    @if ($row->refundNotMade !== null)
                                        <span class="d-block text-secondary small" data-testid="itemRefundNotMade">{{ TaskListWords::refundNotMade($row->refundNotMade) }}</span>
                                    @endif
                                    @if ($row->firstTerm !== null)
                                        <span class="d-block text-secondary small" data-testid="itemFirstTerm">{{ TaskListWords::firstTerm($row->firstTerm) }}</span>
                                    @endif
                                    @if ($row->sourceRoll !== null)
                                        <span class="d-block text-secondary small" data-testid="itemSourceRoll">{{ TaskListWords::sourceRollWanted($row->sourceRoll) }}</span>
                                        @if (TaskListWords::sourceRollDays($row->sourceRoll) !== null)
                                            <span class="d-block text-secondary small">{{ TaskListWords::sourceRollDays($row->sourceRoll) }}</span>
                                        @endif
                                        @if (TaskListWords::sourceRollJudgedBy($row->sourceRoll) !== null)
                                            <span class="d-block text-secondary small" data-testid="itemSourceRollJudgedBy">{{ TaskListWords::sourceRollJudgedBy($row->sourceRoll) }}</span>
                                        @endif
                                        @if ($row->sourceRoll->lastWrite !== null)
                                            <span class="d-block text-secondary small" data-testid="itemSourceRollLastWrite">Last written <x-moment :at="$row->sourceRoll->lastWrite->at" />: {{ TaskListWords::sourceRollWrite($row->sourceRoll->lastWrite) }}</span>
                                        @endif
                                    @endif
                                    @if ($row->sessionListing !== null)
                                        <span class="d-block text-secondary small" data-testid="itemEventListing">{{ TaskListWords::eventListing($row->sessionListing) }}</span>
                                    @endif
                                    @if ($row->unitToClear !== null)
                                        <span class="d-block text-secondary small" data-testid="itemUnitToClear">{{ TaskListWords::unitToClear($row->unitToClear) }}</span>
                                    @endif
                                    @if ($row->violationReview !== null)
                                        <span class="d-block text-secondary small" data-testid="itemViolationReview">{{ TaskListWords::violationReview($row->violationReview) }}. Newest: {{ $row->violationReview->violationType->name }}, <x-moment :at="$row->violationReview->occurredAt" day /></span>
                                    @endif
                                    @if ($row->personEarning !== null)
                                        <span class="d-block text-secondary small" data-testid="itemPersonEarning">{{ TaskListWords::personEarning($row->personEarning, $row->person?->name) }}</span>
                                    @endif
                                    @if ($row->reimbursementRequest !== null)
                                        <span class="d-block text-secondary small" data-testid="itemReimbursementRequest">{{ TaskListWords::reimbursementRequest($row->reimbursementRequest, $row->person?->name) }}</span>
                                    @endif
                                    @if (($notEarned[$row->id]['line'] ?? null) !== null)
                                        <span class="d-block text-secondary small" data-testid="itemRegistration">{{ $notEarned[$row->id]['line'] }}</span>
                                    @endif
                                </td>
                                <td data-testid="itemDetails">
                                    @if ($row->securityEvent !== null)
                                        @if ($row->securityEvent->rateLimitClass !== null)
                                            <span class="d-block">{{ Words::of($row->securityEvent->rateLimitClass) }}{{ $row->securityEvent->countedBy !== null ? ', per '.(str_starts_with($word('per', $row->securityEvent->countedBy), 'IP') ? $word('per', $row->securityEvent->countedBy) : lcfirst($word('per', $row->securityEvent->countedBy))) : '' }}</span>
                                        @endif
                                        <span class="d-block" data-testid="eventSubject">
                                            @if ($row->securityEvent->subject !== null)
                                                <code>{{ $row->securityEvent->subject }}</code>
                                            @else
                                                <span class="text-secondary">Not shown to you</span>
                                            @endif
                                        </span>
                                    @elseif ($resolvable)
                                        <span class="d-block" data-testid="itemType">{{ $word('record', $type) }}</span>
                                    @endif
                                    @if ($row->person !== null && $link !== null)
                                        <a href="{{ $link['address'] }}" data-testid="itemLeadsTo">{{ $link['label'] }}</a>
                                    @endif
                                    @if ($row->lastResolution !== null)
                                        <span class="d-block small" data-testid="cameBack">
                                            <x-status tone="warning">Came back</x-status>
                                            <span class="text-secondary">resolved <x-moment :at="$row->lastResolution->at" />@if ($row->lastResolution->by !== null) by {{ $row->lastResolution->by->name }}@elseif ($row->lastResolution->byIntegrationKey !== null) by {{ $row->lastResolution->byIntegrationKey->name }}@endif</span>
                                        </span>
                                    @endif
                                </td>
                                @if ($resolvable)
                                    <td data-testid="itemCount">
                                        @if ($row->fingerprint !== null)
                                            <x-button variant="link" small :href="route('admin.log', ['fingerprint' => $row->fingerprint])" testid="itemCountLink" operation="listLogEntries">{{ SystemWords::number((int) $row->count) }}</x-button>
                                        @else
                                            {{ SystemWords::number((int) $row->count) }}
                                        @endif
                                    </td>
                                    <td><x-moment :at="$row->since" /></td>
                                    <td>@if ($row->lastSeenAt !== null)<x-moment :at="$row->lastSeenAt" />@endif</td>
                                @else
                                    <td><x-moment :at="$row->since" /></td>
                                @endif
                                <td data-testid="assignee">
                                    @if ($row->assignedAt === null)
                                        <span class="text-secondary">Unassigned</span>
                                    @else
                                        @if ($row->assignee === null)
                                            Someone you may not see
                                        @else
                                            <x-person-link :person="$row->assignee" />
                                        @endif
                                        <span class="d-block text-secondary small">since <x-moment :at="$row->assignedAt" /></span>
                                    @endif
                                </td>
                                <td>
                                    <x-button variant="link" small :href="route('admin.taskLists.notes', [...$here, ...$kept])" modal :target="\App\Http\Controllers\Admin\TaskLists\ShowTaskList::ITEMS" testid="notesLink">{{ $row->notes === [] ? 'Add note' : (count($row->notes) === 1 ? '1 note' : SystemWords::number(count($row->notes)).' notes') }}</x-button>
                                </td>
                                <td>
                                    @include('admin.shared.formRefusal', ['form' => $rowForm])
                                    @include('admin.shared.formRefusal', ['form' => TaskForm::name('note', $row->id)])
                                    <div class="btn-list flex-nowrap justify-content-end">
                                        @if ($row->refundNotMade !== null)
                                            @if (TaskListWords::refundsHere($row->refundNotMade))
                                                <x-button small :href="route('admin.payments.refund', ['paymentId' => $row->record->id, ...RefundOfItem::query($row->refundNotMade)])" modal :target="\App\Http\Controllers\Admin\TaskLists\ShowTaskList::ITEMS" testid="itemRefund" operation="orderRefund">Refund</x-button>
                                            @endif
                                            <x-button small :href="route('admin.payments.externalRefund', ['paymentId' => $row->record->id, ...RefundOfItem::query($row->refundNotMade)])" modal :target="\App\Http\Controllers\Admin\TaskLists\ShowTaskList::ITEMS" testid="itemExternalRefund" operation="recordExternalRefund">Record a refund made outside</x-button>
                                        @endif
                                        <form method="post" action="{{ route('admin.taskLists.assign', $here) }}" class="d-flex gap-2 m-0" data-mh-target="{{ \App\Http\Controllers\Admin\TaskLists\ShowTaskList::ITEMS }}">
                                            @csrf
                                            <x-record-tag :etag="RecordTags::forForm(request(), $rowForm, $row->etag)" />
                                            @include('admin.taskLists.backTo')
                                            @if ($resolvable)
                                                <x-button small :formaction="route('admin.taskLists.resolve', $here)" testid="resolve" operation="resolveTask" :relationships="$taskListRole">Resolve</x-button>
                                            @endif
                                            <x-dropdown label="More" small align="end" :testid="'more-'.$row->id">
                                                <x-dropdown.item name="personId" :value="$personId" testid="assignToMe" operation="setTaskAssignee" :relationships="$taskListRole">Assign to me</x-dropdown.item>
                                                <x-dropdown.item :href="route('admin.taskLists.findAssignee', [...$here, ...$kept])" modal data-mh-page testid="assignTo" operation="setTaskAssignee" :relationships="$taskListRole" :when="$mayFindPeople">Assign to…</x-dropdown.item>
                                                <x-dropdown.item :formaction="route('admin.taskLists.unassign', $here)" testid="unassign" operation="clearTaskAssignee" :relationships="$taskListRole" :when="$row->assignedAt !== null" words="Nobody is assigned">Unassign</x-dropdown.item>
                                                <x-dropdown.divider />
                                                <x-dropdown.item :href="route('admin.taskLists.notes', [...$here, ...$kept])" modal :target="\App\Http\Controllers\Admin\TaskLists\ShowTaskList::ITEMS" testid="addNote" operation="addTaskNote" :relationships="$taskListRole">Add note</x-dropdown.item>
                                            </x-dropdown>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                @if ($items->items !== [] || $cursor !== null)
                    <x-pager :list="$items" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.taskLists.show', ['taskListKey' => $taskList->value, ...$listQuery]) : null" :previous="$items->previousCursor !== null ? route('admin.taskLists.show', ['taskListKey' => $taskList->value, ...$listQuery, 'cursor' => $items->previousCursor]) : null" :next="$items->nextCursor !== null ? route('admin.taskLists.show', ['taskListKey' => $taskList->value, ...$listQuery, 'cursor' => $items->nextCursor]) : null" label="Pages of the list" />
                @endif
            </div>
        </div>
    </x-list-bar.results>
</x-layouts.admin>
