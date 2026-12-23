{{--
    One directory sync, a page that is its form under its head, with Stop syncing in More (SLK-4, ADM-1). $steps is the way back and the stepping, $saveWhyOff why Save is drawn disabled, $etag its version
    tag, $drawn the part of the directory as drawn, so a form sent unchanged sends nothing, $drawnRecords the
    record chosen in each record's field, and $kept the page it was opened from, which every address of the page
    keeps and the form carries as a hidden field, so it survives the dialog that confirms it is the person. The
    form is sent as a page, so that dialog is drawn over this page; Stop syncing is sent as a page of its own,
    since it goes on to the Directory sync page, and says what stays. The chat service, the channel, whether it
    removes people, when it last synced, its status and when it was added are text.
--}}
@use('App\ApiClient\PeopleSetRecordType')
@use('App\Http\Controllers\Admin\DirectorySyncs\ChangeDirectorySync')
@use('App\Http\Controllers\Admin\DirectorySyncs\RemoveDirectorySync')
@use('App\Http\Controllers\Admin\DirectorySyncs\ShowDirectorySync')
@use('App\Http\Controllers\Admin\MailingLists\MailingListInput')
@use('App\Support\Admin\DirectorySyncWords')
@use('App\Support\Admin\Lists\ListUrl')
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
            @if (isset($kept[ListUrl::FIELD]))
                <input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">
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
                <p class="form-hint mt-2 mb-0" data-testid="directorySyncWithin">{{ $set === \App\ApiClient\PeopleSetKey::CompletedProgram->value ? DirectorySyncWords::WITHIN_PROGRAM : DirectorySyncWords::WITHIN }}</p>
            </x-record-section>
        </form>
    </div>
</x-layouts.admin>
