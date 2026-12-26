{{--
    The Channels card of the Messages section of a person's page (SLK-2): each way the person can be reached, drawn where
    the API answered the contact points (of the profile class): the channel, or the chat service for a chat
    account, the address, Working or Not working with the reason, and how a chat account was linked. Link
    chat account opens its form in a modal, and each chat account's row has Unlink, behind an "are you
    sure"; each is drawn disabled for a caller who may not make its call (setPersonChatAccount, removeChatAccount). The card is the
    part personChannels, drawn empty and hidden where there is no card, which the link's save and Unlink
    redraw in place (PersonMessagesReader::CHANNELS), a refusal in the card.
--}}
@use('App\ApiClient\LinkedBy')
@use('App\Support\Admin\Words')
@php
    $channelWords = static fn (\BackedEnum|string $channel): string => match ($channel instanceof \BackedEnum ? (string) $channel->value : $channel) {
        'email' => 'Email',
        'chatDirectMessage' => 'Chat',
        'chatChannel' => 'Chat channel',
        'text' => 'Text message',
        default => Words::of($channel),
    };
    $reasonWords = static fn (\BackedEnum|string $reason): string => match ($reason instanceof \BackedEnum ? (string) $reason->value : $reason) {
        'complained' => 'marked as spam',
        default => strtolower(Words::of($reason)),
    };
@endphp
@if ($person->contactPoints !== null)
    <section id="personChannels" data-mh-part class="card" aria-labelledby="channelsTitle" data-testid="channels">
        <div class="card-header">
            <h2 class="card-title" id="channelsTitle">Channels</h2>
            <div class="card-actions"><x-button small :href="route('admin.people.chatAccounts.create', ['personId' => $person->id, ...($fromList ?? [])])" modal :target="\App\Http\Controllers\Admin\People\PersonMessagesReader::CHANNELS" testid="linkChatAccount" operation="setPersonChatAccount">Link chat account</x-button></div>
        </div>
        @if ($faults->refusalFor('chatAccount') !== null)
            <div class="card-body">@include('admin.shared.formRefusal', ['form' => 'chatAccount'])</div>
        @endif
        @if ($person->contactPoints === [])
            <x-empty testid="noChannels">No channels.</x-empty>
        @else
            <ul class="list-group list-group-flush">
                @foreach ($person->contactPoints as $point)
                    <li class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="{{ $point->plugin !== null ? 'chatAccount' : 'channel' }}">
                        <span>{{ $point->plugin !== null ? $point->plugin->name : $channelWords($point->channel) }}: {{ $point->address }}</span>
                        @if ($point->working)
                            <x-status tone="success">Working</x-status>
                        @else
                            <x-status tone="danger">Not working{{ $point->suppressionReason !== null ? ': '.$reasonWords($point->suppressionReason) : '' }}</x-status>
                        @endif
                        @if ($point->linkedBy instanceof LinkedBy)
                            <span class="text-secondary small" data-testid="linkedBy">{{ match ($point->linkedBy) { LinkedBy::Hand => 'Linked by an admin', LinkedBy::Match => 'Matched by email', LinkedBy::Import => 'Imported' } }}</span>
                        @endif
                        @if ($point->plugin !== null)
                            <x-permitted-action operation="removeChatAccount" label="Unlink" testid="untieChat" small>
                                <x-confirm-action :id="'untieChat-'.$point->plugin->id" testid="untieChat" label="Unlink" confirm="Unlink" small level="3"
                                                  :title="'Unlink '.$point->address.'?'"
                                                  :action="route('admin.people.chatAccounts.untie', ['personId' => $person->id, 'pluginId' => $point->plugin->id, ...($fromList ?? [])])"
                                                  :target="\App\Http\Controllers\Admin\People\PersonMessagesReader::CHANNELS">
                                    <x-slot:fields>@foreach (($fromList ?? []) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                                    <p class="mb-0">{{ $person->displayName }} gets no messages on this chat account.</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@else
    <div id="personChannels" data-mh-part hidden></div>
@endif
