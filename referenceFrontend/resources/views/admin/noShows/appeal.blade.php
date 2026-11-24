{{--
    One appeal of a no-show (App\Http\Controllers\Admin\NoShows\ShowAppeal, EVT-22): $appeal as
    readNoShowAppeal answers it, titled by the person's name, back to No-shows. Its facts: the person, with
    a link to their page, the class, with a link to the admin's page of it, the day it ended, the person's
    reason, and the appeal's status, with who declined it and why for one declined; and, where the page read
    the registration of the no-show ($noShowRead, readEventRegistration), whether the no-show counts, with
    its step, and the excuse that stands on it. An appeal that waits
    offers Excuse, the no-show's own box that asks the reason; End block, a box that asks the reason, while
    the block the no-show called for holds; and Decline, a box that asks the reason, sending $declineKey.
    Each is drawn disabled where the person may not make its call (excuseNoShow, endRegistrationBlock, declineNoShowAppeal), saying so in the page's
    words (ShowAppeal::NO_PERMISSION). Under them, the person's no-shows ($noShows) and blocks ($blocks),
    each or its refusal (admin.noShows.tables). Each act acts in place (public/assets/parts.js) and redraws
    the head, the facts and the history (ShowAppeal::WHOLE). Decline carries the appeal's version tag,
    Excuse the registration's as $noShowRead gives it, and End block the block's ($blockTag), as the page read
    them: a refusal of Decline or End block is drawn
    under the head in the server's words, and one of Excuse at the history's top, as a row's Excuse is.
--}}
@use('App\ApiClient\NoShowAppealStatus')
@use('App\ApiClient\RegistrationBlockStatus')
@use('App\Http\Controllers\Admin\NoShows\NoShowForms')
@use('App\Http\Controllers\Admin\NoShows\ShowAppeal')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\NoShowWords')
@php
    $from = [NoShowForms::FROM_APPEAL => $appeal->id];
    $registration = $appeal->registration;
    $waits = $appeal->status === NoShowAppealStatus::Pending;
    $blockHolds = $appeal->block !== null && $appeal->block->status === RegistrationBlockStatus::Active;
