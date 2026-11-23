{{--
    The Channels page (App\Http\Controllers\Admin\DirectorySyncs\ListDirectorySyncs, SLK-4): $channels is a page of the
    API's list of directory syncs, or the refusal of its read, drawn in the list's place. Each row names
    the channel, with Private where it is, the people it follows in the words $sets gives (listPeopleSets,
    by key; empty where it was refused), whether it removes people, when it last synced and its status
    (DirectorySyncWords), and Delete, a confirm that redraws the list in place. Add a channel opens the form in a
    modal. Add and Delete are drawn disabled where the person may not manage channels ($mayManage). The
    list is the part ListDirectorySyncs::PART: the pager, a save and a delete redraw it, a delete's refusal drawn
    at its top. On a phone the table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\DirectorySyncs\RemoveDirectorySync')
@use('App\Support\Admin\DirectorySyncWords')
@use('App\Support\Api\ShownRefusal')
<x-layouts.admin :title="DirectorySyncWords::TITLE">
    <x-page-header :title="DirectorySyncWords::TITLE">
        {{ DirectorySyncWords::LINE }}
        <x-slot:actions>
            <x-permitted-action :when="$mayManage" :label="DirectorySyncWords::ADD" testid="addChannel">
                <a class="btn btn-primary" href="{{ route('admin.directorySyncs.new') }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\DirectorySyncs\ListDirectorySyncs::PART }}" data-testid="addChannel">{{ DirectorySyncWords::ADD }}</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Directory syncs" id="channelsTitle" part="channelsList" flush testid="channels">
        @if ($faults->refusalFor(RemoveDirectorySync::FORM) !== null)
            <div class="card-body pb-0" data-testid="deleteRefused"><x-refusal :refusal="$faults->refusalFor(RemoveDirectorySync::FORM)" /></div>
        @endif
        @if ($channels instanceof ShownRefusal)
            <div class="card-body" data-testid="channelsRefused"><x-refusal :refusal="$channels" /></div>
        @elseif ($channels->items === [])
            <x-empty testid="noChannels">{{ DirectorySyncWords::EMPTY }}</x-empty>
        @else
            <x-table label="Directory syncs" :headings="['Channel', 'People', 'Removes people', 'Last synced', 'Status', 'Actions']" :actions="true">
                @foreach ($channels->items as $channel)
                    <tr data-testid="channelRow">
                        <td>{{ $channel->channelName }}@if ($channel->channelPrivate) <span class="badge bg-secondary-lt ms-1" data-testid="channelPrivate">Private</span>@endif</td>
                        <td data-testid="channelPeople">{{ DirectorySyncWords::people($channel, $sets) }}</td>
                        <td data-testid="channelRemoves">{{ DirectorySyncWords::removesPeople($channel) }}</td>
                        <td data-testid="channelSynced">@if ($channel->syncedAt !== null)<x-moment :at="$channel->syncedAt" />@else Not yet @endif</td>
                        <td data-testid="channelStatus">{{ DirectorySyncWords::status($channel) }}</td>
                        <td>
                            <x-permitted-action :when="$mayManage" label="Delete" testid="deleteChannel" small>
                                <x-confirm-action :id="'deleteChannel-'.$channel->id" testid="deleteChannel" label="Delete" :title="DirectorySyncWords::DELETE_TITLE" confirm="Delete"
                                                  :action="route('admin.directorySyncs.remove', ['directorySyncId' => $channel->id])" method="delete" small target="channelsList"
                                                  :etag="old(RemoveDirectorySync::DIRECTORY_SYNC) === $channel->id ? \App\Support\Admin\RecordTags::forForm(request(), RemoveDirectorySync::FORM, $channel->etag) : $channel->etag">
                                    <x-slot:fields><input type="hidden" name="{{ RemoveDirectorySync::DIRECTORY_SYNC }}" value="{{ $channel->id }}"></x-slot:fields>
                                    <p>{{ DirectorySyncWords::DELETE_SAYS }}</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @unless ($channels instanceof ShownRefusal)
            <x-admin.pager :target="\App\Http\Controllers\Admin\DirectorySyncs\ListDirectorySyncs::PART" :cursor="$channels->nextCursor" :filters="[]" label="Pages of the directory syncs" :footer="true" />
        @endunless
    </x-card>
</x-layouts.admin>
