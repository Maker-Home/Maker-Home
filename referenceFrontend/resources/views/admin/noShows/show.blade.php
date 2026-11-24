{{--
    One block from registering for missed classes (App\Http\Controllers\Admin\NoShows\ShowBlock, EVT-21):
    $block as readRegistrationBlock answers it, titled by the person's name, back to No-shows. Its facts:
    the person, with a link to their page, how many no-shows it counts, its status, its length in days and
    the day it holds until, in the organization's time zone ($zone). A block that waits offers Approve,
    behind the confirm box that says until which day the person cannot register, sending $approveKey, and
    Decline, a box that asks the reason, sending $declineKey; one that holds offers End block. Each is drawn
    disabled where the person may not make its call (approveRegistrationBlock, declineRegistrationBlock,
    endRegistrationBlock), saying so in the words the appeal's page
    uses (ShowAppeal::NO_PERMISSION). Under them, the person's no-shows
    ($noShows) and blocks ($blocks), each or its refusal (admin.noShows.tables), the row of the no-show that
    called for this block marked. Each act acts in place (public/assets/parts.js): Approve, Decline and
    End block redraw the head, the facts and the history (ShowBlock::WHOLE), and a refusal of one is drawn
    under the head in the server's words; a row's act redraws the history, its refusal at its top.
--}}
@use('App\ApiClient\RegistrationBlockStatus')
@use('App\Http\Controllers\Admin\NoShows\NoShowForms')
@use('App\Http\Controllers\Admin\NoShows\ShowAppeal')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\NoShowWords')
@php
    $from = [NoShowForms::FROM_BLOCK => $block->id];
    $until = NoShowWords::day($block->endsAt, $zone);
@endphp
<x-layouts.admin :title="$block->person->name">
    <div id="blockHead" data-mh-part>
    <x-page-header :title="$block->person->name" :back="route('admin.noShows.index')" back-label="No-shows">
        <x-slot:actions>
            <div class="btn-list">
                @if ($block->status === RegistrationBlockStatus::Pending)
                    @php($approve = $block->days === null ? 'Approve block' : 'Approve '.$block->days.'-day block')
                    <x-permitted-action operation="approveRegistrationBlock" :label="$approve" testid="approveBlock" :words="ShowAppeal::NO_PERMISSION">
                        <x-confirm-action id="approveBlock" testid="approveBlock" :label="$approve" tone="primary" title="Approve this block?" :confirm="$approve"
                                          :action="route('admin.noShows.approval', ['registrationBlockId' => $block->id])"
                                          :target="\App\Http\Controllers\Admin\NoShows\ShowBlock::WHOLE"
                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), NoShowForms::APPROVE, $block->etag)">
                            <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $approveKey }}"></x-slot:fields>
                            <p class="mb-0" data-testid="approveWords">{{ $block->person->name }} can't register for classes until {{ $until }}.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                    <x-permitted-action operation="declineRegistrationBlock" label="Decline" testid="declineBlock" :words="ShowAppeal::NO_PERMISSION">
                        <x-confirm-action id="declineBlock" testid="declineBlock" label="Decline" title="Decline this block?" confirm="Decline"
                                          :action="route('admin.noShows.decline', ['registrationBlockId' => $block->id])"
                                          :target="\App\Http\Controllers\Admin\NoShows\ShowBlock::WHOLE"
                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), NoShowForms::DECLINE, $block->etag)">
                            <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $declineKey }}"></x-slot:fields>
                            <div class="mb-0">
                                <label class="form-label required" for="declineBlock-reason">Reason</label>
                                <textarea class="form-control" id="declineBlock-reason" name="reason" rows="3" required></textarea>
                            </div>
                        </x-confirm-action>
                    </x-permitted-action>
                @elseif ($block->status === RegistrationBlockStatus::Active)
                    @include('admin.noShows.endBlock', ['ended' => $block, 'id' => 'endBlock', 'small' => false, 'from' => $from, 'words' => ShowAppeal::NO_PERMISSION])
                @endif
            </div>
        </x-slot:actions>
    </x-page-header>
    @include('admin.noShows.refused', ['forms' => 'approveBlock|declineBlock|endBlock-'])
    </div>
    @include('admin.shared.done')

    <div id="blockFacts" data-mh-part>
    <x-facts class="mb-3" testid="blockFacts">
        <div class="mh-fact">
            <dt class="mh-fact__label">Person</dt>
            <dd class="mh-fact__value"><a href="{{ route('admin.people.show', ['personId' => $block->person->id]) }}" data-testid="blockPerson">{{ $block->person->name }}</a></dd>
        </div>
        <x-facts.fact label="No-shows" :value="(string) ($block->noShowCount ?? '—')" />
        <x-facts.fact label="Status" :value="NoShowWords::status($block->status)" />
        <x-facts.fact label="Length" :value="NoShowWords::length($block)" />
        <x-facts.fact label="Until" :value="$until" />
    </x-facts>
    </div>

    <x-card title="History" id="blockHistoryTitle" testid="blockHistory">
        @include('admin.noShows.tables', ['tableId' => 'block', 'endOnRows' => false, 'current' => $block->id])
    </x-card>
</x-layouts.admin>
