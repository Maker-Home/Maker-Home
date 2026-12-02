{{--
    The Directory sync page (App\Http\Controllers\Admin\DirectorySyncs\ListDirectorySyncs, SLK-4): $syncs is a
    page of the API's list of directory syncs, or the refusal of its read, drawn in the list's place. Each
    row names the part of the directory it follows (DirectorySyncWords, by the set's key, with $sets, what
    listPeopleSets gave, for a key the frontend does not know; empty where it was refused), its channel as
    "{chat service}: {channel}", the channel's name a link to the directory sync's page carrying the list's
    address ($from), so the page steps through the list, with Private where it is, whether it removes people, when it last synced and
    its status, and Stop syncing, a confirm that redraws the list in place. Add a directory sync leads to
    its page; it is drawn disabled, saying why, where $services (the chat services that sync
    channels) is empty. Add and Stop syncing are drawn disabled where the person may not make their call
    (createDirectorySync, $mayAdd; removeDirectorySync). The list is the part ListDirectorySyncs::PART: the pager and a stop redraw
    it, a stop's refusal drawn at its top. On a phone the table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\DirectorySyncs\RemoveDirectorySync')
@use('App\Support\Admin\DirectorySyncWords')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Kit\NoPermission')
<x-layouts.admin :title="DirectorySyncWords::TITLE">
    <x-page-header :title="DirectorySyncWords::TITLE">
        {{ DirectorySyncWords::LINE }}
        <x-slot:actions>
            <x-permitted-action operation="createDirectorySync" :when="$services !== []" :label="DirectorySyncWords::ADD" testid="addDirectorySync" :words="$mayAdd ? DirectorySyncWords::NO_SERVICE : NoPermission::WORDS">
                <x-button variant="primary" :href="route('admin.directorySyncs.new')" testid="addDirectorySync">{{ DirectorySyncWords::ADD }}</x-button>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    <x-card :title="DirectorySyncWords::LIST_TITLE" id="directorySyncsTitle" part="directorySyncsList" flush testid="directorySyncs">
        @if ($faults->refusalFor(RemoveDirectorySync::FORM) !== null)
            <div class="card-body pb-0" data-testid="deleteRefused"><x-refusal :refusal="$faults->refusalFor(RemoveDirectorySync::FORM)" /></div>
        @endif
        @if ($syncs instanceof ShownRefusal)
            <div class="card-body" data-testid="directorySyncsRefused"><x-refusal :refusal="$syncs" /></div>
        @elseif ($syncs->items === [])
            <x-empty testid="noDirectorySyncs">{{ DirectorySyncWords::EMPTY }}</x-empty>
        @else
            <x-table :label="DirectorySyncWords::LIST_TITLE" :headings="['Directory', 'Channel', 'Removes people', 'Last synced', 'Status', 'Actions']" :actions="true">
                @foreach ($syncs->items as $sync)
                    <tr data-testid="directorySyncRow">
                        <td data-testid="directorySyncPart">{{ DirectorySyncWords::directory($sync, $sets) }}</td>
                        <td>{{ $sync->plugin->name }}: <a href="{{ route('admin.directorySyncs.show', ['directorySyncId' => $sync->id, ...$from]) }}" data-testid="directorySyncLink">{{ $sync->channelName }}</a>@if ($sync->channelPrivate) <span class="badge bg-secondary-lt ms-1" data-testid="channelPrivate">Private</span>@endif</td>
                        <td data-testid="directorySyncRemoves">{{ DirectorySyncWords::removesPeople($sync) }}</td>
                        <td data-testid="directorySyncSynced">@if ($sync->syncedAt !== null)<x-moment :at="$sync->syncedAt" />@else {{ DirectorySyncWords::NOT_YET }} @endif</td>
                        <td data-testid="directorySyncStatus">{{ DirectorySyncWords::status($sync) }}</td>
                        <td>
                            <x-permitted-action operation="removeDirectorySync" :label="DirectorySyncWords::STOP" testid="stopDirectorySync" small>
                                <x-confirm-action :id="'stopDirectorySync-'.$sync->id" testid="stopDirectorySync" :label="DirectorySyncWords::STOP" :title="DirectorySyncWords::stopTitle($sync)" :confirm="DirectorySyncWords::STOP"
                                                  :action="route('admin.directorySyncs.remove', ['directorySyncId' => $sync->id])" method="delete" small :target="\App\Http\Controllers\Admin\DirectorySyncs\ListDirectorySyncs::PART"
                                                  :etag="old(RemoveDirectorySync::DIRECTORY_SYNC) === $sync->id ? \App\Support\Admin\RecordTags::forForm(request(), RemoveDirectorySync::FORM, $sync->etag) : $sync->etag">
                                    <x-slot:fields><input type="hidden" name="{{ RemoveDirectorySync::DIRECTORY_SYNC }}" value="{{ $sync->id }}"><input type="hidden" name="{{ RemoveDirectorySync::CHANNEL_NAME }}" value="{{ $sync->channelName }}"></x-slot:fields>
                                    <p>{{ DirectorySyncWords::stopSays($sync) }}</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @unless ($syncs instanceof ShownRefusal)
            <x-admin.pager :target="\App\Http\Controllers\Admin\DirectorySyncs\ListDirectorySyncs::PART" :list="$syncs" :cursor="$syncs->nextCursor" :filters="[]" label="Pages of the directory syncs" :footer="true" />
        @endunless
    </x-card>
</x-layouts.admin>
