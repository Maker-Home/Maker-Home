{{--
    One block from registering for missed classes (App\Http\Controllers\Admin\NoShows\ShowBlock, EVT-21, ADM-1),
    a record's page with no field of its own, under its head (<x-record-head>, the part #blockHead), which stays
    in view: the way back and stepping ($steps), the title "Block: " and the person's name, and in the head's
    line its status, in its tone. It has no Save. A block that waits has Approve as its one main act, where Save
    would stand: the confirm box that says until which day the person cannot register, sending $approveKey; and
    Decline in More, a box that asks the reason, sending $declineKey. A block that holds has End block as its one
    main act, a box that asks the reason. A decided block has no act. Each is drawn disabled with the kit's words
    where the person may not make its call (approveRegistrationBlock, declineRegistrationBlock,
    endRegistrationBlock), and each carries the block's version tag as the page read it.

    Under the head, the part #blockActs: the refusal of Approve, Decline or End block, in the server's words, as
    the page's notice. Then the two sections the head links to. Block (#blockFacts, a part): the person, with a
    link to their page, how many no-shows it counts, its status, its length in days and the day it holds until,
    in the organization's time zone ($zone). History: the person's no-shows ($noShows) and blocks ($blocks),
    each or its refusal, which costs that table alone (admin.noShows.tables), the row of the no-show that called
    for this block marked; the no-shows' pager keeps the place the page was opened from.

    Each act acts in place (public/assets/parts.js) and comes back to the page as it was opened: Approve,
    Decline and End block redraw the head, the notice under it, the facts and the history (ShowBlock::WHOLE); a
    row's act redraws the history, its refusal at its top.
--}}
@use('App\ApiClient\RegistrationBlockStatus')
@use('App\Http\Controllers\Admin\NoShows\NoShowForms')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\Lists\ListAddress')
@use('App\Support\Admin\NoShowWords')
@use('App\Support\Admin\RecordTags')
@php
    $from = [NoShowForms::FROM_BLOCK => $block->id];
    $until = NoShowWords::day($block->endsAt, $zone);
    $title = 'Block: '.$block->person->name;
    $tone = NoShowWords::tone($block->status);
    $waits = $block->status === RegistrationBlockStatus::Pending;
    $holds = $block->status === RegistrationBlockStatus::Active;
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="blockHead" :tone="$tone" :sections="['blockSection' => 'Block', 'blockHistorySection' => 'History']">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="blockStatus">{{ NoShowWords::status($block->status) }}</x-status>
        </x-slot:line>
        @if ($waits)
            <x-slot:actions>
                <x-permitted-action item operation="declineRegistrationBlock" label="Decline" testid="declineBlock">
                    <x-confirm-action item id="declineBlock" testid="declineBlock" label="Decline" title="Decline this block?" confirm="Decline"
                                      :action="route('admin.noShows.decline', ['registrationBlockId' => $block->id])"
                                      :target="\App\Http\Controllers\Admin\NoShows\ShowBlock::WHOLE"
                                      :etag="RecordTags::forForm(request(), NoShowForms::DECLINE, $block->etag)">
                        <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $declineKey }}"></x-slot:fields>
                        <x-field field="reason" id="declineBlock-reason" label="Reason" type="textarea" required />
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
            <x-slot:act>
                @php($approve = $block->days === null ? 'Approve block' : 'Approve '.$block->days.'-day block')
                <x-permitted-action operation="approveRegistrationBlock" :label="$approve" testid="approveBlock" small>
                    <x-confirm-action id="approveBlock" testid="approveBlock" :label="$approve" small tone="primary" title="Approve this block?" :confirm="$approve"
                                      :action="route('admin.noShows.approval', ['registrationBlockId' => $block->id])"
                                      :target="\App\Http\Controllers\Admin\NoShows\ShowBlock::WHOLE"
                                      :etag="RecordTags::forForm(request(), NoShowForms::APPROVE, $block->etag)">
                        <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $approveKey }}"></x-slot:fields>
                        <p class="mb-0" data-testid="approveWords">{{ $block->person->name }} can't register for classes until {{ $until }}.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:act>
        @elseif ($holds)
            <x-slot:act>
                @include('admin.noShows.endBlock', ['ended' => $block, 'id' => 'endBlock', 'small' => true, 'inHead' => true, 'from' => $from])
            </x-slot:act>
        @endif
    </x-record-head>

    <div class="mh-record">
        <div id="blockActs" data-mh-part>
            @include('admin.noShows.refused', ['forms' => 'approveBlock|declineBlock|endBlock-', 'asNotice' => true])
        </div>

        <x-record-section id="blockSection" title="Block" testid="sectionBlock">
            <div id="blockFacts" data-mh-part>
                <x-facts class="mb-3" testid="blockFacts">
                    <div class="mh-fact">
                        <dt class="mh-fact__label">Person</dt>
                        <dd class="mh-fact__value"><x-person-link :id="$block->person->id" :name="$block->person->name" data-testid="blockPerson" /></dd>
                    </div>
                    <x-facts.fact label="No-shows" :value="(string) ($block->noShowCount ?? '—')" />
                    <x-facts.fact label="Status" :value="NoShowWords::status($block->status)" />
                    <x-facts.fact label="Length" :value="NoShowWords::length($block)" />
                    <x-facts.fact label="Until" :value="$until" />
                </x-facts>
            </div>
        </x-record-section>

        <x-record-section id="blockHistorySection" title="History" testid="sectionHistory">
            <x-card title="History" id="blockHistoryTitle" testid="blockHistory" :level="3">
                @include('admin.noShows.tables', ['tableId' => 'block', 'endOnRows' => false, 'current' => $block->id, 'pagerFilters' => [ListAddress::FIELD]])
            </x-card>
        </x-record-section>
    </div>
</x-layouts.admin>
