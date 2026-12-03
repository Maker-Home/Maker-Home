{{--
    The Messages card of the Messages section of a person's page (ADM-2, MSG-8). Its head holds Message, which opens
    the form that writes to the person (App\Http\Controllers\Admin\People\ShowSendAdminMessage) in a modal and
    redraws the card, drawn disabled for a caller who may not send it (sendAdminMessage). Under the heading From
    admins stand the messages admins wrote to the person, newest first: who wrote it, a link to the person or the
    key's name, the text as plain text and when, ten at a time with a pager of its own. $adminMessages is null where
    the caller may not be given them, which says so in their place, an IncludeStatus where they wait or could not be
    read, a ShownRefusal where a later page was refused, and otherwise the page. Under them, each message sent to the person, newest first,
    with its notification, or the broadcast it was, as a link to the broadcast's page (MSG-4), its channel, when it was sent and its status, and a mark on one an admin sent as
    a test. $messages is null where the caller may not be given them, which says so in their place, an IncludeStatus
    where they wait or could not be read, a ShownRefusal where a later page was refused, and otherwise the
    page, ten at a time, with the pager in the foot, which keeps the page's other lists and redraws every
    paged card (ShowPerson::KEPT, ShowPerson::PAGED). $cursor is the messages' cursor the address carries.
    The notice of an admin's message is one of these rows, named Message from an admin. The card is drawn whenever
    the Messages section opens, so Message is drawn disabled and never left out, and each list the caller may not
    be given says so in its place.
--}}
@use('App\Http\Controllers\Admin\People\PersonMessagesReader')
@use('App\Support\Admin\IncludeStatus')
@use('App\Support\Admin\Words')
@use('App\Support\Api\ShownRefusal')
@php
    $noticeWords = static fn (string $key): string => match ($key) {
        'person.messageFromAdmin' => 'Message from an admin',
        default => Words::of(str_replace(['.', '_'], ' ', $key)),
    };
    $kept = \App\Support\Admin\Lists\OpenedFrom::keptOrSent(request());
    $channelWords = static fn (\BackedEnum|string $channel): string => match ($channel instanceof \BackedEnum ? (string) $channel->value : $channel) {
        'email' => 'Email',
        'chatDirectMessage' => 'Chat message',
        'chatChannel' => 'Chat channel',
        'text' => 'Text message',
        default => Words::of($channel),
    };
    $stateWords = static fn (\BackedEnum|string $state): string => match ($state instanceof \BackedEnum ? (string) $state->value : $state) {
        'waiting' => 'Waiting',
        'complained' => 'Marked as spam',
        'failed' => 'Failed',
        default => Words::of($state),
    };
@endphp
<section id="messagesList" data-mh-part class="card" aria-labelledby="personMessagesTitle" data-testid="messages">
    <div class="card-header">
        <h2 class="card-title" id="personMessagesTitle">Messages</h2>
        <div class="card-actions"><x-button small :href="route('admin.people.adminMessages.create', ['personId' => $person->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\People\PersonMessagesReader::MESSAGES" operation="sendAdminMessage" testid="messagePerson">Message</x-button></div>
    </div>
    <div class="card-body pb-0"><h3 class="h4 mb-0" id="adminMessagesTitle">From admins</h3></div>
    @if ($adminMessages === null)
        <div class="card-body"><p class="mb-0" data-testid="adminMessagesClosed">You do not have permission to see the messages from admins.</p></div>
    @else
        @if ($adminMessages instanceof IncludeStatus)
            <div class="card-body"><p class="mb-0" data-testid="adminMessagesNotShown">{{ $adminMessages->sentence() }}</p></div>
        @elseif ($adminMessages instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$adminMessages" /></div>
        @elseif ($adminMessages->items === [])
            <x-empty testid="noAdminMessages">No messages from admins.</x-empty>
        @else
            <x-table label="Messages from admins" :headings="['From', 'Message', 'Sent']">
                @foreach ($adminMessages->items as $adminMessage)
                    <tr data-testid="adminMessage">
                        <td>
                            @if ($adminMessage->writtenBy !== null)
                                <x-person-link :id="$adminMessage->writtenBy->id" :name="$adminMessage->writtenBy->name" data-testid="adminMessageWriter" />
                            @elseif ($adminMessage->writtenByIntegrationKey !== null)
                                {{ $adminMessage->writtenByIntegrationKey->name }}
                            @else
                                —
                            @endif
                        </td>
                        <td class="text-break mh-message-text" data-testid="adminMessageText">{{ $adminMessage->text }}</td>
                        <td><x-moment :at="$adminMessage->createdAt" /></td>
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager :list="$adminMessages" :target="\App\Http\Controllers\Admin\People\ShowPerson::PAGED" footer :cursor="$adminMessages->nextCursor" :name="PersonMessagesReader::ADMIN_CURSOR"
                           :filters="\App\Http\Controllers\Admin\People\ShowPerson::KEPT" label="Pages of the messages from admins" />
        @endif
    @endif
    <div class="card-body pb-0"><h3 class="h4 mb-0" id="sentMessagesTitle">All messages</h3></div>
    @if ($messages === null)
        <div class="card-body"><p class="mb-0" data-testid="messagesClosed">You do not have permission to see the messages sent to this person.</p></div>
    @elseif ($messages instanceof IncludeStatus)
        <div class="card-body"><p class="mb-0" data-testid="messagesNotShown">{{ $messages->sentence() }}</p></div>
    @elseif ($messages instanceof ShownRefusal)
        <div class="card-body"><x-refusal :refusal="$messages" /></div>
    @elseif ($messages->items === [])
        <x-empty testid="noMessages">No messages.</x-empty>
    @else
        <x-table label="Messages" :headings="['Notification', 'Channel', 'Sent', 'Status']">
            @foreach ($messages->items as $message)
                <tr data-testid="message">
                    <td>
                        @if ($message->broadcast !== null)
                            Broadcast: <a href="{{ route('admin.broadcasts.show', ['broadcastId' => $message->broadcast->id]) }}" data-testid="messageBroadcast">{{ $message->broadcast->name }}</a>
                        @else
                            {{ $message->notificationKey !== null ? $noticeWords($message->notificationKey) : '—' }}
                        @endif
                        @if ($message->test)
                            <span class="badge bg-info-lt" data-testid="testMessage">Test</span>
                        @endif
                    </td>
                    <td>{{ $channelWords($message->channel) }}</td>
                    <td><x-moment :at="$message->sentAt" /></td>
                    <td>{{ $stateWords($message->state) }}</td>
                </tr>
            @endforeach
        </x-table>
    @endif
    @if ($messages !== null && ! $messages instanceof ShownRefusal && ! $messages instanceof IncludeStatus)
        <x-admin.pager :list="$messages" :target="\App\Http\Controllers\Admin\People\ShowPerson::PAGED" footer :cursor="$messages->nextCursor" :name="PersonMessagesReader::CURSOR"
                       :filters="\App\Http\Controllers\Admin\People\ShowPerson::KEPT" label="Pages of the messages" />
    @endif
</section>
