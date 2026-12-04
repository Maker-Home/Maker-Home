{{--
    One row of a list of messages (MSG-8, ADM-2), on the Messages page and in a person's Messages card: who it is
    from, a link to the person where it names one, else the integration key's name, the sender's words or
    System (MessageWords::fromWords), with a broadcast's name under "Broadcast:" as a link to its page; on the
    Messages page ($withRecipient) whom it went to; its subject, or its notification's words for a short version,
    a link that opens the message in the window (admin.messages.show, data-mh-modal), with the Test mark on a test
    an admin sent themselves; its channel; when it was sent; and its status.
--}}
@use('App\Support\Admin\MessageWords')
<tr data-testid="message">
    <td data-testid="messageFrom">
        @if ($message->from !== null)
            <x-person-link :id="$message->from->id" :name="$message->from->name" />
        @else
            {{ MessageWords::fromWords($message) }}
        @endif
        @if ($message->broadcast !== null)
            <div class="small">Broadcast: <a href="{{ route('admin.broadcasts.show', ['broadcastId' => $message->broadcast->id]) }}" data-testid="messageBroadcast">{{ $message->broadcast->name }}</a></div>
        @endif
    </td>
    @if ($withRecipient)
        <td data-testid="messageTo"><x-person-link :id="$message->person->id" :name="$message->person->name" /></td>
    @endif
    <td>
        <a href="{{ route('admin.messages.show', ['messageId' => $message->id]) }}" data-mh-modal data-mh-page data-testid="openMessage">{{ MessageWords::title($message) }}</a>
        @if ($message->test)
            <x-status tone="info" data-testid="testMessage">Test</x-status>
        @endif
    </td>
    <td>{{ MessageWords::channel($message->channel) }}</td>
    <td><x-moment :at="$message->sentAt" /></td>
    <td>{{ MessageWords::state($message->state) }}</td>
</tr>
