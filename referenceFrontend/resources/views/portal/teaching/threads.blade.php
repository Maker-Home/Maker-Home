{{--
    The class's threads (App\Http\Controllers\Portal\Teaching\ShowClassMessages, EVT-46), which the line of
    messages in the teaching card's summary opens in the kit's modal; a page of its own with script off. The
    title, "Messages", and under it the class with its day and how many messages, how many unread ($line). Then
    each person who wrote ($threads), a link that opens their thread in the same dialog: a dot while any is
    unread, the name, the newest line, and when on the right. A refusal of the roster stands in the list's place
    ($refused); a class nobody wrote about says so. Close, back to the card ($back), the box's own (<x-modal-page>, drawn to read). The page stays in the modal
    (data-mh-modal-stays), so a thread opens, and a reply is drawn, in the same dialog.
--}}
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" :back="$back" read-only stays id="classMessages" testid="classMessages">
        <x-slot:line>{{ $line }}</x-slot:line>
        @if ($refused !== null)
            <div data-testid="classMessagesRefused"><x-refusal :refusal="$refused" /></div>
        @elseif ($threads === [])
            <x-empty icon="inbox" testid="noMessages">Nobody has written about this class yet.</x-empty>
        @else
            <ul class="mh-threads" data-testid="threads">
                @foreach ($threads as $thread)
                    <li class="mh-threads__item" data-testid="thread">
                        <a href="{{ $thread['href'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::ROSTER }}" data-testid="threadLink">
                            <span class="mh-threads__who">
                                <span class="mh-threads__name">@if ($thread['unread'])<span class="mh-unread-dot" data-testid="threadUnread"></span><span class="visually-hidden">Unread: </span>@endif{{ $thread['name'] }}</span>
                                @if ($thread['excerpt'] !== null)
                                    <span class="mh-threads__line" data-testid="threadLine">{{ $thread['excerpt'] }}</span>
                                @endif
                            </span>
                            @if ($thread['when'] !== null)
                                <span class="mh-threads__when" data-testid="threadWhen">{{ $thread['when'] }}</span>
                            @endif
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-modal-page>
</x-layouts.portal>
