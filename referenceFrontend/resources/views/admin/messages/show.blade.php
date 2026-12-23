{{--
    One message as it was sent, the read-only form of a form's own page: a row opens it in the window, and it is
    a page of its own with script off (MSG-8, EVT-46). $thread is the registration's conversation where the
    message is of one, shown whole under the heading Conversation, each message with its writer, what they were
    to the registration, its text and when, or the refusal of the thread where the person may not read it. The
    title is the message's subject, or its notification's words; From, To, Channel, Sent, Status, its
    Notification and, for one a broadcast sent, its Broadcast, a link to its page, come first; the text is plain text
    with line breaks kept, or "Not kept." where the message keeps no content. Close goes back to the page it was
    opened from.
--}}
@use('App\Support\Admin\MessageWords')
@use('App\Support\Api\ShownRefusal')
<x-layouts.admin :title="MessageWords::title($message)" width="reading">
    <x-modal-page read-only :title="MessageWords::title($message)" id="message" testid="messageWindow" :back="url()->previous(route('admin.messages.index'))">
        <dl class="row mb-3" data-testid="messageFacts">
            <dt class="col-4">From</dt>
            <dd class="col-8" data-testid="messageFrom">
                @if ($message->from !== null)
                    <x-person-link :person="$message->from" />
                @else
                    {{ MessageWords::fromWords($message) }}
                @endif
            </dd>
            <dt class="col-4">To</dt>
            <dd class="col-8" data-testid="messageTo"><x-person-link :person="$message->person" /></dd>
            <dt class="col-4">Channel</dt>
            <dd class="col-8">{{ MessageWords::channel($message->channel) }}</dd>
            <dt class="col-4">Sent</dt>
            <dd class="col-8"><x-moment :at="$message->sentAt" /></dd>
            <dt class="col-4">Status</dt>
            <dd class="col-8" data-testid="messageStatus">{{ MessageWords::state($message->state) }}</dd>
            @if ($message->notificationKey !== null)
                <dt class="col-4">Notification</dt>
                <dd class="col-8">{{ MessageWords::notice($message->notificationKey) }}</dd>
            @endif
            @if ($message->broadcast !== null)
                <dt class="col-4">Broadcast</dt>
                <dd class="col-8"><a href="{{ route('admin.broadcasts.show', ['broadcastId' => $message->broadcast->id]) }}" data-testid="messageBroadcast">{{ $message->broadcast->name }}</a></dd>
            @endif
        </dl>
        @if ($message->body !== null)
            <p class="mh-message-text text-break" data-testid="messageBody">{{ $message->body }}</p>
        @else
            <p class="text-secondary" data-testid="messageNotKept">Not kept.</p>
        @endif
        @if ($thread !== null)
            <h2 class="h3 mt-4" id="messageConversation">Conversation</h2>
            @if ($thread instanceof ShownRefusal)
                <x-refusal :refusal="$thread" />
            @else
                <x-feature::sessions.message-thread :rows="$thread" roles />
            @endif
        @endif
    </x-modal-page>
</x-layouts.admin>
