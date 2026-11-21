{{--
    The Channels page (App\Http\Controllers\Admin\Channels\ListChannels, SLK-4): $channels is a page of the
    API's list of automatic channels, or the refusal of its read, drawn in the list's place. Each row names
    the channel, with Private where it is, the people it follows in the words $sets gives (listPeopleSets,
    by key; empty where it was refused), whether it removes people, when it last synced and its status
    (ChannelWords), and Delete, a confirm that redraws the list in place. Add a channel opens the form in a
    modal. Add and Delete are drawn disabled where the person may not manage channels ($mayManage). The
    list is the part ListChannels::PART: the pager, a save and a delete redraw it, a delete's refusal drawn
    at its top. On a phone the table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\Channels\DeleteChannel')
@use('App\Support\Admin\ChannelWords')
@use('App\Support\Api\ShownRefusal')
<x-layouts.admin :title="ChannelWords::TITLE">
    <x-page-header :title="ChannelWords::TITLE">
        {{ ChannelWords::LINE }}
        <x-slot:actions>
            <x-permitted-action :when="$mayManage" :label="ChannelWords::ADD" testid="addChannel">
                <a class="btn btn-primary" href="{{ route('admin.channels.new') }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Channels\ListChannels::PART }}" data-testid="addChannel">{{ ChannelWords::ADD }}</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Automatic channels" id="channelsTitle" part="channelsList" flush testid="channels">
        @if ($faults->refusalFor(DeleteChannel::FORM) !== null)
            <div class="card-body pb-0" data-testid="deleteRefused"><x-refusal :refusal="$faults->refusalFor(DeleteChannel::FORM)" /></div>
        @endif
        @if ($channels instanceof ShownRefusal)
            <div class="card-body" data-testid="channelsRefused"><x-refusal :refusal="$channels" /></div>
        @elseif ($channels->items === [])
            <x-empty testid="noChannels">{{ ChannelWords::EMPTY }}</x-empty>
        @else
            <x-table label="Automatic channels" :headings="['Channel', 'People', 'Removes people', 'Last synced', 'Status', 'Actions']" :actions="true">
                @foreach ($channels->items as $channel)
                    <tr data-testid="channelRow">
                        <td>{{ $channel->name }}@if ($channel->private) <span class="badge bg-secondary-lt ms-1" data-testid="channelPrivate">Private</span>@endif</td>
                        <td data-testid="channelPeople">{{ ChannelWords::people($channel, $sets) }}</td>
                        <td data-testid="channelRemoves">{{ ChannelWords::removesPeople($channel) }}</td>
                        <td data-testid="channelSynced">@if ($channel->syncedAt !== null)<x-moment :at="$channel->syncedAt" />@else Not yet @endif</td>
                        <td data-testid="channelStatus">{{ ChannelWords::status($channel) }}</td>
                        <td>
                            <x-permitted-action :when="$mayManage" label="Delete" testid="deleteChannel" small>
                                <x-confirm-action :id="'deleteChannel-'.$channel->id" testid="deleteChannel" label="Delete" :title="ChannelWords::DELETE_TITLE" confirm="Delete"
                                                  :action="route('admin.channels.delete', ['automaticChannelId' => $channel->id])" method="delete" small target="channelsList"
                                                  :etag="old(DeleteChannel::CHANNEL) === $channel->id ? \App\Support\Admin\RecordTags::forForm(request(), DeleteChannel::FORM, $channel->etag) : $channel->etag">
                                    <x-slot:fields><input type="hidden" name="{{ DeleteChannel::CHANNEL }}" value="{{ $channel->id }}"></x-slot:fields>
                                    <p>{{ ChannelWords::DELETE_SAYS }}</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @unless ($channels instanceof ShownRefusal)
            <x-admin.pager :target="\App\Http\Controllers\Admin\Channels\ListChannels::PART" :cursor="$channels->nextCursor" :filters="[]" label="Pages of the automatic channels" :footer="true" />
        @endunless
    </x-card>
</x-layouts.admin>
