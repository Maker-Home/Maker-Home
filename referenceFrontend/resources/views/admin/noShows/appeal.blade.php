{{--
    One appeal of a no-show (App\Http\Controllers\Admin\NoShows\ShowAppeal, EVT-22, ADM-1), a record's page
    with no field of its own, under its head (<x-record-head>, the part #appealHead), which stays in view: Back
    alone ($steps, Steps::backAlone(), saying where it leads), the title "Appeal: " and the person's name, and in
    the head's line the appeal's status, in its tone. It has no Save. An appeal that waits has Excuse as its one
    main act, where Save would stand: the no-show's own box that asks the reason, which grants the appeal. More
    holds End block, a box that asks the reason, while the block the no-show called for holds, and Decline, a box
    that asks the reason, sending $declineKey. Each is drawn disabled with the kit's words where the person may not
    make its call (excuseNoShow, endRegistrationBlock, declineNoShowAppeal). Decline carries the appeal's version
    tag, Excuse the registration's as $noShowRead gives it, and End block the block's ($blockTag), as the page
    read them.

    Under the head, the part #appealActs: the refusal of Excuse, End block or Decline, in the server's words, as
    the page's notice. A row's Excuse of the no-show appealed shares Excuse's form, so its refusal is drawn
    there too; every other row's refusal is drawn at the history's top. Then the two sections the
    head links to. Appeal (#appealFacts, a part): the person, with a link to their page, the class, with a link
    to the admin's page of it, the day it ended, the person's reason, and the appeal's status, with who declined
    it and why for one declined; and, where the page read the registration of the no-show ($noShowRead,
    readEventRegistration), whether the no-show counts, with its step, and the excuse that stands on it.
    History: the person's no-shows ($noShows) and blocks ($blocks), each or its refusal, which costs that table
    alone (admin.noShows.tables); the no-shows' pager keeps the place the page was opened from.

    Each act acts in place (public/assets/parts.js), comes back to the page as it was opened, and redraws the
    head, the notice under it, the facts and the history (ShowAppeal::WHOLE).
--}}
@use('App\ApiClient\NoShowAppealStatus')
@use('App\ApiClient\RegistrationBlockStatus')
@use('App\Http\Controllers\Admin\NoShows\NoShowForms')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\Lists\ListAddress')
@use('App\Support\Admin\NoShowWords')
@use('App\Support\Admin\RecordTags')
@php
    $from = [NoShowForms::FROM_APPEAL => $appeal->id];
    $registration = $appeal->registration;
    $waits = $appeal->status === NoShowAppealStatus::Pending;
    $blockHolds = $appeal->block !== null && $appeal->block->status === RegistrationBlockStatus::Active;
    $title = 'Appeal: '.$appeal->person->name;
    $tone = NoShowWords::appealTone($appeal->status);
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="appealHead" :tone="$tone" :sections="['appealSection' => 'Appeal', 'appealHistorySection' => 'History']">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="appealStatusMark">{{ NoShowWords::appealStatus($appeal->status) }}</x-status>
        </x-slot:line>
        @if ($waits)
            <x-slot:actions>
                @if ($blockHolds)
                    <x-permitted-action item operation="endRegistrationBlock" label="End block" testid="appealEndBlock">
                        <x-confirm-action item id="appealEndBlock" testid="appealEndBlock" label="End block" title="End this block?" confirm="End block" method="put"
                                          :action="route('admin.noShows.end', ['registrationBlockId' => $appeal->block->id])"
                                          :target="\App\Http\Controllers\Admin\NoShows\ShowAppeal::WHOLE"
                                          :etag="RecordTags::forForm(request(), NoShowForms::end($appeal->block->id), $blockTag)">
                            <x-slot:fields><input type="hidden" name="{{ NoShowForms::FROM_APPEAL }}" value="{{ $appeal->id }}"><input type="hidden" name="{{ NoShowForms::GRANTS_APPEAL }}" value="1"></x-slot:fields>
                            <p>{{ $appeal->person->name }} can register for classes again.</p>
                            <x-field field="reason" id="appealEndBlock-reason" label="Reason" type="textarea" required />
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
                <x-permitted-action item operation="declineNoShowAppeal" label="Decline" testid="appealDecline">
                    <x-confirm-action item id="appealDecline" testid="appealDecline" label="Decline" title="Decline this appeal?" confirm="Decline"
                                      :action="route('admin.noShows.appeal.decline', ['noShowAppealId' => $appeal->id])"
                                      :target="\App\Http\Controllers\Admin\NoShows\ShowAppeal::WHOLE"
                                      :etag="RecordTags::forForm(request(), NoShowForms::DECLINE_APPEAL, $appeal->etag)">
                        <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $declineKey }}"></x-slot:fields>
                        <x-field field="reason" id="appealDecline-reason" label="Reason" type="textarea" required />
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
            <x-slot:act>
                <x-permitted-action operation="excuseNoShow" label="Excuse" testid="appealExcuse" small>
                    <x-confirm-action id="appealExcuse" testid="appealExcuse" label="Excuse" small tone="primary" title="Excuse this no-show?" confirm="Excuse" method="put"
                                      :action="route('admin.noShows.excuse', ['eventRegistrationId' => $registration->id])"
                                      :target="\App\Http\Controllers\Admin\NoShows\ShowAppeal::WHOLE"
                                      :etag="RecordTags::forForm(request(), NoShowForms::excuse($registration->id), $noShowRead?->etag)">
                        <x-slot:fields><input type="hidden" name="{{ NoShowForms::FROM_APPEAL }}" value="{{ $appeal->id }}"><input type="hidden" name="{{ NoShowForms::GRANTS_APPEAL }}" value="1"></x-slot:fields>
                        <x-field field="reason" id="appealExcuse-reason" label="Reason" type="textarea" required />
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:act>
        @endif
    </x-record-head>

    <div class="mh-record">
        <div id="appealActs" data-mh-part>
            @include('admin.noShows.refused', ['forms' => NoShowForms::DECLINE_APPEAL.'|endBlock-|'.preg_quote(NoShowForms::excuse($registration->id), '/').'$', 'asNotice' => true])
        </div>

        <x-record-section id="appealSection" title="Appeal" testid="sectionAppeal">
            <div id="appealFacts" data-mh-part>
                <x-facts class="mb-3" testid="appealFacts">
                    <div class="mh-fact">
                        <dt class="mh-fact__label">Person</dt>
                        <dd class="mh-fact__value"><x-person-link :id="$appeal->person->id" :name="$appeal->person->name" data-testid="appealPerson" /></dd>
                    </div>
                    <div class="mh-fact">
                        <dt class="mh-fact__label">Class</dt>
                        <dd class="mh-fact__value"><a href="{{ route('admin.events.show', ['eventId' => $registration->event->id]) }}" data-testid="appealClass">{{ $registration->event->name }}</a></dd>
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
        </x-record-section>

        <x-record-section id="appealHistorySection" title="History" testid="sectionHistory">
            <x-card title="History" id="appealHistoryTitle" testid="appealHistory" :level="3">
                @include('admin.noShows.tables', ['tableId' => 'appeal', 'endOnRows' => false, 'current' => null, 'pagerFilters' => [ListAddress::FIELD], 'headExcuse' => $registration->id])
            </x-card>
        </x-record-section>
    </div>
</x-layouts.admin>
