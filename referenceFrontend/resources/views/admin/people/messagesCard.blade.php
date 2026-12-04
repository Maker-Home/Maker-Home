{{--
    The Messages card of the Messages section of a person's page (ADM-2, MSG-8): the list of the messages sent to
    the person (App\Http\Controllers\Admin\People\PersonMessagesList), with its bar in place ($messagesBar): Source,
    Channel and Status shown from the start, When, and the built-in views Not delivered, From admins and Class
    messages; the bar and the rows redraw in place and the address follows, keeping the page's other cards. Its head
    holds Message, which opens the form that writes to the person
    (App\Http\Controllers\Admin\People\ShowSendAdminMessage) in a modal and redraws the card, drawn disabled for a
    caller who may not send it (sendAdminMessage). Each row is drawn by admin.messages.row: who it is from, the
    message's subject or notification, a link that opens it as it was sent in the window, its channel, when it was
    sent and its status, with a broadcast's name under "Broadcast:" and the mark on a test. $messages is null where
    the caller may not be given them, which says so in its place, an IncludeStatus where they wait or could not be
    read, a ShownRefusal where a page was refused, and otherwise the page, ten at a time, with the pager in the
    foot, which keeps the list's filters and the page's other lists (ShowPerson::KEPT). $messagesKept is the
    list's filters as the address keeps them. The card is drawn whenever the Messages section opens, so Message is
    drawn disabled and never left out.
--}}
@use('App\Support\Admin\IncludeStatus')
@use('App\Support\Api\ShownRefusal')
@php
    $kept = \App\Support\Admin\Lists\OpenedFrom::keptOrSent(request());
@endphp
<section id="messagesList" data-mh-part class="card" aria-labelledby="personMessagesTitle" data-testid="messages">
    <div class="card-header">
        <h2 class="card-title" id="personMessagesTitle">Messages</h2>
        <div class="card-actions"><x-button small :href="route('admin.people.adminMessages.create', ['personId' => $person->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\People\PersonMessagesReader::MESSAGES" operation="sendAdminMessage" testid="messagePerson">Message</x-button></div>
    </div>
    @if ($messages === null)
        <div class="card-body"><p class="mb-0" data-testid="messagesClosed">You do not have permission to see the messages sent to this person.</p></div>
    @elseif ($messages instanceof IncludeStatus)
        <div class="card-body"><p class="mb-0" data-testid="messagesNotShown">{{ $messages->sentence() }}</p></div>
    @else
        @if ($messagesBar !== null)
            <div class="card-body">
                <x-list-bar :bar="$messagesBar" label="Messages" />
            </div>
        @endif
        <x-list-bar.results>
            @if ($messages instanceof ShownRefusal)
                <div class="card-body"><x-refusal :refusal="$messages" /></div>
            @elseif ($messages->items === [])
                <x-empty testid="noMessages">{{ $messagesKept === [] ? 'No messages.' : 'No message matches these filters.' }}</x-empty>
            @else
                <x-table label="Messages" :headings="['From', 'Message', 'Channel', 'Sent', 'Status']">
                    @foreach ($messages->items as $message)
                        @include('admin.messages.row', ['message' => $message, 'withRecipient' => false])
                    @endforeach
                </x-table>
            @endif
            @if (! $messages instanceof ShownRefusal)
                <x-admin.pager :list="$messages" :target="\App\Http\Controllers\Admin\People\ShowPerson::PAGED" footer :cursor="$messages->nextCursor" :name="\App\Support\Admin\Lists\ListDeclaration::CURSOR"
                               :filters="\App\Http\Controllers\Admin\People\ShowPerson::KEPT" label="Pages of the messages" />
            @endif
        </x-list-bar.results>
    @endif
</section>
