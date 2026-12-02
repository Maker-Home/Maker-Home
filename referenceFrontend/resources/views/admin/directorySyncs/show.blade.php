{{--
    One directory sync, a page that is its form (App\Http\Controllers\Admin\DirectorySyncs\ShowDirectorySync, SLK-4,
    ADM-1, D317). Under its head (<x-record-head>, the part #directorySyncHead), which stays in view: the way back
    and stepping ($steps), its channel's name; Save, which sends the form, with Discard and "Unsaved changes",
    drawn disabled with $saveWhyOff where the person may not change directory syncs (changeDirectorySync); and
    More, which holds Stop syncing, an "are you sure" box that says what stays, carries the directory sync's
    version tag as it was read, and is sent as a page of its own (page), since it goes on to the Directory sync
    page; it is drawn disabled with the kit's sentence for a person who may not make its call. Every address of
    the page that comes back to it keeps where it was opened from ($kept).

    The form (#directorySyncChangeForm, PATCH to the page's own address) is sent as a page (data-mh-page), so the
    dialog that confirms it is the person is drawn over this page, with $etag, its refusal, the place it was
    opened from as a hidden field, so it survives the dialog, and in a hidden field the part of the directory as
    drawn ($drawn), so a form sent unchanged sends nothing. It is one section, so the head draws no links:
    Directory (admin.directorySyncs.fields), filled in with the directory sync's own part and record
    ($drawnRecords), or what was typed after a refusal; then as text its chat service, its channel with Private
    where it is, whether it removes people, when it last synced, its status and when it was added; then the add
    form's line on when people are added and removed.
--}}
@use('App\ApiClient\PeopleSetRecordType')
@use('App\Http\Controllers\Admin\DirectorySyncs\ChangeDirectorySync')
@use('App\Http\Controllers\Admin\DirectorySyncs\RemoveDirectorySync')
@use('App\Http\Controllers\Admin\DirectorySyncs\ShowDirectorySync')
@use('App\Http\Controllers\Admin\MailingLists\MailingListInput')
@use('App\Support\Admin\DirectorySyncWords')
@use('App\Support\Admin\Lists\ListAddress')
@use('App\Support\Admin\RecordTags')
@php
    $form = ChangeDirectorySync::FORM;
    $typed = $faults->form === $form;
    $set = $sync->peopleSet->set instanceof \App\ApiClient\PeopleSetKey ? $sync->peopleSet->set->value : $sync->peopleSet->set;
    $chosenSet = $typed ? (string) old(MailingListInput::SET, '') : $set;
    $chosenRecords = $typed ? collect(PeopleSetRecordType::cases())->mapWithKeys(static fn (PeopleSetRecordType $type): array => [MailingListInput::recordField($type) => (string) old(MailingListInput::recordField($type), '')])->all() : $drawnRecords;
@endphp
<x-layouts.admin :title="$sync->channelName">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$sync->channelName" :steps="$steps" part="directorySyncHead" :form="ShowDirectorySync::FORM_ID" :save-why-off="$saveWhyOff"
                   :discard="route('admin.directorySyncs.show', ['directorySyncId' => $sync->id, ...$kept])" :changed="$typed">
        <x-slot:actions>
            <x-permitted-action item operation="removeDirectorySync" :label="DirectorySyncWords::STOP" testid="stopDirectorySync">
                <x-confirm-action item id="stopDirectorySync" testid="stopDirectorySync" :label="DirectorySyncWords::STOP" :title="DirectorySyncWords::stopTitle($sync)" :confirm="DirectorySyncWords::STOP" method="delete" page
                                  :action="route('admin.directorySyncs.remove', ['directorySyncId' => $sync->id])"
                                  :etag="RecordTags::forForm(request(), null, $sync->etag)">
                    <x-slot:fields><input type="hidden" name="{{ RemoveDirectorySync::DIRECTORY_SYNC }}" value="{{ $sync->id }}"><input type="hidden" name="{{ RemoveDirectorySync::CHANNEL_NAME }}" value="{{ $sync->channelName }}"></x-slot:fields>
                    <p class="mb-0">{{ DirectorySyncWords::stopSays($sync) }}</p>
                </x-confirm-action>
            </x-permitted-action>
        </x-slot:actions>
    </x-record-head>
    <div class="mh-record">
        <form id="{{ ShowDirectorySync::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.directorySyncs.change', ['directorySyncId' => $sync->id, ...$kept]) }}" data-mh-page data-testid="directorySyncChangeForm">
            @csrf
            @method('PATCH')
            <x-record-tag :etag="$etag" />
            @if (isset($kept[ListAddress::FIELD]))
                <input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $kept[ListAddress::FIELD] }}">
            @endif
            <input type="hidden" name="{{ ChangeDirectorySync::DRAWN }}" value="{{ $drawn }}">
            @if ($faults->refusalFor($form) !== null)
                <div class="mh-record__refusal" data-testid="directorySyncChangeRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
            @endif
            <x-record-section id="directorySyncSection" title="Directory" card testid="sectionDirectory">
                <fieldset @disabled($saveWhyOff !== null) data-testid="directorySyncFields">
                    @if ($saveWhyOff !== null)
                        <div class="form-hint mb-3" data-testid="directorySyncNoPermission">{{ $saveWhyOff }}</div>
                    @endif
                    @include('admin.directorySyncs.fields', ['form' => $form, 'sets' => $sets, 'records' => $records, 'chosenSet' => $chosenSet, 'chosenRecords' => $chosenRecords])
                </fieldset>
                <dl class="row mb-0" data-testid="directorySyncFacts">
                    <dt class="col-5">Chat service</dt>
                    <dd class="col-7" data-testid="directorySyncService">{{ $sync->plugin->name }}</dd>
                    <dt class="col-5">Channel</dt>
                    <dd class="col-7" data-testid="directorySyncChannel">{{ $sync->channelName }}@if ($sync->channelPrivate) <x-status tone="neutral" class="ms-1" data-testid="channelPrivate">Private</x-status>@endif</dd>
                    <dt class="col-5">Removes people</dt>
                    <dd class="col-7" data-testid="directorySyncRemoves">{{ DirectorySyncWords::removesPeople($sync) }}</dd>
                    <dt class="col-5">Last synced</dt>
                    <dd class="col-7" data-testid="directorySyncSynced">@if ($sync->syncedAt !== null)<x-moment :at="$sync->syncedAt" />@else{{ DirectorySyncWords::NOT_YET }}@endif</dd>
                    <dt class="col-5">Status</dt>
                    <dd class="col-7" data-testid="directorySyncStatus">{{ DirectorySyncWords::status($sync) }}</dd>
                    <dt class="col-5">Added</dt>
                    <dd class="col-7"><x-moment :at="$sync->createdAt" /></dd>
                </dl>
                <p class="form-hint mt-2 mb-0" data-testid="directorySyncWithin">{{ $set === \App\ApiClient\PeopleSetKey::CompletedCourse->value ? DirectorySyncWords::WITHIN_COURSE : DirectorySyncWords::WITHIN }}</p>
            </x-record-section>
        </form>
    </div>
</x-layouts.admin>
