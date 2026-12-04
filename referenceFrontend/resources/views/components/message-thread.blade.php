{{--
    A registration's thread of messages (EVT-46), newest first, as App\Support\Portal\MessageThread words its
    rows (`rows`): who wrote it in bold, with what they were to the registration where `roles` asks for it, as an
    admin reading the thread does, when, muted, its words as written, line breaks kept, and the line of
    attachments a reply carried that were not kept, then, where the page gives them, whom it went to, a muted line
    each. Nothing where there are none yet: "No messages yet." The portal's thread, the page a registration's
    link opens and an admin's window of one of its messages draw it.
--}}
@props(['rows', 'roles' => false])
@if ($rows === [])
    <p class="text-secondary" data-testid="noMessages">No messages yet.</p>
@else
    <ul class="list-unstyled mb-3" data-testid="messageThread">
        @foreach ($rows as $row)
            <li @class(['mb-3' => ! $loop->last]) data-testid="threadMessage">
                <p class="mb-1"><span class="fw-bold" data-testid="threadMessageWho">{{ $row['who'] }}</span>@if ($roles && $row['as'] !== $row['who']) <span class="text-secondary" data-testid="threadMessageAs">({{ $row['as'] }})</span>@endif <span class="text-secondary">· {{ $row['when'] }}</span></p>
                <p class="mb-0 mh-message-text" data-testid="threadMessageText">{{ $row['text'] }}</p>
                @if ($row['dropped'] !== null)
                    <p class="mb-0 text-secondary small" data-testid="threadMessageDropped">{{ $row['dropped'] }}</p>
                @endif
                @foreach ($row['deliveries'] as $delivery)
                    <p class="mb-0 text-secondary small" data-testid="threadMessageDelivery">{{ $delivery }}</p>
                @endforeach
            </li>
        @endforeach
    </ul>
@endif
