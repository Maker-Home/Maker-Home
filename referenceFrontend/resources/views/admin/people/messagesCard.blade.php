{{--
    The Messages card of a person's Messages tab (MSG-8): each message sent to the person, newest first,
    with its notification, or the broadcast it was, as a link to the broadcast's page (MSG-4), its channel, when it was sent and its status, and a mark on one an admin sent as
    a test. $messages is null where the caller may not be given them, which draws no card, an IncludeStatus
    where they wait or could not be read, a ShownRefusal where a later page was refused, and otherwise the
    page, ten at a time, with the pager in the foot.
--}}
@use('App\Http\Controllers\Admin\People\ShowPersonMessages')
@use('App\Support\Admin\IncludeStatus')
@use('App\Support\Admin\Words')
@use('App\Support\Api\ShownRefusal')
@php
    $noticeWords = static fn (string $key): string => Words::of(str_replace(['.', '_'], ' ', $key));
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
@if ($messages !== null)
    <section id="messagesList" data-mh-part class="card" aria-labelledby="messagesTitle" data-testid="messages">
        <div class="card-header"><h2 class="card-title" id="messagesTitle">Messages</h2></div>
        @if ($messages instanceof IncludeStatus)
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
        @if (! $messages instanceof ShownRefusal && ! $messages instanceof IncludeStatus)
            <x-admin.pager :list="$messages" target="messagesList" footer
                           :first="$cursor !== null ? route('admin.people.messages', ['personId' => $person->id]) : null"
                           :previous="$messages->previousCursor !== null ? route('admin.people.messages', ['personId' => $person->id, ShowPersonMessages::CURSOR => $messages->previousCursor]) : null"
                           :next="$messages->nextCursor !== null ? route('admin.people.messages', ['personId' => $person->id, ShowPersonMessages::CURSOR => $messages->nextCursor]) : null"
                           label="Pages of the messages" />
        @endif
    </section>
@endif