@endphp
<x-layouts.admin :title="$appeal->person->name">
    <div id="appealHead" data-mh-part>
    <x-page-header :title="$appeal->person->name" :back="route('admin.noShows.index')" back-label="No-shows">
        <x-slot:actions>
            @if ($waits)
                <div class="btn-list">
                    <x-permitted-action operation="excuseNoShow" label="Excuse" testid="appealExcuse" :words="ShowAppeal::NO_PERMISSION">
                        <x-confirm-action id="appealExcuse" testid="appealExcuse" label="Excuse" tone="primary" title="Excuse this no-show?" confirm="Excuse" method="put"
                                          :action="route('admin.noShows.excuse', ['eventRegistrationId' => $registration->id])"
                                          :target="\App\Http\Controllers\Admin\NoShows\ShowAppeal::WHOLE"
                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), NoShowForms::excuse($registration->id), $noShowRead?->etag)">
                            <x-slot:fields><input type="hidden" name="{{ NoShowForms::FROM_APPEAL }}" value="{{ $appeal->id }}"><input type="hidden" name="{{ NoShowForms::GRANTS_APPEAL }}" value="1"></x-slot:fields>
                            <div class="mb-0">
                                <label class="form-label required" for="appealExcuse-reason">Reason</label>
                                <textarea class="form-control" id="appealExcuse-reason" name="reason" rows="3" required></textarea>
                            </div>
                        </x-confirm-action>
                    </x-permitted-action>
                    @if ($blockHolds)
                        <x-permitted-action operation="endRegistrationBlock" label="End block" testid="appealEndBlock" :words="ShowAppeal::NO_PERMISSION">
                            <x-confirm-action id="appealEndBlock" testid="appealEndBlock" label="End block" title="End this block?" confirm="End block" method="put"
                                              :action="route('admin.noShows.end', ['registrationBlockId' => $appeal->block->id])"
                                              :target="\App\Http\Controllers\Admin\NoShows\ShowAppeal::WHOLE"
                                              :etag="\App\Support\Admin\RecordTags::forForm(request(), NoShowForms::end($appeal->block->id), $blockTag)">
                                <x-slot:fields><input type="hidden" name="{{ NoShowForms::FROM_APPEAL }}" value="{{ $appeal->id }}"><input type="hidden" name="{{ NoShowForms::GRANTS_APPEAL }}" value="1"></x-slot:fields>
                                <p>{{ $appeal->person->name }} can register for classes again.</p>
                                <div class="mb-0">
                                    <label class="form-label required" for="appealEndBlock-reason">Reason</label>
                                    <textarea class="form-control" id="appealEndBlock-reason" name="reason" rows="3" required></textarea>
                                </div>
                            </x-confirm-action>
                        </x-permitted-action>
                    @endif
                    <x-permitted-action operation="declineNoShowAppeal" label="Decline" testid="appealDecline" :words="ShowAppeal::NO_PERMISSION">
                        <x-confirm-action id="appealDecline" testid="appealDecline" label="Decline" title="Decline this appeal?" confirm="Decline"
                                          :action="route('admin.noShows.appeal.decline', ['noShowAppealId' => $appeal->id])"
                                          :target="\App\Http\Controllers\Admin\NoShows\ShowAppeal::WHOLE"
                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), NoShowForms::DECLINE_APPEAL, $appeal->etag)">
                            <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $declineKey }}"></x-slot:fields>
                            <div class="mb-0">
                                <label class="form-label required" for="appealDecline-reason">Reason</label>
                                <textarea class="form-control" id="appealDecline-reason" name="reason" rows="3" required></textarea>
                            </div>
                        </x-confirm-action>
                    </x-permitted-action>
                </div>
            @endif
        </x-slot:actions>
    </x-page-header>
    @include('admin.noShows.refused', ['forms' => NoShowForms::DECLINE_APPEAL.'|endBlock-'])
    </div>
    @include('admin.shared.done')

    <div id="appealFacts" data-mh-part>
    <x-facts class="mb-3" testid="appealFacts">
        <div class="mh-fact">
            <dt class="mh-fact__label">Person</dt>
            <dd class="mh-fact__value"><a href="{{ route('admin.people.show', ['personId' => $appeal->person->id]) }}" data-testid="appealPerson">{{ $appeal->person->name }}</a></dd>
        </div>
        <div class="mh-fact">
            <dt class="mh-fact__label">Class</dt>
            <dd class="mh-fact__value"><a href="{{ route('admin.events.show', ['eventId' => $registration->eventId]) }}" data-testid="appealClass">{{ $registration->eventTitle }}</a></dd>
        </div>
        <x-facts.fact label="Day" :value="NoShowWords::calendarDay($registration->endsOn)" />
        <x-facts.fact label="Reason" :value="$appeal->reason" />
        @if ($noShowRead?->noShow !== null)
            <div class="mh-fact">
                <dt class="mh-fact__label">Counts</dt>
                <dd class="mh-fact__value" data-testid="appealNoShowCounts">
                    {{ NoShowWords::counts($noShowRead->noShow) }}
                    @if ($noShowRead->noShowExcuse !== null)
                        <div class="text-secondary small" data-testid="appealNoShowExcused">{{ $noShowRead->noShowExcuse->excusedBy !== null ? 'Excused by '.$noShowRead->noShowExcuse->excusedBy->name : 'Excused' }}. {{ $noShowRead->noShowExcuse->reason }}</div>
                    @elseif ($noShowRead->noShow->excusedAt !== null)
                        <div class="text-secondary small" data-testid="appealNoShowExcused">Excused on {{ NoShowWords::day($noShowRead->noShow->excusedAt, $zone) }}</div>
                    @endif
                </dd>
            </div>
        @endif
        <div class="mh-fact">
            <dt class="mh-fact__label">Status</dt>
            <dd class="mh-fact__value" data-testid="appealStatus">
                {{ NoShowWords::appealStatus($appeal->status) }}
                @if ($appeal->status === NoShowAppealStatus::Declined && ($appeal->declinedBy !== null || $appeal->declineReason !== null))
                    <div class="text-secondary small" data-testid="appealDeclined">@if ($appeal->declinedBy !== null)By {{ $appeal->declinedBy->name }}@if ($appeal->declinedAt !== null) on {{ NoShowWords::day($appeal->declinedAt, $zone) }}@endif. @endif{{ $appeal->declineReason }}</div>
                @endif
            </dd>
        </div>
    </x-facts>
    </div>

    <x-card title="History" id="appealHistoryTitle" testid="appealHistory">
        @include('admin.noShows.tables', ['tableId' => 'appeal', 'endOnRows' => false, 'current' => null])
    </x-card>
</x-layouts.admin>
